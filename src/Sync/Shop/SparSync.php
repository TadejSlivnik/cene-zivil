<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\SparService;
use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

/**
 * Not scheduled (see Schedule); run it with `app:sync spar`.
 */
final class SparSync implements ShopSync
{
    private const CATEGORIES = [
        'S1',
        'S2',
        'S3',
        'S4',
        'S5',
        'S6',
        'S7',
        'S8',
        'S9',
        'S10',
        'S11',
        'S12',
        'S13',
        'S14',
        // 'S15',
    ];

    public function __construct(
        private readonly SparService $sparService,
    ) {
    }

    public function getSource(): string
    {
        return Product::SOURCE_SPAR;
    }

    public function fetch(int $cursor): SyncBatch
    {
        return SyncBatch::fromList(self::CATEGORIES, $cursor, $this->sparService->getProductsData(...));
    }

    public function getDelayMs(): int
    {
        return SyncBatchHandler::DELAY_MS;
    }

    public function getDeleteProductsOlderThanDays(): int
    {
        return 10;
    }
}
