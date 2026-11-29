<?php

namespace App\Sync\MessageHandler;

use App\Entity\SyncRun;
use App\Entity\SyncRunStatus;
use App\Sync\Message\SyncBatchMessage;
use App\Sync\ProductUpdater;
use App\Sync\ShopSyncs;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Fetches one batch, stores its products and queues the next batch after a pause, so a run walks a shop's catalog
 * one batch at a time. The last batch completes the run and soft-deletes the shop's stale products; a run that never
 * reaches it (aborted, superseded, or stuck on a crash) deletes nothing.
 *
 * A failed fetch is retried after a minute; after MAX_ATTEMPTS the batch is skipped and logged, so one broken
 * category cannot stop the rest of the run.
 */
#[AsMessageHandler]
final readonly class SyncBatchHandler
{
    /** Pause between batches, to go easy on the shops' servers. */
    public const DELAY_MS = 5_000;
    public const RETRY_DELAY_MS = 60_000;
    public const MAX_ATTEMPTS = 3;
    /** Guards against a shop whose pages never come up short (an API ignoring the page parameter). */
    public const MAX_BATCHES = 500;

    public function __construct(
        private EntityManagerInterface $em,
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
        } catch (\Throwable $e) {
            $attempt = $message->attempt + 1;
            if ($attempt < self::MAX_ATTEMPTS) {
                $this->bus->dispatch(new SyncBatchMessage($run->getId(), $message->cursor, $attempt), [new DelayStamp(self::RETRY_DELAY_MS)]);

                return;
            }

            $this->logger->error('Sync {source}: skipped batch {cursor} after {attempts} failed attempts', [
                'source' => $run->getSource(),
                'cursor' => $message->cursor,
                'attempts' => $attempt,
                'exception' => $e,
            ]);
            $run->recordBatch(skipped: true);
            $this->queueNext($run, $message->cursor + 1);

            return;
        }

        $this->productUpdater->updateProducts($batch->items);

        // updateProducts() cleared the entity manager
        $run = $this->em->find(SyncRun::class, $message->runId);
        $run->recordBatch();

        if (null === $batch->nextCursor) {
            $run->finish(SyncRunStatus::Completed);
            $this->em->flush();

            if (null !== $days = $sync->getDeleteProductsOlderThanDays()) {
                $this->productUpdater->markProductsAsDeletedIfOlderThanDays($days, $run->getSource());
            }

            return;
        }

        $this->queueNext($run, $batch->nextCursor);
    }

    private function queueNext(SyncRun $run, int $cursor): void
    {
        if ($run->getBatches() >= self::MAX_BATCHES) {
            $run->finish(SyncRunStatus::Aborted);
            $this->em->flush();

            $this->logger->error('Sync {source}: aborted after {batches} batches without reaching the last one', [
                'source' => $run->getSource(),
                'batches' => $run->getBatches(),
            ]);

            return;
        }

        $this->em->flush();
        $this->bus->dispatch(new SyncBatchMessage($run->getId(), $cursor), [new DelayStamp(self::DELAY_MS)]);
    }
}
