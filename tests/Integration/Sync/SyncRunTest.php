<?php

namespace App\Tests\Integration\Sync;

use App\Entity\CommandQueueImage;
use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Entity\SyncRun;
use App\Entity\SyncRunStatus;
use App\Sync\Message\StartSync;
use App\Sync\Message\SyncBatchMessage;
use App\Sync\MessageHandler\StartSyncHandler;
use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ProductUpdater;
use App\Sync\ShopSyncs;
use App\Sync\SyncBatch;
use App\Tests\Support\FakeShopSync;
use App\Tests\Support\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Runs sync runs batch by batch against the test database, with a FakeShopSync in place of the shop.
 */
final class SyncRunTest extends KernelTestCase
{
    use ProductFactory;

    private TestHandler $logs;
    /** Envelopes of getSent() already processed by drain(). */
    private int $processed = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->logs = new TestHandler();
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testRunStoresProductsWithPriceHistoryAndCompletes(): void
    {
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => new SyncBatch([$this->item(), $this->item(['productId' => 'dm-2', 'title' => 'Krema'])], 1),
            1 => new SyncBatch([$this->item(['productId' => 'dm-3', 'title' => 'Gel'])], null),
        ]);

        $run = $this->runSync($sync);

        self::assertSame([0, 1], $sync->fetched);
        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(2, $run->getBatches());
        self::assertNotNull($run->getFinishedAt());

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertSame('Šampon 300 ml', $product->getTitle());
        self::assertSame(',4058172000001,', $product->getEan());
        self::assertTrue($product->updatedToday());
        self::assertSame(1, $this->historyCount($product));
        self::assertNotNull($this->findProduct(Product::SOURCE_DM, 'dm-3'));
    }

    public function testBatchesAreQueuedWithAPause(): void
    {
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([], 1), 1 => new SyncBatch([], null)]));

        $sent = $this->transport()->getSent();
        self::assertCount(2, $sent);
        self::assertNull($sent[0]->last(DelayStamp::class), 'the first batch runs right away');
        self::assertSame(SyncBatchHandler::DELAY_MS, $sent[1]->last(DelayStamp::class)?->getDelay());
    }

    public function testUnchangedPriceDoesNotAddHistoryButOtherFieldsUpdate(): void
    {
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item()], null)]));
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item(['title' => 'Šampon 300 ml NOVO'])], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertSame('Šampon 300 ml NOVO', $product->getTitle());
        self::assertSame(1, $this->historyCount($product));
    }

    public function testPriceChangeAddsHistory(): void
    {
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item()], null)]));
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item(['price' => 1.99, 'discount' => 19])], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertEqualsWithDelta(1.99, $product->getPrice(), 0.000001);
        self::assertSame(19, $product->getDiscount());
        self::assertSame(2, $this->historyCount($product));
    }

    public function testDuplicateItemsInOneBatchAreHandledOnce(): void
    {
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item(), $this->item(['price' => 9.99])], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertEqualsWithDelta(2.45, $product->getPrice(), 0.000001, 'the first occurrence wins');
        self::assertSame(1, $this->historyCount($product));
    }

    public function testSoftDeletedProductIsRestoredWhenSeenAgain(): void
    {
        $this->createProduct(['source' => Product::SOURCE_DM, 'productId' => 'dm-1', 'price' => 2.45, 'regularPrice' => 2.45, 'unit' => 'l', 'unitPrice' => 8.1667, 'deletedAt' => new \DateTime('-5 days')]);

        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item()], null)]));

        self::assertNull($this->findProduct(Product::SOURCE_DM, 'dm-1')->getDeletedAt());
    }

    public function testProductWithEanImageButNoEanIsQueuedForGemini(): void
    {
        $item = $this->item(['source' => Product::SOURCE_SPAR, 'productId' => 'spar-1', 'ean' => null, 'eanImage' => 'https://cdn.spar.si/1.jpg']);

        $this->runSync(new FakeShopSync(Product::SOURCE_SPAR, [0 => new SyncBatch([$item], null)]));

        $queue = $this->getEntityManager()->getRepository(CommandQueueImage::class)->findAll();
        self::assertCount(1, $queue);
        self::assertSame('https://cdn.spar.si/1.jpg', $queue[0]->getImageUrl());
        self::assertSame('spar-1', $queue[0]->getProduct()->getProductId());
    }

    public function testCompletedRunSoftDeletesOnlyTheShopsStaleProducts(): void
    {
        $stale = $this->createProduct(['source' => Product::SOURCE_HOFER, 'productId' => 'h-stale']);
        $recent = $this->createProduct(['source' => Product::SOURCE_HOFER, 'productId' => 'h-recent']);
        $otherShop = $this->createProduct(['source' => Product::SOURCE_LIDL, 'productId' => 'l-stale']);
        $this->backdate($stale, 'updated_at', new \DateTime('-40 days'));
        $this->backdate($recent, 'updated_at', new \DateTime('-10 days'));
        $this->backdate($otherShop, 'updated_at', new \DateTime('-40 days'));

        $this->runSync(new FakeShopSync(Product::SOURCE_HOFER, [0 => new SyncBatch([$this->item(['source' => Product::SOURCE_HOFER, 'productId' => 'h-new', 'ean' => null])], null)], deleteProductsOlderThanDays: 30));

        self::assertNotNull($this->findProduct(Product::SOURCE_HOFER, 'h-stale')->getDeletedAt(), 'not updated for 30+ days');
        self::assertNull($this->findProduct(Product::SOURCE_HOFER, 'h-recent')->getDeletedAt());
        self::assertNull($this->findProduct(Product::SOURCE_HOFER, 'h-new')->getDeletedAt());
        self::assertNull($this->findProduct(Product::SOURCE_LIDL, 'l-stale')->getDeletedAt(), 'other shops are untouched');
    }

    public function testShopWithoutDeleteDaysNeverSoftDeletes(): void
    {
        $stale = $this->createProduct(['source' => Product::SOURCE_DM, 'productId' => 'dm-stale']);
        $this->backdate($stale, 'updated_at', new \DateTime('-400 days'));

        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([], null)], deleteProductsOlderThanDays: null));

        self::assertNull($this->findProduct(Product::SOURCE_DM, 'dm-stale')->getDeletedAt());
    }

    public function testFailedFetchIsRetriedAfterAMinute(): void
    {
        $sync = new FakeShopSync(Product::SOURCE_DM, [0 => [new \RuntimeException('timeout'), new SyncBatch([$this->item()], null)]]);

        $run = $this->runSync($sync);

        self::assertSame([0, 0], $sync->fetched);
        self::assertSame(SyncBatchHandler::RETRY_DELAY_MS, $this->transport()->getSent()[1]->last(DelayStamp::class)?->getDelay());
        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(0, $run->getSkippedBatches());
        self::assertSame([], $this->logs->getRecords(), 'a retry that succeeds is not reported');
    }

    public function testBatchFailingEveryAttemptIsSkippedAndTheRunContinues(): void
    {
        $failures = array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException('Category gone'));
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => $failures,
            1 => new SyncBatch([$this->item()], null),
        ]);

        $run = $this->runSync($sync);

        self::assertSame([0, 0, 0, 1], $sync->fetched);
        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(2, $run->getBatches());
        self::assertSame(1, $run->getSkippedBatches());
        self::assertTrue($this->logs->hasErrorThatContains('Sync dm: skipped batch 0 after 3 failed attempts'));
        self::assertNotNull($this->findProduct(Product::SOURCE_DM, 'dm-1'));
    }

    public function testNewRunSupersedesTheUnfinishedOneAndItsBatchesAreDropped(): void
    {
        $sync = new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([], 1), 1 => new SyncBatch([], null)]);
        $handler = $this->batchHandler($sync);

        $this->startHandler($sync)(new StartSync(Product::SOURCE_DM));
        $first = $this->sentMessage(0);
        $handler($first); // queues batch 1 of the first run

        $this->startHandler($sync)(new StartSync(Product::SOURCE_DM));
        $handler($this->sentMessage(1)); // the first run's batch 1: dropped

        self::assertSame([0], $sync->fetched);
        self::assertSame(SyncRunStatus::Superseded, $this->findRun($first->runId)->getStatus());
        self::assertTrue($this->findRun($this->sentMessage(2)->runId)->isRunning());
    }

    public function testRunIsAbortedAtTheBatchLimit(): void
    {
        $sync = new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([], 1)]);

        $this->startHandler($sync)(new StartSync(Product::SOURCE_DM));
        $message = $this->sentMessage(0);
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE sync_run SET batches = ? WHERE id = ?', [SyncBatchHandler::MAX_BATCHES - 1, $message->runId]);
        $this->getEntityManager()->clear();

        $this->batchHandler($sync)($message);

        $run = $this->findRun($message->runId);
        self::assertSame(SyncRunStatus::Aborted, $run->getStatus());
        self::assertCount(1, $this->transport()->getSent(), 'no next batch is queued');
        self::assertTrue($this->logs->hasErrorThatContains('Sync dm: aborted after 500 batches'));
    }

    public function testStartSyncFromTheBusQueuesTheFirstBatch(): void
    {
        self::getContainer()->get('messenger.default_bus')->dispatch(new StartSync(Product::SOURCE_TUS));

        $sent = $this->transport()->getSent();
        self::assertCount(1, $sent);
        self::assertInstanceOf(SyncBatchMessage::class, $sent[0]->getMessage());
        self::assertSame(Product::SOURCE_TUS, $this->findRun($sent[0]->getMessage()->runId)->getSource());
    }

    /**
     * Starts a run and processes every batch it queues, ignoring the delays.
     */
    private function runSync(FakeShopSync $sync): SyncRun
    {
        $this->startHandler($sync)(new StartSync($sync->getSource()));
        $runId = $this->sentMessage($this->processed)->runId;

        $handler = $this->batchHandler($sync);
        while ($this->processed < count($this->transport()->getSent())) {
            $handler($this->sentMessage($this->processed++));
        }

        return $this->findRun($runId);
    }

    private function startHandler(FakeShopSync $sync): StartSyncHandler
    {
        return new StartSyncHandler($this->getEntityManager(), self::getContainer()->get('messenger.default_bus'), new ShopSyncs([$sync]));
    }

    private function batchHandler(FakeShopSync $sync): SyncBatchHandler
    {
        $logger = new Logger('test', [$this->logs], [new PsrLogMessageProcessor()]);

        return new SyncBatchHandler(
            $this->getEntityManager(),
            self::getContainer()->get('messenger.default_bus'),
            new ShopSyncs([$sync]),
            new ProductUpdater($this->getEntityManager(), $logger),
            $logger,
        );
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function sentMessage(int $index): SyncBatchMessage
    {
        /** @var Envelope $envelope */
        $envelope = $this->transport()->getSent()[$index];

        return $envelope->getMessage();
    }

    private function findRun(int $id): SyncRun
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(SyncRun::class, $id);
    }

    private function item(array $overrides = []): array
    {
        return array_merge([
            'source' => Product::SOURCE_DM,
            'productId' => 'dm-1',
            'title' => 'Šampon 300 ml',
            'url' => 'https://www.dm.si/p/d/1',
            'price' => 2.45,
            'regularPrice' => 2.45,
            'discount' => null,
            'unit' => 'l',
            'unitPrice' => 8.1667,
            'unitQuantity' => 1,
            'ean' => ',4058172000001,',
        ], $overrides);
    }

    private function findProduct(string $source, string $productId): ?Product
    {
        $this->getEntityManager()->clear();

        // No soft-delete filter is configured, so this also finds soft-deleted products
        return $this->getEntityManager()->getRepository(Product::class)->findOneBy(['source' => $source, 'productId' => $productId]);
    }

    private function historyCount(Product $product): int
    {
        return $this->getEntityManager()->getRepository(ProductPriceHistory::class)->count(['product' => $product]);
    }
}
