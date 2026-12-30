<?php

namespace App\Tests\Integration\Sync;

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
use Monolog\Level;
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
        self::assertSame(3, $run->getItems());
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

    public function testShopCanAskForALongerPause(): void
    {
        $failing = array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException('Too many requests'));
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([], 1), 1 => $failing, 2 => new SyncBatch([], null)], delayMs: 45_000));

        $delays = array_map(static fn (Envelope $envelope): ?int => $envelope->last(DelayStamp::class)?->getDelay(), $this->transport()->getSent());
        self::assertSame([null, 45_000, SyncBatchHandler::RETRY_DELAY_MS, SyncBatchHandler::RETRY_DELAY_MS, 45_000], $delays, 'also after a skipped batch');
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

    public function testOfferExtendedAtTheSamePriceMovesItsEndDate(): void
    {
        $offer = ['price' => 1.99, 'discount' => 19];
        $extended = new \DateTime('+6 days');
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item([...$offer, 'promotionEndsDate' => new \DateTime('-1 day')])], null)]));
        $this->markPromotionHandled();

        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item([...$offer, 'promotionEndsDate' => $extended])], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        $history = $this->getEntityManager()->getRepository(ProductPriceHistory::class)->findOneBy(['product' => $product]);
        self::assertSame(1, $this->historyCount($product));
        self::assertSame($extended->format('Y-m-d H:i:s'), $history->getPromotionEndsDate()?->format('Y-m-d H:i:s'));
        self::assertNull($history->getPromotionHandled());
    }

    public function testOfferWithoutALaterEndDateKeepsItsHistoryRow(): void
    {
        $offer = ['price' => 1.99, 'discount' => 19];
        $first = new \DateTime('-1 day');
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item([...$offer, 'promotionEndsDate' => $first])], null)]));
        $this->markPromotionHandled();

        foreach ([$first, new \DateTime('-2 days')] as $endsDate) {
            $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item([...$offer, 'promotionEndsDate' => $endsDate])], null)]));
        }

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        $history = $this->getEntityManager()->getRepository(ProductPriceHistory::class)->findOneBy(['product' => $product]);
        self::assertSame(1, $this->historyCount($product));
        self::assertSame($first->format('Y-m-d H:i:s'), $history->getPromotionEndsDate()?->format('Y-m-d H:i:s'));
        self::assertNotNull($history->getPromotionHandled());
    }

    public function testItemWithoutUnitPriceKeepsTheStoredOneWhileThePriceIsUnchanged(): void
    {
        $noUnitPrice = ['unit' => null, 'unitPrice' => null, 'unitQuantity' => null];
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item()], null)]));
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item([...$noUnitPrice, 'title' => 'Šampon 300 ml NOVO'])], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertSame('l', $product->getUnit());
        self::assertEqualsWithDelta(8.1667, $product->getUnitPrice(), 0.000001);
        self::assertSame(1, $product->getUnitQuantity());
        self::assertSame('Šampon 300 ml NOVO', $product->getTitle());
        self::assertSame(1, $this->historyCount($product));
    }

    public function testItemWithoutUnitPriceIsPricedPerPieceWhenThePriceChanges(): void
    {
        $noUnitPrice = ['unit' => null, 'unitPrice' => null, 'unitQuantity' => null];
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item()], null)]));
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item([...$noUnitPrice, 'price' => 1.99, 'discount' => 19])], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertSame('kos', $product->getUnit());
        self::assertEqualsWithDelta(1.99, $product->getUnitPrice(), 0.000001);
        self::assertSame(1, $product->getUnitQuantity());
        self::assertSame(2, $this->historyCount($product));
    }

    public function testNewItemWithoutUnitPriceIsPricedPerPiece(): void
    {
        $noUnitPrice = ['unit' => null, 'unitPrice' => null, 'unitQuantity' => null];
        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item($noUnitPrice)], null)]));

        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        self::assertSame('kos', $product->getUnit());
        self::assertEqualsWithDelta(2.45, $product->getUnitPrice(), 0.000001);
        self::assertSame(1, $product->getUnitQuantity());
        self::assertSame(1, $this->historyCount($product));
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

    public function testUnchangedProductSeenAgainIsNotSoftDeleted(): void
    {
        $fields = ['source' => Product::SOURCE_HOFER, 'productId' => 'h-1', 'title' => 'Mleko 1 l', 'url' => 'https://www.hofer.si/p/1'];
        // Both timestamps must differ from the sync's own, or Doctrine sees no change and never bumps updated_at.
        // updated_at is set on the managed entity, not with backdate(), so Doctrine's snapshot of it is old too.
        $product = $this->createProduct([...$fields, 'priceUpdatedAt' => new \DateTime('-40 days')]);
        $updatedAt = new \ReflectionProperty($product, 'updatedAt');
        $updatedAt->setValue($product, new \DateTime('-40 days'));
        $this->getEntityManager()->flush();

        // every field as createProduct() stored it, so only the sync itself can refresh updated_at
        $item = $this->item([...$fields, 'price' => 1.00, 'regularPrice' => 1.00, 'discount' => null, 'unit' => 'kos', 'unitPrice' => 1.00, 'unitQuantity' => 1, 'ean' => null]);
        $this->runSync(new FakeShopSync(Product::SOURCE_HOFER, [0 => new SyncBatch([$item], null)], deleteProductsOlderThanDays: 30));

        $product = $this->findProduct(Product::SOURCE_HOFER, 'h-1');
        self::assertNull($product->getDeletedAt(), 'a product seen again is not stale, even with no field changed');
        self::assertSame(0, $this->historyCount($product), 'the price did not change');
    }

    public function testShopWithoutDeleteDaysNeverSoftDeletes(): void
    {
        $stale = $this->createProduct(['source' => Product::SOURCE_DM, 'productId' => 'dm-stale']);
        $this->backdate($stale, 'updated_at', new \DateTime('-400 days'));

        $this->runSync(new FakeShopSync(Product::SOURCE_DM, [0 => new SyncBatch([$this->item()], null)], deleteProductsOlderThanDays: null));

        self::assertNull($this->findProduct(Product::SOURCE_DM, 'dm-stale')->getDeletedAt());
    }

    public function testRunWithoutAnyProductsDeletesNothing(): void
    {
        // every category answers with an empty list: the shop blocks the sync, or renumbered its categories
        $stale = $this->createProduct(['source' => Product::SOURCE_HOFER, 'productId' => 'h-stale']);
        $this->backdate($stale, 'updated_at', new \DateTime('-40 days'));
        $sync = new FakeShopSync(Product::SOURCE_HOFER, [
            0 => new SyncBatch([], 1),
            1 => new SyncBatch([], null),
        ], deleteProductsOlderThanDays: 30);

        $run = $this->runSync($sync);

        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(0, $run->getItems());
        self::assertNull($this->findProduct(Product::SOURCE_HOFER, 'h-stale')->getDeletedAt());
        self::assertTrue($this->logs->hasErrorThatContains('Sync hofer: the run completed without fetching any products'));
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
        self::assertTrue($this->logs->hasErrorThatContains("Sync dm: skipped a batch after 3 failed attempts\nCursor 0: Category gone"));
        self::assertNotNull($this->findProduct(Product::SOURCE_DM, 'dm-1'));
    }

    public function testRunWithASkippedBatchDeletesNothing(): void
    {
        $stale = $this->createProduct(['source' => Product::SOURCE_DM, 'productId' => 'dm-stale']);
        $this->backdate($stale, 'updated_at', new \DateTime('-40 days'));
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException('Category gone')),
            1 => new SyncBatch([$this->item()], null),
        ], deleteProductsOlderThanDays: 30);

        $run = $this->runSync($sync);

        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertNull($this->findProduct(Product::SOURCE_DM, 'dm-stale')->getDeletedAt(), 'its category may be the skipped one');
        self::assertTrue($this->logs->hasWarningThatContains("Sync dm: the run completed without deleting stale products, skipped batches: 1\nCursor 0: Category gone"));
        self::assertCount(1, array_filter($this->logs->getRecords(), static fn ($record): bool => $record->level->value >= Level::Error->value), 'the skipped batch is not reported twice');
    }

    public function testCompletedRunReportsAllItsSkippedBatchesInOneError(): void
    {
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException('Category gone')),
            1 => new SyncBatch([$this->item()], 2),
            2 => array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException("Long error\n".str_repeat('č', 1000))),
            3 => array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException("Invalid UTF-8 \xC4")),
            4 => new SyncBatch([], null),
        ], deleteProductsOlderThanDays: null); // also for a shop whose products are never deleted

        $run = $this->runSync($sync);

        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertTrue($this->logs->hasError(
            "Sync dm: the run completed without deleting stale products, skipped batches: 3\n"
            ."Cursor 0: Category gone\n"
            .'Cursor 2: Long error '.str_repeat('č', 188)."…\n"
            .'Cursor 3: Invalid UTF-8 ?',
        ));
    }

    public function testRunIsAbortedAfterTooManySkippedBatchesInARow(): void
    {
        // a paginated shop that is down: no page ever comes up short
        $sync = new FakeShopSync(Product::SOURCE_HOFER, array_fill(0, 10, new \RuntimeException('Service Unavailable')));

        $run = $this->runSync($sync);

        self::assertSame([0, 0, 0, 1, 1, 1, 2, 2, 2], $sync->fetched);
        self::assertSame(SyncRunStatus::Aborted, $run->getStatus());
        self::assertSame(SyncBatchHandler::MAX_CONSECUTIVE_SKIPS, $run->getSkippedBatches());
        self::assertTrue($this->logs->hasErrorThatContains("Sync hofer: aborted after 3 skipped batches in a row\nCursor 0: Service Unavailable\nCursor 1: Service Unavailable\nCursor 2: Service Unavailable"));

        $skips = array_filter($this->logs->getRecords(), static fn ($record): bool => str_contains($record->message, 'skipped a batch'));
        self::assertCount(3, $skips);
        self::assertSame(
            ['Sync hofer: skipped a batch after 3 failed attempts'],
            array_values(array_unique(array_map(static fn ($record): string => strtok($record->message, "\n"), $skips))),
            'the first line, which Discord deduplicates on, is the same for every skipped batch',
        );
    }

    public function testStoredBatchResetsTheSkippedBatchesInARow(): void
    {
        $failing = array_fill(0, SyncBatchHandler::MAX_ATTEMPTS, new \RuntimeException('Category gone'));
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => $failing,
            1 => $failing,
            2 => new SyncBatch([$this->item()], 3),
            3 => $failing,
            4 => $failing,
            5 => new SyncBatch([], null),
        ]);

        $run = $this->runSync($sync);

        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(4, $run->getSkippedBatches());
        self::assertSame(0, $run->getConsecutiveSkippedBatches());
    }

    public function testNewItemWithATitleMissingIsLeftOutAlone(): void
    {
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => new SyncBatch([$this->item(['productId' => 'dm-bad', 'title' => null]), $this->item()], null),
        ]);

        $run = $this->runSync($sync);

        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(0, $run->getSkippedBatches());
        self::assertNotNull($this->findProduct(Product::SOURCE_DM, 'dm-1'));
        self::assertNull($this->findProduct(Product::SOURCE_DM, 'dm-bad'));
        self::assertTrue($this->logs->hasErrorThatContains('setTitle'));
    }

    public function testBatchFailingToStoreIsRetriedAndThenSkipped(): void
    {
        // the over-long title fails the flush after ProductUpdater::DB_BATCH items, inside the item's try, which closes the entity manager
        $unstorable = $this->item(['productId' => 'dm-bad', 'title' => str_repeat('a', 300)]);
        $fillers = array_map(fn (int $i) => $this->item(['productId' => 'dm-'.$i]), range(2, ProductUpdater::DB_BATCH));
        $sync = new FakeShopSync(Product::SOURCE_DM, [
            0 => new SyncBatch([$unstorable, ...$fillers], 1),
            1 => new SyncBatch([$this->item()], null),
        ]);

        $run = $this->runSync($sync);

        self::assertSame([0, 0, 0, 1], $sync->fetched);
        self::assertSame(SyncRunStatus::Completed, $run->getStatus());
        self::assertSame(1, $run->getSkippedBatches());
        self::assertNotNull($this->findProduct(Product::SOURCE_DM, 'dm-1'), 'the run goes on after the entity manager was reset');
        self::assertTrue($this->logs->hasErrorThatContains("Sync dm: skipped a batch after 3 failed attempts\nCursor 0"));
        self::assertFalse($this->logs->hasErrorThatContains('EntityManager is closed'), 'the batch stops at the first error that closed it');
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

    public function testRunSupersededWhileItsLastBatchIsFetchedDoesNotComplete(): void
    {
        $stale = $this->createProduct(['source' => Product::SOURCE_HOFER, 'productId' => 'h-stale']);
        $this->backdate($stale, 'updated_at', new \DateTime('-40 days'));

        // `app:sync hofer` starts a new run while the worker fetches the first run's last batch
        $sync = new FakeShopSync(Product::SOURCE_HOFER, [
            0 => function (): SyncBatch {
                $this->startHandler(new FakeShopSync(Product::SOURCE_HOFER, []))(new StartSync(Product::SOURCE_HOFER));

                return new SyncBatch([$this->item(['source' => Product::SOURCE_HOFER, 'productId' => 'h-new', 'ean' => null])], null);
            },
        ], deleteProductsOlderThanDays: 30);
        $this->startHandler($sync)(new StartSync(Product::SOURCE_HOFER));
        $first = $this->sentMessage(0);

        $this->batchHandler($sync)($first);

        $run = $this->findRun($first->runId);
        self::assertSame(SyncRunStatus::Superseded, $run->getStatus());
        self::assertSame(0, $run->getBatches());
        self::assertNotNull($this->findProduct(Product::SOURCE_HOFER, 'h-new'), 'the fetched batch is still stored');
        self::assertNull($this->findProduct(Product::SOURCE_HOFER, 'h-stale')->getDeletedAt(), 'only a completed run deletes');
        self::assertCount(2, $this->transport()->getSent(), 'only the new run\'s first batch was queued');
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
            self::getContainer()->get('doctrine'),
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

    /** Marks the promotion of dm-1's only history row handled, as HandlePromotionCommand does once it has ended. */
    private function markPromotionHandled(): void
    {
        $product = $this->findProduct(Product::SOURCE_DM, 'dm-1');
        $this->getEntityManager()->getRepository(ProductPriceHistory::class)->findOneBy(['product' => $product])->setPromotionHandled(new \DateTime());
        $this->getEntityManager()->flush();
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
