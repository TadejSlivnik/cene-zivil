<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\LidlService;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

final class LidlSync implements ShopSync
{
    public function __construct(
        private readonly LidlService $lidlService,
    ) {
    }

    public function getSource(): string
    {
        return Product::SOURCE_LIDL;
    }

    public function fetch(int $cursor): SyncBatch
    {
        // Lidl's pages start at 1
        return SyncBatch::fromPage($this->lidlService->getProductsData($cursor + 1), $cursor, LidlService::ITEMS_PER_PAGE);
    }

    public function getDeleteProductsOlderThanDays(): ?int
    {
        // the old sync command never soft-deleted Lidl products either
        return null;
    }
}
