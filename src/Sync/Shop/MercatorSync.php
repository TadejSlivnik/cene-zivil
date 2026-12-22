<?php

namespace App\Sync\Shop;

use App\Entity\Product;
use App\Service\MercatorService;
use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

final class MercatorSync implements ShopSync
{
    private const CATEGORIES = [
        '14535405', // MLEKO, JAJCA IN MLEČNI IZDELKI
        '14535446', // MESO, MESNI IZDELKI IN RIBE
        '14535463', // SVEŽ KRUH IN PECIVO
        '14535481', // DELIKATESNI IZDELKI IN PRIPRAVLJENE JEDI
        '14535512', // ZAMRZNJENA HRANA
        '14535548', // OSNOVNA ŽIVILA / SHRAMBA
        '14535588', // VSE ZA ZAJTRK
        '14535612', // PIJAČE
        '14535661', // TESTENINE, JUHE, RIŽ IN OMAKE
        '14535681', // KONZERVIRANA HRANA
        '14535711', // ČOKOLADA IN DRUGI SLADKI PROGRAM
        '14535736', // SLANI PRIGRIZKI IN APERITIVI (JEDI)
        '14535749', // DIABETIČNA, DIETETIČNA IN DRUGA POSEBNA PREHRANA
        '14535768', // VSE ZA MALE DOMAČE ŽIVALI
        '14535803', // HRANA TUJIH DEŽEL
        '14535810', // SADJE IN ZELENJAVA
        '14535837', // VSE ZA OTROKA
        '14535864', // HIGIENA IN LEPOTA
        '14535906', // ČISTILA
        '14535941', // PROSTI ČAS
        '14535984', // VSE ZA DOM IN GOSPODINJSTVO
        '14536021', // OBLAČILA IN DODATKI
        '14536058', // VSE ZA ŠOLO IN PISARNO, DARILNI PROGRAM
        '14536089', // SEZONA
        '16873196', // EKOLOŠKA ŽIVILA
    ];

    public function __construct(
        private readonly MercatorService $mercatorService,
    ) {
    }

    public function getSource(): string
    {
        return Product::SOURCE_MERCATOR;
    }

    public function fetch(int $cursor): SyncBatch
    {
        return SyncBatch::fromList(self::CATEGORIES, $cursor, $this->mercatorService->getProductsData(...));
    }

    public function getDelayMs(): int
    {
        return SyncBatchHandler::DELAY_MS;
    }

    public function getDeleteProductsOlderThanDays(): int
    {
        return 3;
    }
}
