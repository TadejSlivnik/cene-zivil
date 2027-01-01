<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\HoferService;
use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

final class HoferSync implements ShopSync
{
    public function __construct(
        private readonly HoferService $hoferService,
    ) {
    }

    public function getSource(): string
    {
        return Product::SOURCE_HOFER;
    }

    public function fetch(int $cursor): SyncBatch
    {
        $page = $this->hoferService->getProductsData($cursor);

        return SyncBatch::fromTotal($page['items'], $cursor, HoferService::ITEMS_PER_PAGE, $page['total']);
    }

    public function getDelayMs(): int
    {
        return SyncBatchHandler::DELAY_MS;
    }

    public function getDeleteProductsOlderThanDays(): int
    {
        return 30;
    }
}
