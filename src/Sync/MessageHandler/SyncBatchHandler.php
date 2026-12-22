<?php

namespace App\Sync\MessageHandler;

use App\Entity\SyncRun;
use App\Entity\SyncRunStatus;
use App\Sync\Message\SyncBatchMessage;
use App\Sync\ProductUpdater;
use App\Sync\ShopSync;
use App\Sync\ShopSyncs;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Level;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Fetches one batch, stores its products and queues the next batch after a pause, so a run walks a shop's catalog
 * one batch at a time. The last batch completes the run and soft-deletes the shop's stale products, but only if no
 * batch was skipped and the run fetched any products: a run that didn't see the whole catalog (a batch skipped, the
 * run aborted, superseded, or stuck on a crash, or the shop answering with nothing) deletes nothing.
 *
 * A batch whose fetch or store fails is retried after a minute; after MAX_ATTEMPTS it is skipped and logged, so one
 * broken category cannot stop the rest of the run. MAX_CONSECUTIVE_SKIPS skipped batches in a row abort the run: the
 * shop is down, and a paginated shop would otherwise be walked page by page up to MAX_BATCHES.
 *
 * Discord deduplication lets only the first skipped batch of an hour through, so the error that ends a run lists them
 * all.
 */
#[AsMessageHandler]
final readonly class SyncBatchHandler
{
    /** Pause between batches, to go easy on the shops' servers. ShopSync::getDelayMs() can return a longer one. */
    public const DELAY_MS = 5_000;
    public const RETRY_DELAY_MS = 60_000;
    public const MAX_ATTEMPTS = 3;
    public const MAX_CONSECUTIVE_SKIPS = 3;
    /** Guards against a shop whose pages never come up short (an API ignoring the page parameter). */
    public const MAX_BATCHES = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $doctrine,
        private MessageBusInterface $bus,
        private ShopSyncs $syncs,
        private ProductUpdater $productUpdater,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SyncBatchMessage $message): void
    {
        $run = $this->em->find(SyncRun::class, $message->runId);
        if (!$run?->isRunning()) {
            return; // superseded by a newer run, or a duplicate delivery after the run ended
        }
        $sync = $this->syncs->get($run->getSource());

        try {
            $batch = $sync->fetch($message->cursor);
            $this->productUpdater->updateProducts($batch->items);
        } catch (\Throwable $e) {
            $this->handleFailure($message, $e);

            return;
        }

        // updateProducts() cleared the entity manager
        $run = $this->em->find(SyncRun::class, $message->runId);
        if (!$run->isRunning()) {
            return; // superseded while this batch was fetched; the products are stored, but the run must not complete
        }
        $run->recordBatch(count($batch->items));

        if (null === $batch->nextCursor) {
            $this->complete($run, $sync);

            return;
        }

        $this->queueNext($run, $batch->nextCursor);
    }

    private function handleFailure(SyncBatchMessage $message, \Throwable $e): void
    {
        if (!$this->em->isOpen()) {
            // A failed flush in updateProducts() closed it; the worker would only reset it after this message.
            // Reset in place, so the injected entity manager (here and in ProductUpdater) works again.
            $this->doctrine->resetManager();
        }

        $attempt = $message->attempt + 1;
        if ($attempt < self::MAX_ATTEMPTS) {
            $this->bus->dispatch(new SyncBatchMessage($message->runId, $message->cursor, $attempt), [new DelayStamp(self::RETRY_DELAY_MS)]);

            return;
        }

        // reloaded: updateProducts() may have cleared or reset the entity manager before it failed
        $run = $this->em->find(SyncRun::class, $message->runId);
        $run->recordSkippedBatch($message->cursor, $e->getMessage());

        // The cursor and the error stay off the first line, which is what Discord deduplicates on: an outage alerts once.
        $this->logger->error("Sync {source}: skipped a batch after {attempts} failed attempts\nCursor {cursor}: {error}", [
            'source' => $run->getSource(),
            'cursor' => $message->cursor,
            'error' => $e->getMessage(),
            'attempts' => $attempt,
            'exception' => $e,
        ]);

        if ($run->getConsecutiveSkippedBatches() >= self::MAX_CONSECUTIVE_SKIPS) {
            $this->abort($run, 'Sync {source}: aborted after {skipped} skipped batches in a row', [
                'skipped' => $run->getConsecutiveSkippedBatches(),
            ]);

            return;
        }

        $this->queueNext($run, $message->cursor + 1);
    }

    private function complete(SyncRun $run, ShopSync $sync): void
    {
        $run->finish(SyncRunStatus::Completed);
        $this->em->flush();

        if (0 === $run->getItems()) {
            // An error, and no deleting: the shop answers, but with nothing (it blocks the sync, or its API or
            // categories changed). Deleting would remove every product of the shop.
            $this->logEnd(Level::Error, $run, 'Sync {source}: the run completed without fetching any products');

            return;
        }

        if ($run->getSkippedBatches() > 0) {
            // A single skipped batch was reported already.
            $level = $run->getSkippedBatches() > 1 ? Level::Error : Level::Warning;
            $this->logEnd($level, $run, 'Sync {source}: the run completed without deleting stale products, skipped batches: {skipped}', [
                'skipped' => $run->getSkippedBatches(),
            ]);

            return;
        }

        if (null !== $days = $sync->getDeleteProductsOlderThanDays()) {
            $this->productUpdater->markProductsAsDeletedIfOlderThanDays($days, $run->getSource());
        }
    }

    private function queueNext(SyncRun $run, int $cursor): void
    {
        if ($run->getBatches() >= self::MAX_BATCHES) {
            $this->abort($run, 'Sync {source}: aborted after {batches} batches without reaching the last one', [
                'batches' => $run->getBatches(),
            ]);

            return;
        }

        $this->em->flush();
        $delay = $this->syncs->get($run->getSource())->getDelayMs();
        $this->bus->dispatch(new SyncBatchMessage($run->getId(), $cursor), [new DelayStamp($delay)]);
    }

    private function abort(SyncRun $run, string $message, array $context): void
    {
        $run->finish(SyncRunStatus::Aborted);
        $this->em->flush();

        $this->logEnd(Level::Error, $run, $message, $context);
    }

    /** Logs how the run ended, followed by its skipped batches, one per line. */
    private function logEnd(Level $level, SyncRun $run, string $message, array $context = []): void
    {
        if (null !== $run->getSkippedErrors()) {
            $message .= "\n{skippedErrors}";
            $context['skippedErrors'] = $run->getSkippedErrors();
        }

        $this->logger->log($level->toPsrLogLevel(), $message, ['source' => $run->getSource()] + $context);
    }
}
