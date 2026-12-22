<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\DmService;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

/**
 * One batch per category, or per price range of a category that has more products than DM returns for one search
 * (DmService::MAX_RESULTS).
 */
final class DmSync implements ShopSync
{
    /**
     * Category ids, each with the prices in euros that split it: [3, 5] gives up to 3, 3 to 5, and from 5. Neighbouring
     * ranges share their limit, so that no price falls between them; a product at the limit is only read twice.
     *
     * When DmService reports that a range is too large, add a limit inside it.
     */
    private const CATEGORIES = [
        ['010000', [3, 5, 9, 14]], // licila
        ['020000', [2, 3, 4, 6, 10, 20]], // nega in disave
        ['110000', [5]], // lasje
        ['030000', [6]], // zdravje
        ['040000', [2]], // prehrana
        ['050000', []], // dojencek in otrok
        ['060000', [3]], // gospodinjstvo
        ['070000', []], // male zivali
    ];

    public function __construct(
        private readonly DmService $dmService,
    ) {
    }

    public function getSource(): string
    {
        return Product::SOURCE_DM;
    }

    public function fetch(int $cursor): SyncBatch
    {
        $searches = [];
        foreach (self::CATEGORIES as [$category, $limits]) {
            $from = null;
            foreach ([...$limits, null] as $to) {
                $searches[] = [$category, $from, $to];
                $from = $to;
            }
        }

        return SyncBatch::fromList($searches, $cursor, fn (array $search): array => $this->dmService->getProductsData(...$search));
    }

    public function getDelayMs(): int
    {
        // DM answers searches in quick succession with "429 Too Many Requests", some even after 45 seconds
        return 60_000;
    }

    public function getDeleteProductsOlderThanDays(): ?int
    {
        // dm keeps serving the pages of products it no longer sells, so not seeing one says nothing
        return null;
    }
}
