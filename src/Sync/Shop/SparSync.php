<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\SparService;
use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

/**
 * One batch per category.
 *
 * Not scheduled (see Schedule); run it with `app:sync spar`.
 */
final class SparSync implements ShopSync
{
    private const CATEGORIES = [
        'S1', // SADJE IN ZELENJAVA
        'S2', // HLAJENI IN MLEČNI IZDELKI
        'S3', // SVEŽE MESO, MESNI IZDELKI IN RIBE
        'S4', // VSE ZA ZAJTRK
        'S5', // PIJAČE
        'S6', // KRUH, PECIVO IN SLAŠČICE
        'S7', // SHRAMBA
        'S8', // BIO IN DRUGA POSEBNA HRANA
        'S9', // ZAMRZNJENI IZDELKI
        'S10', // SLADKI IN SLANI PRIGRIZKI
        'S11', // VSE ZA OTROKA
        'S12', // VSE ZA MALE ŽIVALI
        'S13', // OSEBNA NEGA
        'S14', // IZDELKI ZA DOM
        'S15', // KUHINJA
        'S16', // GOSPODINJSKI APARATI
        // 'S17', AKTUALNO: current offers, nearly all of them also in the other categories
        'S18', // ELEKTRONIKA
        'S19', // VRT IN PROSTI ČAS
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
