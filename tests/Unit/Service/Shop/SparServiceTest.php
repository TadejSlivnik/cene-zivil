<?php

namespace App\Tests\Unit\Service\Shop;

use App\Entity\Product;
use App\Service\SparService;
use App\Tests\Support\Fixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class SparServiceTest extends TestCase
{
    use AssertsNormalizedItems;

    private const HOME_PAGE = '<script>self.__next_f.push([1,"{\"useDomain\":true,\"dplApiKey\":\"key-1\"},\"initialLanguage\":\"sl-SI\""])</script>';

    /**
     * @param list<array|null> $responses the API's answers, in order
     */
    private function service(array $responses, string $homePage = self::HOME_PAGE, ArrayAdapter $cache = new ArrayAdapter())
    {
        return new class($cache, $responses, $homePage) extends SparService {
            /** @var list<array{input: array, headers: array}> */
            public array $requests = [];
            public int $homePageRequests = 0;

            public function __construct(ArrayAdapter $cache, private array $responses, private string $homePage)
            {
                parent::__construct($cache);
            }

            public function curlRequest(string $url, array $data = [], array $headers = []): ?array
            {
                $this->requests[] = ['input' => $data['variables']['input'], 'headers' => $headers];

                return array_shift($this->responses);
            }

            protected function getHomePage(): string
            {
                ++$this->homePageRequests;

                return $this->homePage;
            }
        };
    }

    private function page(array $products, int $pages): array
    {
        return ['data' => ['getProductsByCategory' => ['category' => ['products' => $products], 'pagination' => ['pages' => $pages]]]];
    }

    /** @return array<int, array> the fixture's normalized items by product id */
    private function fixtureItems(): array
    {
        return array_column($this->service([Fixtures::json('shops/spar.json')])->getProductsData('S1'), null, 'productId');
    }

    public function testParsesCategoryAndSendsTheKeyOfTheHomePage(): void
    {
        $service = $this->service([Fixtures::json('shops/spar.json')]);
        $items = $service->getProductsData('S2');

        self::assertCount(1, $service->requests);
        self::assertSame(['dpl-api-key: key-1'], $service->requests[0]['headers']);
        self::assertSame('S2', $service->requests[0]['input']['categoryReference']);
        self::assertSame(1, $service->requests[0]['input']['currentPage']);

        self::assertCount(6, $items);
        $this->assertNormalizedItems($items);

        $endsDate = $items[0]['promotionEndsDate'];
        self::assertSame('2027-03-02 23:59:59', $endsDate->format('Y-m-d H:i:s'), 'in Slovenian time');
        $this->assertItem([
            'source' => Product::SOURCE_SPAR,
            'url' => 'https://online.spar.si/p/593392',
            'title' => 'ALPSKO MLEKO BREZ LAKTOZE 3,5%M.M. LAHKOTEN DAN, 6X1L',
            'unit' => 'l',
            'unitQuantity' => 1,
            'unitPrice' => 1.565,
            'price' => 9.39,
            'regularPrice' => 11.79,
            'discount' => 20,
            'ean' => ',3838800064772,',
            'productId' => '593392',
            'promotionEndsDate' => $endsDate,
        ], $items[0]);
    }

    public function testProductWithoutPromotionHasNoDiscount(): void
    {
        $item = $this->fixtureItems()['678329'];

        self::assertSame(0.22, $item['price']);
        self::assertSame(0.22, $item['regularPrice']);
        self::assertNull($item['discount']);
        self::assertNull($item['promotionEndsDate']);
        self::assertSame(',3831001859369,3831001876250,', $item['ean']);
    }

    public function testOfferOnSeveralPiecesIsNotASale(): void
    {
        $item = $this->fixtureItems()['288828'];

        self::assertSame(5.49, $item['price']);
        self::assertNull($item['discount']);
        self::assertNull($item['promotionEndsDate']);
    }

    public function testCheaperOfferOnSeveralPiecesIsNotASale(): void
    {
        $product = Fixtures::json('shops/spar.json')['data']['getProductsByCategory']['category']['products'][0];
        $product['promotion']['conditions'][0]['quantity'] = 2;

        self::assertSame(11.79, $this->service([$this->page([$product], 1)])->getProductsData('S1')[0]['price']);
    }

    public function testSalePriceAboveTheRegularPriceIsIgnored(): void
    {
        $item = $this->fixtureItems()['673919'];

        self::assertSame(30, $item['price']);
        self::assertSame(30, $item['regularPrice']);
        self::assertNull($item['discount']);
    }

    public function testUnitPriceOfAmountsLabelledAsGrams(): void
    {
        $items = $this->fixtureItems();

        self::assertSame('kg', $items['681408']['unit']);
        self::assertEqualsWithDelta(272.58, $items['681408']['unitPrice'], 0.01, '0.062 "G" is in kilograms');
        self::assertSame('kg', $items['648346']['unit']);
        self::assertEqualsWithDelta(12.63, $items['648346']['unitPrice'], 0.01, '300 "G" is in grams');
    }

    public function testProductWithoutAnAmountLeavesItsUnitPriceToProductUpdater(): void
    {
        $product = Fixtures::json('shops/spar.json')['data']['getProductsByCategory']['category']['products'][1];
        $product['subQty'] = null;

        $items = $this->service([$this->page([$product], 1)])->getProductsData('S1');

        $this->assertNormalizedItems($items);
        self::assertNull($items[0]['unitPrice']);
    }

    public function testUnavailableProductIsSkipped(): void
    {
        self::assertArrayNotHasKey('541864', $this->fixtureItems());
    }

    public function testReadsEveryPageWithOneKey(): void
    {
        $products = Fixtures::json('shops/spar.json')['data']['getProductsByCategory']['category']['products'];
        $service = $this->service([$this->page([$products[0]], 2), $this->page([$products[1]], 2)]);

        self::assertSame(['593392', '678329'], array_column($service->getProductsData('S1'), 'productId'));
        self::assertSame([1, 2], array_column(array_column($service->requests, 'input'), 'currentPage'));
        self::assertSame(1, $service->homePageRequests);
    }

    public function testEmptyCategoryReturnsNoItems(): void
    {
        self::assertSame([], $this->service([$this->page([], 0)])->getProductsData('S19'));
    }

    public function testEmptyPageOfACategoryWithProductsThrows(): void
    {
        $products = Fixtures::json('shops/spar.json')['data']['getProductsByCategory']['category']['products'];

        $this->expectExceptionMessageIs('No products found for category: S1, page 2 (empty, but the category has 2 pages)');
        $this->service([$this->page($products, 2), $this->page([], 2)])->getProductsData('S1');
    }

    public function testRejectedKeyIsReadAgainOnTheNextAttempt(): void
    {
        $cache = new ArrayAdapter();
        $rejected = ['errors' => [['message' => 'INVALID_HEADERS']], 'data' => null];

        try {
            $this->service([$rejected], cache: $cache)->getProductsData('S1');
            self::fail('a rejected key should fail the batch');
        } catch (\Exception $e) {
            self::assertSame('No products found for category: S1, page 1 (INVALID_HEADERS)', $e->getMessage());
        }

        $service = $this->service([Fixtures::json('shops/spar.json')], '"dplApiKey":"key-2"', $cache);
        $service->getProductsData('S1');

        self::assertSame(['dpl-api-key: key-2'], $service->requests[0]['headers']);
    }

    public function testHomePageWithoutAKeyThrows(): void
    {
        $this->expectExceptionMessageIs('No API key found in the home page of Spar');
        $this->service([], '<html></html>')->getProductsData('S1');
    }

    public function testResponseThatIsNotJsonThrows(): void
    {
        $this->expectExceptionMessageIs('No products found for category: S1, page 1 (unexpected response)');
        $this->service([null])->getProductsData('S1');
    }
}
