<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\DmService;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

final class DmSync implements ShopSync
{
    private const CATEGORIES = [
        '010000', // licila
        '020000', // nega in disave
        '110000', // lasje
        // 'S4',
        '030000', // zdravje
        '040000', // prehrana
        '050000', // dojencek in otrok
        '060000', // gospodinjstvo
        '070000', // male zivali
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
        return SyncBatch::fromList(self::CATEGORIES, $cursor, $this->dmService->getProductsData(...));
    }

    public function getDeleteProductsOlderThanDays(): ?int
    {
        // dm keeps serving the pages of products it no longer sells, so not seeing one says nothing
        return null;
    }
}
