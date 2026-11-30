<?php

namespace App\Tests\Unit\Sync;

use App\Service\DmService;
use App\Service\HoferService;
use App\Service\LidlService;
use App\Service\TusService;
use App\Sync\Shop\DmSync;
use App\Sync\Shop\HoferSync;
use App\Sync\Shop\LidlSync;
use App\Sync\Shop\TusSync;
use App\Sync\SyncBatch;
use App\Tests\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The cursor logic of the shop syncs: which page or category a cursor fetches, and when a batch is the last one.
 */
final class ShopSyncTest extends TestCase
{
    public function testFromListWalksTheListAndEndsOnTheLastEntry(): void
    {
        $fetch = static fn (string $category): array => [['category' => $category]];

        self::assertEquals(new SyncBatch([['category' => 'a']], 1), SyncBatch::fromList(['a', 'b'], 0, $fetch));
        self::assertEquals(new SyncBatch([['category' => 'b']], null), SyncBatch::fromList(['a', 'b'], 1, $fetch));
    }

    public function testFromListPastTheEndIsAnEmptyLastBatch(): void
    {
        self::assertEquals(new SyncBatch([], null), SyncBatch::fromList(['a'], 5, static fn () => self::fail('nothing to fetch')));
    }

    public function testEmptyCategoryDoesNotEndTheRun(): void
    {
        self::assertEquals(new SyncBatch([], 1), SyncBatch::fromList(['a', 'b'], 0, static fn (): array => []));
    }

    public function testFromPageEndsOnAShortPage(): void
    {
        self::assertSame(4, SyncBatch::fromPage([1, 2], 3, 2)->nextCursor);
        self::assertNull(SyncBatch::fromPage([1], 3, 2)->nextCursor);
        self::assertNull(SyncBatch::fromPage([], 3, 2)->nextCursor);
    }

    public function testFromPageCountsTheShopsEntriesWhenGiven(): void
    {
        self::assertSame(4, SyncBatch::fromPage([1], 3, 2, pageCount: 2)->nextCursor, 'a full page, parsing skipped one entry');
        self::assertNull(SyncBatch::fromPage([1], 3, 2, pageCount: 1)->nextCursor);
    }

    public function testDmFetchesItsCategoriesInOrder(): void
    {
        $dm = $this->createMock(DmService::class);
        $dm->expects(self::once())->method('getProductsData')->with('010000')->willReturn([]);

        self::assertSame(1, (new DmSync($dm))->fetch(0)->nextCursor);
    }

    public function testLidlPagesStartAtOne(): void
    {
        $lidl = $this->createMock(LidlService::class);
        $lidl->expects(self::once())->method('getPage')->with(1)->willReturn(array_fill(0, LidlService::ITEMS_PER_PAGE, []));

        self::assertSame(1, (new LidlSync($lidl))->fetch(0)->nextCursor);
    }

    public function testLidlPageWithSkippedEntriesIsNotTheLastOne(): void
    {
        // a full page, of which parsing keeps only one: entries without a title are skipped
        $entries = array_fill(0, LidlService::ITEMS_PER_PAGE - 1, ['gridbox' => ['id' => '1', 'meta' => [], 'data' => []]]);
        $entries[] = Fixtures::json('shops/lidl.json')['items'][0];
        $lidl = $this->getMockBuilder(LidlService::class)->onlyMethods(['getPage'])->getMock();
        $lidl->expects(self::once())->method('getPage')->with(1)->willReturn($entries);

        $batch = (new LidlSync($lidl))->fetch(0);

        self::assertCount(1, $batch->items);
        self::assertSame(1, $batch->nextCursor);
    }

    public function testLidlShortPageIsTheLastOne(): void
    {
        $lidl = $this->createMock(LidlService::class);
        $lidl->expects(self::once())->method('getPage')->with(3)->willReturn(array_fill(0, LidlService::ITEMS_PER_PAGE - 1, []));

        self::assertNull((new LidlSync($lidl))->fetch(2)->nextCursor);
    }

    public function testHoferPagesStartAtZero(): void
    {
        $hofer = $this->createMock(HoferService::class);
        $hofer->expects(self::once())->method('getProductsData')->with(0)->willReturn([]);

        self::assertNull((new HoferSync($hofer))->fetch(0)->nextCursor);
    }

    public function testTusWalksSubCategoriesAcrossCategories(): void
    {
        $tus = $this->createMock(TusService::class);
        $tus->method('getCategories')->willReturn([
            ['name' => 'Pijače', 'children' => ['Voda', 'Sokovi']],
            ['name' => 'Kruh', 'children' => ['Beli']],
        ]);
        $tus->expects(self::exactly(2))->method('getProductsData')->willReturnCallback(
            static fn (string $category, string $subCategory): array => [[$category, $subCategory]]
        );

        $sync = new TusSync($tus);
        self::assertEquals(new SyncBatch([['Pijače', 'Sokovi']], 2), $sync->fetch(1));
        self::assertEquals(new SyncBatch([['Kruh', 'Beli']], null), $sync->fetch(2));
        self::assertEquals(new SyncBatch([], null), $sync->fetch(3));
    }
}
