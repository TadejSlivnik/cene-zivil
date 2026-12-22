<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\TusService;
use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

/**
 * One batch per sub-category, in the order of Tuš's category tree (cached for a day by TusService).
 */
final class TusSync implements ShopSync
{
    public function __construct(
        private readonly TusService $tusService,
    ) {
    }

    public function getSource(): string
    {
        return Product::SOURCE_TUS;
    }

    public function fetch(int $cursor): SyncBatch
    {
        $subCategories = [];
        foreach ($this->tusService->getCategories() as $category) {
            foreach ($category['children'] as $subCategory) {
                $subCategories[] = [$category['name'], $subCategory];
            }
        }

        return SyncBatch::fromList($subCategories, $cursor, fn (array $pair): array => $this->tusService->getProductsData(...$pair));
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
