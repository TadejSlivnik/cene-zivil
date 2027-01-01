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

    public function testDmSearchesCoverEveryPriceOfEveryCategory(): void
    {
        $searches = [];
        $dm = $this->createStub(DmService::class);
        $dm->method('getProductsData')->willReturnCallback(static function (string $category, ?int $from, ?int $to) use (&$searches): array {
            $searches[$category][] = [$from, $to];

            return [];
        });

        $sync = new DmSync($dm);
        for ($cursor = 0; null !== $cursor; $cursor = $sync->fetch($cursor)->nextCursor) {
        }

        self::assertEqualsCanonicalizing(
            ['010000', '020000', '030000', '040000', '050000', '060000', '070000', '110000'],
            array_map(strval(...), array_keys($searches)),
        );
        self::assertGreaterThan(1, count($searches['010000']));
        foreach ($searches as $category => $ranges) {
            self::assertNull($ranges[0][0], "category $category starts without a lowest price");
            self::assertNull(end($ranges)[1], "category $category ends without a highest price");
            foreach (array_slice($ranges, 1) as $i => [$from, $to]) {
                self::assertSame($ranges[$i][1], $from, "category $category has no gap between its ranges");
                self::assertTrue(null === $to || $from < $to, "category $category has its limits in ascending order");
            }
        }
    }

    public function testFromTotalEndsOnThePageThatReachesTheTotal(): void
    {
        self::assertSame(1, SyncBatch::fromTotal([1, 2], 0, 2, 3)->nextCursor);
        self::assertSame(1, SyncBatch::fromTotal([1], 0, 2, 3)->nextCursor, 'a short page before the end is not the last one');
        self::assertNull(SyncBatch::fromTotal([1], 1, 2, 3)->nextCursor);
        self::assertNull(SyncBatch::fromTotal([1, 2], 1, 2, 4)->nextCursor, 'a full page can be the last one');
    }

    public function testLidlPagesStartAtOne(): void
    {
        $lidl = $this->createMock(LidlService::class);
        $lidl->expects(self::once())->method('getPage')->with(1)->willReturn(['items' => [], 'total' => LidlService::ITEMS_PER_PAGE + 1]);

        self::assertSame(1, (new LidlSync($lidl))->fetch(0)->nextCursor);
    }

    public function testLidlPageThatReachesTheTotalIsTheLastOne(): void
    {
        $lidl = $this->createMock(LidlService::class);
        $lidl->expects(self::once())->method('getPage')->with(3)->willReturn(['items' => [], 'total' => 3 * LidlService::ITEMS_PER_PAGE]);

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
