<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\LidlService;
use App\Sync\MessageHandler\SyncBatchHandler;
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
        $page = $this->lidlService->getPage($cursor + 1);

        return SyncBatch::fromTotal($this->lidlService->parseItems($page['items']), $cursor, LidlService::ITEMS_PER_PAGE, $page['total']);
    }

    public function getDelayMs(): int
    {
        return SyncBatchHandler::DELAY_MS;
    }

    public function getDeleteProductsOlderThanDays(): ?int
    {
        // Lidl lists most products only for a while, and a price can still be right after that
        return null;
    }
}
