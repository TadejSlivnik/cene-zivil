<?php

namespace App\Tests\Unit\Service\Shop;

use App\Entity\Product;
use App\Service\MercatorService;
use App\Tests\Support\Fixtures;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MercatorServiceTest extends TestCase
{
    use AssertsNormalizedItems;

    private function service(array $json = [], LoggerInterface $logger = new NullLogger())
    {
        return new class($json, $logger) extends MercatorService {
            public array $requestedUrls = [];

            public function __construct(private array $json, LoggerInterface $logger)
            {
                parent::__construct($logger);
            }

            public function getJson(string $url): array
            {
                $this->requestedUrls[] = $url;

                return $this->json;
            }
        };
    }

    public function testParsesCategoryListing(): void
    {
        $service = $this->service(Fixtures::json('shops/mercator.json'));
        $items = $service->getProductsData('14535405');

        self::assertStringContainsString('filterData[categories]=14535405', $service->requestedUrls[0]);
        self::assertCount(2, $items, 'products without "data" are skipped');
        $this->assertNormalizedItems($items);

        $this->assertItem([
            'source' => Product::SOURCE_MERCATOR,
            'url' => 'https://mercatoronline.si/izdelek/17931243/kisla-smetana-mercator-20-m-m-400-g',
            'title' => 'Kisla smetana, Mercator, 20 % m.m., 400 g',
            'unit' => 'kg',
            'unitQuantity' => 1,
            'unitPrice' => 2.475,
            'price' => 0.99,
            'regularPrice' => 1.29,
            'discount' => 23,
            'ean' => ',3838900940273,',
            'productId' => '17931243',
        ], $items[0]);
    }

    public function testPieceProductWithoutUnitPriceAndZeroNormalPrice(): void
    {
        $items = $this->service(Fixtures::json('shops/mercator.json'))->getProductsData('14535405');

        self::assertSame(['kos', 1], [$items[1]['unit'], $items[1]['unitQuantity']]);
        self::assertEqualsWithDelta(1.59, $items[1]['unitPrice'], 0.000001);
        self::assertSame(1.59, $items[1]['regularPrice'], 'a normal price of 0 falls back to the current price');
        self::assertNull($items[1]['discount']);
        self::assertNull($items[1]['ean']);
    }

    public function testReportsACategoryThatReachesTheLimit(): void
    {
        $logs = new TestHandler();
        $logger = new Logger('test', [$logs], [new PsrLogMessageProcessor()]);
        $product = Fixtures::json('shops/mercator.json')['products'][0];

        $response = ['products' => array_fill(0, MercatorService::MAX_RESULTS - 1, $product)];
        $this->service($response, $logger)->getProductsData('14535405');
        self::assertSame([], $logs->getRecords(), 'the category is below the limit');

        $response = ['products' => array_fill(0, MercatorService::MAX_RESULTS, $product)];
        $items = $this->service($response, $logger)->getProductsData('14535405');
        self::assertCount(MercatorService::MAX_RESULTS, $items, 'the returned products are kept');
        self::assertTrue($logs->hasError("Sync mercator: a category reached the product limit, read further pages in MercatorService\nCategory 14535405: 1750 products"));
    }

    public function testEmptyResponseThrows(): void
    {
        $this->expectExceptionMessageIs('No data found');

        $this->service()->getProductsData('1');
    }
}
