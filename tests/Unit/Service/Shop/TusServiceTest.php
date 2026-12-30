<?php

namespace App\Tests\Unit\Service\Shop;

use App\Entity\Product;
use App\Service\TusService;
use App\Tests\Support\Fixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class TusServiceTest extends TestCase
{
    use AssertsNormalizedItems;

    private function service(array $itemsResponse, ArrayAdapter $cache = new ArrayAdapter(), array $firstResponses = [])
    {
        return new class($cache, $itemsResponse, $firstResponses) extends TusService {
            /** @var list<array{operation: string, headers: array}> */
            public array $requests = [];

            public function __construct(ArrayAdapter $cache, private array $itemsResponse, private array $firstResponses)
            {
                parent::__construct($cache);
            }

            public function curlRequest(string $url, array $data = [], array $headers = []): ?array
            {
                $this->requests[] = ['operation' => $data['operationName'], 'headers' => $headers];
                if (!empty($this->firstResponses[$data['operationName']])) {
                    return array_shift($this->firstResponses[$data['operationName']]);
                }

                return match ($data['operationName']) {
                    'getApiVersion' => ['data' => ['getApiVersion' => '0.4.30']],
                    'createSession' => ['data' => ['createSession' => ['id' => 'session-1']]],
                    'getItemsForSelectedSubCategory' => $this->itemsResponse,
                    default => null,
                };
            }
        };
    }

    public function testParsesSubCategoryAndSendsSessionHeaders(): void
    {
        $service = $this->service(Fixtures::json('shops/tus.json'));
        $items = $service->getProductsData('Pijače', 'Voda');

        $last = end($service->requests);
        self::assertSame('getItemsForSelectedSubCategory', $last['operation']);
        self::assertSame(['apiversion: 0.4.30', 'sessionid: session-1'], $last['headers']);

        self::assertCount(2, $items, 'items without an EAN or price are skipped');
        $this->assertNormalizedItems($items);

        $this->assertItem([
            'source' => Product::SOURCE_TUS,
            'url' => 'https://hitrinakup.com/izdelki/a1',
            'title' => 'Kava mleta 500 g',
            'unit' => 'kg',
            'unitQuantity' => 1,
            'unitPrice' => 11.98,
            'price' => 5.99,
            'regularPrice' => 6.99,
            'discount' => 14,
            'ean' => ',3838600000011,',
            'productId' => 'a1',
        ], $items[0]);

        // an item with no priceEm or em leaves its unit price to ProductUpdater
        self::assertNull($items[1]['unit']);
        self::assertNull($items[1]['unitPrice']);
        self::assertNull($items[1]['unitQuantity']);
        self::assertNull($items[1]['discount']);
    }

    public function testApiVersionAndSessionAreCachedAcrossCalls(): void
    {
        $service = $this->service(Fixtures::json('shops/tus.json'));
        $service->getProductsData('A', 'B');
        $service->getProductsData('A', 'C');

        self::assertSame(
            ['getApiVersion', 'createSession', 'getItemsForSelectedSubCategory', 'getItemsForSelectedSubCategory'],
            array_column($service->requests, 'operation')
        );
    }

    public function testEmptySubCategoryReturnsNoItems(): void
    {
        $response = ['data' => ['getItemsForSelectedSubCategory' => ['items' => []]]];

        self::assertSame([], $this->service($response)->getProductsData('A', 'B'));
    }

    public function testNullSubCategoryReturnsNoItems(): void
    {
        $response = ['data' => ['getItemsForSelectedSubCategory' => null]];

        self::assertSame([], $this->service($response)->getProductsData('Storitve in ostalo', 'Razno'));
    }

    public function testNullSubCategoryThatRecentlyHadProductsThrows(): void
    {
        $cache = new ArrayAdapter();
        $this->service(Fixtures::json('shops/tus.json'), $cache)->getProductsData('Pijače', 'Voda');
        $service = $this->service(['data' => ['getItemsForSelectedSubCategory' => null]], $cache);

        self::assertSame([], $service->getProductsData('Pijače', 'Sokovi'), 'another sub-category is not affected');

        $this->expectExceptionMessageIs('No items found for category: Pijače / Voda (null, but it had products in the last 14 days)');
        $service->getProductsData('Pijače', 'Voda');
    }

    public function testNullSubCategoryThatWasEmptyBeforeReturnsNoItems(): void
    {
        $cache = new ArrayAdapter();
        $this->service(['data' => ['getItemsForSelectedSubCategory' => ['items' => []]]], $cache)->getProductsData('A', 'B');

        self::assertSame([], $this->service(['data' => ['getItemsForSelectedSubCategory' => null]], $cache)->getProductsData('A', 'B'));
    }

    public function testNullSubCategoryIsAcceptedOnceItsProductsAreLongGone(): void
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(clock: $clock);
        $this->service(Fixtures::json('shops/tus.json'), $cache)->getProductsData('Pijače', 'Voda');
        $clock->modify('+15 days');

        self::assertSame([], $this->service(['data' => ['getItemsForSelectedSubCategory' => null]], $cache)->getProductsData('Pijače', 'Voda'));
    }

    public function testNullSubCategoryWithGraphQlErrorsThrows(): void
    {
        $response = [
            'data' => ['getItemsForSelectedSubCategory' => null],
            'errors' => [['message' => 'Request failed']],
        ];

        $this->expectExceptionMessageIs('No items found for category: A / B (GraphQL error: Request failed)');
        $this->service($response)->getProductsData('A', 'B');
    }

    public function testMissingItemsThrows(): void
    {
        $this->expectExceptionMessageIs('No items found for category: A / B (unexpected response)');
        $this->service(['data' => ['getItemsForSelectedSubCategory' => []]])->getProductsData('A', 'B');
    }

    public function testEmptyResponseThrows(): void
    {
        $this->expectExceptionMessageIs('No items found for category: A / B (unexpected response)');

        $this->service([])->getProductsData('A', 'B');
    }

    public function testMissingSessionIdIsAskedForAgain(): void
    {
        $service = $this->service(Fixtures::json('shops/tus.json'), firstResponses: [
            'createSession' => [['data' => ['createSession' => null]]],
        ]);

        $this->assertFailsOnceThenAsksAgain($service, 'Tuš returned no session id');

        self::assertSame(
            ['getApiVersion', 'createSession', 'getApiVersion', 'createSession', 'getItemsForSelectedSubCategory'],
            array_column($service->requests, 'operation')
        );
    }

    public function testMissingApiVersionIsAskedForAgain(): void
    {
        $service = $this->service(Fixtures::json('shops/tus.json'), firstResponses: [
            'getApiVersion' => [['data' => null]],
        ]);

        $this->assertFailsOnceThenAsksAgain($service, 'Tuš returned no API version');

        self::assertSame(
            ['getApiVersion', 'getApiVersion', 'createSession', 'getItemsForSelectedSubCategory'],
            array_column($service->requests, 'operation')
        );
    }

    public function testFailedAnswerSignsInAgain(): void
    {
        $service = $this->service(Fixtures::json('shops/tus.json'), firstResponses: [
            'getItemsForSelectedSubCategory' => [['errors' => [['message' => 'Session expired']]]],
        ]);

        $this->assertFailsOnceThenAsksAgain($service, 'No items found for category: A / B (GraphQL error: Session expired)');

        self::assertSame(
            [
                'getApiVersion', 'createSession', 'getItemsForSelectedSubCategory',
                'getApiVersion', 'createSession', 'getItemsForSelectedSubCategory',
            ],
            array_column($service->requests, 'operation')
        );
    }

    public function testEmptySubCategoryKeepsTheSession(): void
    {
        $service = $this->service(['data' => ['getItemsForSelectedSubCategory' => null]]);
        $service->getProductsData('A', 'B');
        $service->getProductsData('A', 'C');

        $requests = array_count_values(array_column($service->requests, 'operation'));
        self::assertSame(1, $requests['getApiVersion']);
        self::assertSame(1, $requests['createSession']);
    }

    private function assertFailsOnceThenAsksAgain(TusService $service, string $message): void
    {
        try {
            $service->getProductsData('A', 'B');
            self::fail('the first call did not throw');
        } catch (\Exception $e) {
            self::assertSame($message, $e->getMessage());
        }

        $service->getProductsData('A', 'B');
    }
}
