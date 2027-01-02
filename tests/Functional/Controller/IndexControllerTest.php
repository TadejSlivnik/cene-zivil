<?php

namespace App\Tests\Functional\Controller;

use App\Entity\Product;
use App\Entity\SearchTermCount;
use App\Tests\Support\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;

final class IndexControllerTest extends WebTestCase
{
    use ProductFactory;

    private KernelBrowser $client;
    private Product $milkDiscounted;
    private Product $milkSpar;
    private Product $bread;
    private Product $deletedMilk;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Each test makes its own products, so counts cached by an earlier test would be wrong.
        self::getContainer()->get('store_counts.cache')->clear();

        $this->milkDiscounted = $this->createProduct(['title' => 'Mleko polnomastno 1 l', 'source' => Product::SOURCE_MERCATOR, 'price' => 0.99, 'regularPrice' => 1.29, 'discount' => 23, 'ean' => ',3830000000011,']);
        $this->milkSpar = $this->createProduct(['title' => 'Alpsko mleko 1 l', 'source' => Product::SOURCE_SPAR, 'price' => 1.19, 'regularPrice' => 1.19, 'ean' => ',3830000000028,']);
        $this->bread = $this->createProduct(['title' => 'Kruh beli 500 g', 'source' => Product::SOURCE_HOFER, 'price' => 1.49, 'regularPrice' => 1.99, 'discount' => 25]);
        $this->deletedMilk = $this->createProduct(['title' => 'Mleko staro', 'source' => Product::SOURCE_TUS, 'price' => 0.50, 'regularPrice' => 1.00, 'discount' => 50, 'deletedAt' => new \DateTime()]);
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return list<int> product IDs in the order they are listed
     */
    private function listedProductIds(): array
    {
        return $this->client->getCrawler()->filter('[data-product-id]')->each(fn ($row) => (int) $row->attr('data-product-id'));
    }

    public function testHomepageListsOnlyDiscountedProducts(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('title', 'Cene živil');
        $ids = $this->listedProductIds();
        self::assertContains($this->milkDiscounted->getId(), $ids);
        self::assertContains($this->bread->getId(), $ids);
        self::assertNotContains($this->milkSpar->getId(), $ids, 'no search term forces "discounted only"');
        self::assertNotContains($this->deletedMilk->getId(), $ids, 'soft-deleted products are hidden');
    }

    public function testMobileFiltersReflectSearchAndResultUpdates(): void
    {
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('[data-compact-search]');
        self::assertSelectorNotExists('#filter-dialog [name="discount"]');
        self::assertSelectorNotExists('#filter-dialog [name="old"]');
        self::assertSelectorCount(count(Product::SOURCES), '#filter-dialog [name="store"]');

        $this->client->request('GET', '/', ['q' => 'mleko']);
        self::assertSelectorExists('[data-compact-search] #q[value="mleko"]');
        self::assertSelectorExists('#filter-dialog [name="discount"]');
        self::assertSelectorExists('#filter-dialog [name="old"]');
        self::assertSelectorNotExists('[data-active-filters]');

        $this->client->request('GET', '/rezultati', ['q' => 'mleko', 'sources' => [Product::SOURCE_MERCATOR, Product::SOURCE_SPAR], 'd' => '1']);
        self::assertSelectorTextContains('#results [data-active-filters]', 'Mercator, SPAR · Samo znižani');
    }

    public function testSearchByTerm(): void
    {
        $this->client->request('GET', '/', ['q' => 'MLEKO']);

        self::assertResponseIsSuccessful();
        $ids = $this->listedProductIds();
        self::assertEqualsCanonicalizing([$this->milkDiscounted->getId(), $this->milkSpar->getId()], $ids);
    }

    public function testAllTermsMustMatch(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko alpsko']);

        self::assertSame([$this->milkSpar->getId()], $this->listedProductIds());
    }

    public function testSearchByEanMatchesWholeCode(): void
    {
        $this->client->request('GET', '/', ['q' => '3830000000028']);
        self::assertSame([$this->milkSpar->getId()], $this->listedProductIds());

        $this->client->request('GET', '/', ['q' => '383000000002']);
        self::assertSame([], $this->listedProductIds(), 'a partial EAN does not match the ",ean," list');
        self::assertSelectorExists('[data-empty-state]');
    }

    public function testFilterBySource(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko', 'sources' => [Product::SOURCE_SPAR]]);

        self::assertSame([$this->milkSpar->getId()], $this->listedProductIds());
    }

    public function testDiscountedOnlyFilter(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko', 'd' => '1']);

        self::assertSame([$this->milkDiscounted->getId()], $this->listedProductIds());
    }

    public function testPinCookieIsIgnored(): void
    {
        $this->client->getCookieJar()->set(new Cookie('zivila-pin', json_encode([$this->bread->getId()])));
        $this->client->request('GET', '/', ['q' => 'mleko']);

        self::assertEqualsCanonicalizing([$this->milkDiscounted->getId(), $this->milkSpar->getId()], $this->listedProductIds());
    }

    public function testPinRouteIsGone(): void
    {
        $this->client->request('GET', '/pin/1');

        self::assertResponseStatusCodeSame(404);
    }

    public function testSearchTermsAreCappedAndCounted(): void
    {
        $terms = array_map(fn ($i) => "izraz$i", range(1, 50));
        $terms[] = str_repeat('x', 300);
        $this->client->request('GET', '/', ['q' => implode(' ', $terms)]);

        self::assertResponseIsSuccessful();
        $counts = $this->getEntityManager()->getRepository(SearchTermCount::class)->findAll();
        self::assertCount(10, $counts, 'only the first 10 terms are used');
        foreach ($counts as $count) {
            self::assertLessThanOrEqual(100, mb_strlen($count->getSearchTerm()));
        }
    }

    public function testRepeatedSearchInTheSameSessionIsCountedOnce(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko']);
        $this->client->request('GET', '/', ['q' => 'mleko']);

        $count = $this->getEntityManager()->getRepository(SearchTermCount::class)->find('mleko');
        self::assertSame(1, $count->getCount());
    }

    public function testNewTermInTwoCasesWithCaronIsCountedOnce(): void
    {
        $this->client->request('GET', '/', ['q' => 'Ščurek ščurek']);

        self::assertResponseIsSuccessful();
        $counts = $this->getEntityManager()->getRepository(SearchTermCount::class)->findAll();
        self::assertCount(1, $counts);
        self::assertSame('ščurek', $counts[0]->getSearchTerm());
        self::assertSame(1, $counts[0]->getCount());
    }

    public function testNewTermInTwoSpellingsSharesOneRow(): void
    {
        $this->client->request('GET', '/', ['q' => 'čaj caj']);

        self::assertResponseIsSuccessful();
        $counts = $this->getEntityManager()->getRepository(SearchTermCount::class)->findAll();
        self::assertCount(1, $counts);
        self::assertSame('čaj', $counts[0]->getSearchTerm());
        self::assertSame(2, $counts[0]->getCount());
        self::assertNotNull($counts[0]->getCreatedAt());
        self::assertNotNull($counts[0]->getUpdatedAt());
    }

    public function testStoredTermKeepsItsFirstDate(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO search_term_count (search_term, count, created_at, updated_at) VALUES ('caj', 1, '2026-01-01 10:00:00', '2026-01-02 10:00:00')",
        );

        $this->client->request('GET', '/', ['q' => 'čaj']);

        $counts = $this->getEntityManager()->getRepository(SearchTermCount::class)->findAll();
        self::assertCount(1, $counts);
        self::assertSame(2, $counts[0]->getCount());
        self::assertSame('2026-01-01 10:00:00', $counts[0]->getCreatedAt()->format('Y-m-d H:i:s'));
        self::assertGreaterThan(new \DateTime('-1 minute'), $counts[0]->getUpdatedAt());
    }

    public function testTwoLetterTermWithCaronIsNotCounted(): void
    {
        $this->client->request('GET', '/', ['q' => 'čr mleko']);

        self::assertResponseIsSuccessful();
        $counts = $this->getEntityManager()->getRepository(SearchTermCount::class)->findAll();
        self::assertSame(['mleko'], array_map(fn (SearchTermCount $c) => $c->getSearchTerm(), $counts));
    }

    public function testPagesWithoutSearchSetNoCookie(): void
    {
        $requests = [
            ['/', []],
            ['/', ['q' => 'ab']],
            ['/rezultati', []],
            ['/pravno-obvestilo', []],
            ['/pogoji-uporabe', []],
        ];
        foreach ($requests as [$path, $query]) {
            $this->client->request('GET', $path, $query);

            self::assertResponseIsSuccessful();
            self::assertSame([], $this->client->getResponse()->headers->getCookies(), $path);
        }
        self::assertSame([], $this->client->getCookieJar()->all());
    }

    public function testSearchSetsOneSessionCookieThatEndsWithTheBrowser(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko']);

        $cookies = $this->client->getResponse()->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(0, $cookies[0]->getExpiresTime());
        self::assertTrue($cookies[0]->isHttpOnly());
        self::assertSame(ResponseCookie::SAMESITE_LAX, $cookies[0]->getSameSite());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedQueryProvider(): iterable
    {
        yield 'sources as a string' => [['q' => 'mleko', 'sources' => 'spar']];
        yield 'q as an array' => [['q' => ['mleko']]];
        yield 'sort as an array' => [['q' => 'mleko', 'sort' => ['price-asc']]];
        yield 'o as an array' => [['q' => 'mleko', 'o' => ['1']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedQueryProvider')]
    public function testMalformedQueryIsABadRequest(array $query): void
    {
        $this->client->request('GET', '/', $query);

        self::assertResponseStatusCodeSame(400);
    }

    public function testResultsFragment(): void
    {
        $crawler = $this->client->request('GET', '/rezultati', ['q' => 'mleko']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertCount(0, $crawler->filter('title'));
        self::assertCount(1, $crawler->filter('#results'));
        self::assertEqualsCanonicalizing([$this->milkDiscounted->getId(), $this->milkSpar->getId()], $this->listedProductIds());
        self::assertSame('2', trim($crawler->filter('#result-counts [data-count="all"]')->text()));
    }

    public function testFragmentCountsIgnoreStoreFilter(): void
    {
        $crawler = $this->client->request('GET', '/rezultati', ['q' => 'mleko', 'sources' => ['spar']]);

        self::assertSame([$this->milkSpar->getId()], $this->listedProductIds());
        self::assertSame(
            ['all' => '2', 'mercator' => '1 izdelek', 'spar' => '1 izdelek', 'hofer' => '0 izdelkov', 'discounted' => '0 izdelkov'],
            $this->fragmentCounts($crawler, ['all', 'mercator', 'spar', 'hofer', 'discounted']),
        );
    }

    public function testFragmentFormatsAllCountLikeThePage(): void
    {
        $em = $this->getEntityManager();
        for ($i = 0; $i < 1000; ++$i) {
            $em->persist((new Product())
                ->setSource(Product::SOURCE_MERCATOR)->setProductId('bulk-'.$i)->setTitle('Jogurt '.$i)
                ->setPrice(1.0)->setRegularPrice(1.0)->setUnit('kos')->setUnitPrice(1.0)->setUnitQuantity(1)
                ->setUrl('https://example.test/bulk-'.$i)->setPriceUpdatedAt(new \DateTime()));
        }
        $em->flush();

        $page = trim($this->client->request('GET', '/', ['q' => 'jogurt'])->filter('[data-source-tile-all] [data-count="all"]')->text());
        $fragment = trim($this->client->request('GET', '/rezultati', ['q' => 'jogurt'])->filter('#result-counts [data-count="all"]')->text());

        self::assertSame('1.000', $page);
        self::assertSame($page, $fragment);
    }

    public function testFragmentCountsWithDiscountSwitch(): void
    {
        $crawler = $this->client->request('GET', '/rezultati', ['q' => 'mleko', 'd' => '1']);

        self::assertSame(
            ['all' => '1', 'mercator' => '1 izdelek', 'spar' => '0 izdelkov', 'discounted' => '1 izdelek'],
            $this->fragmentCounts($crawler, ['all', 'mercator', 'spar', 'discounted']),
        );
    }

    public function testStoreCountsWithoutSearchTermsAreCached(): void
    {
        $mercator = '#result-counts [data-count="'.Product::SOURCE_MERCATOR.'"]';

        $this->client->request('GET', '/rezultati');
        self::assertSame('1', $this->client->getCrawler()->filter($mercator)->attr('data-value'));

        $this->createProduct(['title' => 'Jogurt navadni 180 g', 'source' => Product::SOURCE_MERCATOR, 'price' => 0.39, 'regularPrice' => 0.49, 'discount' => 20]);

        $this->client->request('GET', '/rezultati');
        self::assertSame('1', $this->client->getCrawler()->filter($mercator)->attr('data-value'), 'the counts without search terms come from the cache');

        $this->client->request('GET', '/rezultati', ['q' => 'jogurt']);
        self::assertSame('0', $this->client->getCrawler()->filter('#result-counts [data-count="'.Product::SOURCE_SPAR.'"]')->attr('data-value'), 'the counts for search terms are not cached');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedQueryProvider')]
    public function testFragmentRejectsMalformedQuery(array $query): void
    {
        $this->client->request('GET', '/rezultati', $query);

        self::assertResponseStatusCodeSame(400);
    }

    public function testFragmentCountsSearchTermOncePerSession(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko']);
        $this->client->request('GET', '/rezultati', ['q' => 'mleko', 'd' => '1']);

        $count = $this->getEntityManager()->getRepository(SearchTermCount::class)->find('mleko');
        self::assertSame(1, $count->getCount());
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, string>
     */
    private function fragmentCounts(\Symfony\Component\DomCrawler\Crawler $crawler, array $keys): array
    {
        $counts = [];
        foreach ($keys as $key) {
            $counts[$key] = trim($crawler->filter('#result-counts [data-count="'.$key.'"]')->text());
        }

        return $counts;
    }

    public function testOldPricesAreAddedWithTheAddressParameter(): void
    {
        $this->client->request('GET', '/?q=mleko');
        self::assertSelectorExists('[data-old-toggle][aria-checked="false"]:not([disabled])');
        self::assertSelectorTextSame('[data-old-toggle] [data-count="old"]', '1 izdelek');

        $this->client->request('GET', '/?q=mleko&o=1');
        self::assertSelectorExists('[data-old-toggle][aria-checked="true"]:not([disabled])');
        self::assertSelectorExists('aside [data-reset-filters]:not([hidden])');
        self::assertSelectorTextContains('[data-active-filters]', 'Tudi starejše cene');
        self::assertSelectorNotExists('#search-form [name="o"]');

        self::assertEqualsCanonicalizing(
            [$this->milkDiscounted->getId(), $this->milkSpar->getId(), $this->deletedMilk->getId()],
            $this->listedProductIds(),
        );

        $crawler = $this->client->request('GET', '/rezultati?q=mleko&o=1');
        self::assertSame(
            ['all' => '3', 'tus' => '1 izdelek', 'old' => '1 izdelek'],
            $this->fragmentCounts($crawler, ['all', 'tus', 'old']),
        );

        $crawler = $this->client->request('GET', '/rezultati?q=mleko');
        self::assertCount(2, $this->listedProductIds());
        self::assertSame(['all' => '2', 'old' => '1 izdelek'], $this->fragmentCounts($crawler, ['all', 'old']));
    }

    public function testOldPricesStayWithinTheChosenStores(): void
    {
        $crawler = $this->client->request('GET', '/rezultati?q=mleko&o=1&sources[]=spar');

        self::assertSame([$this->milkSpar->getId()], $this->listedProductIds());
        self::assertSame(['old' => '0 izdelkov'], $this->fragmentCounts($crawler, ['old']));
        self::assertSelectorNotExists('[data-old-notice]');
    }

    public function testDiscountedOnlyIgnoresOldPrices(): void
    {
        $this->client->request('GET', '/?q=mleko&d=1&o=1');
        self::assertSelectorExists('[data-old-toggle][aria-checked="false"][disabled]');
        self::assertSelectorTextSame('[data-old-toggle] [data-count="old"]', 'le brez »Samo znižani«');

        $crawler = $this->client->request('GET', '/rezultati?q=mleko&o=1&d=1');

        self::assertSame([$this->milkDiscounted->getId()], $this->listedProductIds());
        self::assertSame(['old' => 'le brez »Samo znižani«'], $this->fragmentCounts($crawler, ['old']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('noTermQueryProvider')]
    public function testOldPricesNeedASearchTerm(string $query): void
    {
        $agedLidl = $this->createProduct(['title' => 'Mleko Lidl', 'source' => Product::SOURCE_LIDL, 'discount' => 30, 'priceUpdatedAt' => new \DateTime('-91 days')]);

        $this->client->request('GET', '/?'.$query);

        self::assertSelectorExists('[data-old-toggle][aria-checked="false"][disabled]');
        self::assertSelectorTextSame('[data-old-toggle] [data-count="old"]', 'le pri iskanju');
        self::assertNotContains($this->deletedMilk->getId(), $this->listedProductIds());
        self::assertNotContains($agedLidl->getId(), $this->listedProductIds());

        $crawler = $this->client->request('GET', '/rezultati?'.$query);
        self::assertSame(['old' => 'le pri iskanju'], $this->fragmentCounts($crawler, ['old']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noTermQueryProvider(): iterable
    {
        yield 'no term' => ['o=1'];
        yield 'term too short' => ['q=ml&o=1'];
    }

    /**
     * @return iterable<string, array{list<string>, int, bool}> shops of the current products, number of old ones, offered
     */
    public static function offerOldProvider(): iterable
    {
        yield 'no current product, one old' => [[], 1, true];
        yield 'as many old as current' => [[Product::SOURCE_MERCATOR], 1, false];
        yield 'more old than current' => [[Product::SOURCE_MERCATOR], 2, true];
        yield 'nine products from two shops' => [[...array_fill(0, 8, Product::SOURCE_MERCATOR), Product::SOURCE_SPAR], 10, true];
        yield 'ten products' => [[...array_fill(0, 9, Product::SOURCE_MERCATOR), Product::SOURCE_SPAR], 11, false];
        yield 'three shops' => [[Product::SOURCE_MERCATOR, Product::SOURCE_SPAR, Product::SOURCE_HOFER], 4, false];
    }

    /**
     * @param list<string> $currentShops
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('offerOldProvider')]
    public function testOldPricesAreOfferedWhenASearchFindsLittle(array $currentShops, int $old, bool $offered): void
    {
        $this->createTeas($currentShops, $old);

        $this->client->request('GET', '/', ['q' => 'čaj']);

        self::assertSelectorCount($offered ? 1 : 0, '[data-old-set="1"]');
    }

    public function testOldPriceOfferCountsOnlyTheChosenShops(): void
    {
        $this->createTeas([Product::SOURCE_MERCATOR, Product::SOURCE_SPAR, Product::SOURCE_HOFER], 0);
        $this->createTeas([], 4);

        $this->client->request('GET', '/', ['q' => 'čaj']);
        self::assertSelectorNotExists('[data-old-set]');

        $this->client->request('GET', '/', ['q' => 'čaj', 'sources' => [Product::SOURCE_MERCATOR]]);
        self::assertSelectorExists('[data-old-set="1"]');
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function oldPriceNoticeProvider(): iterable
    {
        yield 'two' => [2, 'Poznamo še 2 izdelka s starejšima cenama.', 'Prikaži ju'];
        yield 'three' => [3, 'Poznamo še 3 izdelke s starejšimi cenami.', 'Prikaži jih'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oldPriceNoticeProvider')]
    public function testOldPriceNoticeOffersThem(int $old, string $text, string $button): void
    {
        $this->createTeas([Product::SOURCE_MERCATOR], $old);

        $this->client->request('GET', '/', ['q' => 'čaj']);

        self::assertSelectorTextSame('[data-old-notice] [data-results-notice]', $text);
        self::assertSelectorTextSame('[data-old-notice] [data-old-set="1"]', $button);
    }

    public function testOldPriceNoticeHidesShownOldPrices(): void
    {
        $this->createTeas([Product::SOURCE_MERCATOR], 1);

        $this->client->request('GET', '/', ['q' => 'čaj', 'o' => '1']);
        self::assertSelectorTextSame('[data-old-notice] [data-results-notice]', 'Starejše cene (1 izdelek) morda ne veljajo več.');
        self::assertSelectorTextSame('[data-old-notice] [data-old-set="0"]', 'Skrij jih');

        $this->createTeas([], 1);
        $this->client->request('GET', '/', ['q' => 'čaj', 'd' => '1']);
        self::assertSelectorNotExists('[data-old-set]');
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function oldPriceEmptyStateProvider(): iterable
    {
        yield 'one' => [1, '1 izdelek s starejšo ceno', 'Prikaži ga'];
        yield 'five' => [5, '5 izdelkov s starejšimi cenami', 'Prikaži jih'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oldPriceEmptyStateProvider')]
    public function testEmptyStateOffersOldPrices(int $old, string $products, string $button): void
    {
        $this->createTeas([], $old);

        $this->client->request('GET', '/', ['q' => 'čaj']);
        self::assertSelectorTextSame('[data-empty-state] h3', 'Za »čaj« trenutno ni zadetkov.');
        self::assertSelectorTextSame('[data-empty-state] [data-results-notice]', 'Poznamo pa '.$products.'.');
        self::assertSelectorTextSame('[data-empty-state] [data-old-set="1"]', $button);
        self::assertSelectorNotExists('[data-empty-state] [data-reset-filters]');

        $this->client->request('GET', '/', ['q' => 'čaj', 'sources' => [Product::SOURCE_MERCATOR]]);
        self::assertSelectorTextSame('[data-empty-state] h3', 'Za izbrane filtre trenutno ni izdelkov.');
        self::assertSelectorTextSame('[data-empty-state] [data-results-notice]', 'Pri istih filtrih poznamo '.$products.'.');
        self::assertSelectorTextSame('[data-empty-state] [data-old-set="1"]', $button);
        self::assertSelectorExists('[data-empty-state] [data-reset-filters]');
    }

    public function testOldPriceWordingForLargeNumbers(): void
    {
        $template = self::getContainer()->get('twig')->createTemplate("{% import 'index/_macros.html.twig' as m %}{{ m.starejsi(n) }}|{{ m.prikazi(n) }}");

        self::assertSame('101 izdelek s starejšo ceno|Prikaži jih', $template->render(['n' => 101]));
        self::assertSame('102 izdelka s starejšima cenama|Prikaži jih', $template->render(['n' => 102]));
    }

    /**
     * Products only the search term "čaj" finds: one current one per shop listed, and $old old Mercator ones.
     *
     * @param list<string> $currentShops
     */
    private function createTeas(array $currentShops, int $old): void
    {
        foreach ($currentShops as $source) {
            $this->createProduct(['title' => 'Zeliščni čaj', 'source' => $source]);
        }
        for ($i = 0; $i < $old; ++$i) {
            $this->createProduct(['title' => 'Zeliščni čaj', 'deletedAt' => new \DateTime()]);
        }
    }

    public function testUnknownSortFallsBackToDefault(): void
    {
        $this->client->request('GET', '/', ['q' => 'mleko', 'sort' => 'bogus']);

        self::assertResponseIsSuccessful();
        $ids = $this->listedProductIds();
        self::assertContains($this->milkDiscounted->getId(), $ids);
        self::assertContains($this->milkSpar->getId(), $ids);
    }

    public function testChartShowsOnlyViewControlsWithoutPeriodOptions(): void
    {
        $crawler = $this->client->request('GET', '/');
        $buttons = $crawler->filter('#history-body button');

        self::assertSame(['Graf', 'Podatki'], $buttons->extract(['_text']));
        self::assertSelectorExists('#history-period');
    }

    public function testChartReturnsPriceHistory(): void
    {
        $this->createPriceHistory($this->milkDiscounted, ['price' => 1.29, 'regularPrice' => 1.29, 'discount' => null]);
        $this->createPriceHistory($this->milkDiscounted);

        $this->client->request('GET', '/chart/'.$this->milkDiscounted->getId());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');
        $data = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('Mleko polnomastno 1 l', $data['title']);
        self::assertSame('Mercator', $data['store']);
        self::assertSame(0.99, $data['price']);
        self::assertArrayHasKey('unitPrice', $data);
        self::assertArrayHasKey('unit', $data);
        self::assertCount(2, $data['records']);
        self::assertSame([1.29, 0.99], array_column($data['records'], 'price'));
        foreach ($data['records'] as $record) {
            self::assertArrayHasKey('date', $record);
            self::assertArrayHasKey('unitPrice', $record);
        }
    }

    public function testChartRequiresNumericId(): void
    {
        $this->client->request('GET', '/chart/abc');

        self::assertResponseStatusCodeSame(404);
    }

    public function testChartForUnknownProduct(): void
    {
        $this->client->request('GET', '/chart/999999999');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'Product not found.'], json_decode($this->client->getResponse()->getContent(), true));
    }

    public function testChartWithoutHistory(): void
    {
        $this->client->request('GET', '/chart/'.$this->milkSpar->getId());

        self::assertResponseStatusCodeSame(404);
    }

    public function testDiscountedRowShowsPreviousPriceAndBadge(): void
    {
        $crawler = $this->client->request('GET', '/', ['q' => 'mleko']);

        $discounted = $crawler->filter('[data-product-id="'.$this->milkDiscounted->getId().'"]');
        self::assertStringContainsString('1,29', $discounted->filter('s')->text());
        self::assertStringContainsString('−23 %', $discounted->text());
        self::assertCount(0, $crawler->filter('[data-product-id="'.$this->milkSpar->getId().'"] s'));
    }

    public function testHistoryButtonNeedsMoreThanTwoRecords(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->createPriceHistory($this->milkDiscounted);
        }
        for ($i = 0; $i < 2; ++$i) {
            $this->createPriceHistory($this->milkSpar);
        }

        $this->client->request('GET', '/', ['q' => 'mleko']);

        self::assertSelectorExists('[data-history-id="'.$this->milkDiscounted->getId().'"]');
        self::assertSelectorNotExists('[data-history-id="'.$this->milkSpar->getId().'"]');
    }

    public function testUnitSortIsOneListWithoutUnitHeadings(): void
    {
        $litre = $this->createProduct(['title' => 'Sok 1 l', 'unit' => 'l', 'unitPrice' => 1.5]);
        $kilo = $this->createProduct(['title' => 'Sok 1 kg', 'unit' => 'kg', 'unitPrice' => 1.2]);

        $crawler = $this->client->request('GET', '/', ['q' => 'sok', 'sort' => 'unit-asc']);

        self::assertSame([$kilo->getId(), $litre->getId()], $this->listedProductIds());
        self::assertCount(0, $crawler->filter('#results h3'));
    }

    public function testSearchListsUnitPriceFirst(): void
    {
        $crawler = $this->client->request('GET', '/', ['q' => 'mleko']);

        self::assertCount(1, $crawler->filter('#results .unit-first'));
        // The formatted price has a no-break space before €.
        self::assertSame('1,00 €', preg_replace('/\s/u', ' ', $crawler->filter('[data-product-id="'.$this->milkDiscounted->getId().'"] .row-unit strong')->text()));

        $crawler = $this->client->request('GET', '/', ['q' => 'mleko', 'sort' => 'price-asc']);

        self::assertCount(0, $crawler->filter('#results .unit-first'));
    }

    public function testPartialMatchesFollowUnderTheirOwnHeading(): void
    {
        $drink = $this->createProduct(['title' => 'Napitek z jogurtom', 'unit' => 'l', 'unitPrice' => 0.50]);
        $yogurt = $this->createProduct(['title' => 'Jogurt navadni 1 l', 'unit' => 'l', 'unitPrice' => 1.80]);

        $crawler = $this->client->request('GET', '/', ['q' => 'jogurt']);

        self::assertSame([$yogurt->getId(), $drink->getId()], $this->listedProductIds());
        self::assertSame(['Drugi zadetki'], $crawler->filter('#results h3')->each(fn ($h) => trim($h->text())));
        self::assertSelectorTextContains('#results', 'Pri teh izdelkih je »jogurt« le del daljše besede.');
    }

    public function testNoPartialHeadingWhenEveryMatchIsPartial(): void
    {
        $this->createProduct(['title' => 'Napitek z jogurtom']);

        $this->client->request('GET', '/', ['q' => 'jogur']);

        self::assertCount(1, $this->listedProductIds());
        self::assertSelectorTextNotContains('#results', 'Drugi zadetki');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tooShortQueryProvider(): iterable
    {
        yield 'two letters' => ['jo'];
        yield 'two letters with diacritics' => ['čž'];
        yield 'two one-letter words' => ['a b'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tooShortQueryProvider')]
    public function testTooShortQueryExplainsTheDealsList(string $query): void
    {
        $crawler = $this->client->request('GET', '/', ['q' => $query]);

        self::assertSelectorTextContains('#query-hint', 'Vpišite vsaj 3 znake.');
        self::assertSame('query-hint', $crawler->filter('#q')->attr('aria-describedby'));
        self::assertSelectorTextContains('#results-heading', 'Najbolj znižani izdelki');
        self::assertSame([$this->bread->getId(), $this->milkDiscounted->getId()], $this->listedProductIds());

        $this->client->request('GET', '/rezultati', ['q' => $query]);

        self::assertSelectorTextContains('#query-hint', 'Vpišite vsaj 3 znake.');
    }

    public function testNoHintWithoutQueryOrWithThreeCharacters(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertSelectorNotExists('#query-hint');
        self::assertNull($crawler->filter('#q')->attr('aria-describedby'));

        $this->client->request('GET', '/', ['q' => 'mle']);

        self::assertSelectorNotExists('#query-hint');
        self::assertSelectorTextContains('#results-heading', '»mle«');
    }

    public function testEmptyStateOffersResetOnlyWithFilters(): void
    {
        $this->client->request('GET', '/', ['q' => 'nicnetakega']);
        self::assertSelectorExists('[data-empty-state]');
        self::assertSelectorNotExists('[data-empty-state] [data-reset-filters]');
        self::assertSelectorExists('aside [data-reset-filters][hidden]');

        $this->client->request('GET', '/?q=nicnetakega&o=1');
        self::assertSelectorTextContains('[data-empty-state] h3', 'Za »nicnetakega« ni zadetkov.');
        self::assertSelectorNotExists('[data-empty-state] [data-reset-filters]');

        $this->client->request('GET', '/?q=kruh&sources[]=spar');
        self::assertSelectorExists('[data-empty-state] [data-reset-filters]');
        self::assertSelectorExists('aside [data-reset-filters]:not([hidden])');
    }

    public function testRetailerLinkOnlyForHttpUrls(): void
    {
        $evil = $this->createProduct(['title' => 'Zlobni izdelek', 'url' => 'javascript:alert(1)']);

        $crawler = $this->client->request('GET', '/', ['q' => 'zlobni']);

        $row = $crawler->filter('[data-product-id="'.$evil->getId().'"]');
        self::assertCount(1, $row);
        self::assertCount(0, $row->filter('a'));
        self::assertCount(1, $this->client->request('GET', '/', ['q' => 'mleko'])->filter('[data-product-id="'.$this->milkDiscounted->getId().'"] a[rel="nofollow noopener noreferrer"]'));
    }

    public function testStalePriceShowsDaysSinceRefresh(): void
    {
        $old = $this->createProduct(['title' => 'Stari izdelek', 'priceUpdatedAt' => new \DateTime('-3 days')]);
        $yesterday = $this->createProduct(['title' => 'Vcerajsnji izdelek', 'priceUpdatedAt' => new \DateTime('-1 day')]);

        $crawler = $this->client->request('GET', '/', ['q' => 'izdelek']);

        self::assertStringContainsString('osveženo pred 3 dnevi', $crawler->filter('[data-product-id="'.$old->getId().'"]')->text());
        self::assertStringContainsString('osveženo pred 1 dnevom', $crawler->filter('[data-product-id="'.$yesterday->getId().'"]')->text());

        $crawler = $this->client->request('GET', '/', ['q' => 'mleko']);
        self::assertCount(0, $crawler->filter('[data-row-stale]'));
    }

    public function testOldPriceRowIsGreyWithItsAge(): void
    {
        $offer = $this->createProduct(['title' => 'Mleko akcijsko 1 l', 'price' => 0.50, 'regularPrice' => 1.00, 'discount' => 50, 'priceUpdatedAt' => new \DateTime('-122 days'), 'deletedAt' => new \DateTime()]);

        $crawler = $this->client->request('GET', '/', ['q' => 'mleko', 'o' => '1']);

        $row = $crawler->filter('[data-product-id="'.$offer->getId().'"]');
        self::assertSame('Cena izpred 4 mesecev', $row->filter('[data-row-age]')->text());
        self::assertCount(0, $row->filter('s, [data-row-stale]'));
        self::assertStringNotContainsString('−50 %', $row->text());
        self::assertDoesNotMatchRegularExpression('/(text|bg)-red-/', $row->outerHtml());

        $current = $crawler->filter('[data-product-id="'.$this->milkDiscounted->getId().'"]');
        self::assertCount(1, $current->filter('s'));
        self::assertStringContainsString('−23 %', $current->text());
        self::assertCount(0, $current->filter('[data-row-age]'));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function oldPriceAgeProvider(): iterable
    {
        yield 'last day counted in days' => [59, '59 dni'];
        yield 'first month count' => [60, '2 mesecev'];
        yield 'four months' => [122, '4 mesecev'];
        yield 'last month count' => [730, '23 mesecev'];
        yield 'first year count' => [731, '2 let'];
        yield 'three years' => [1096, '3 let'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oldPriceAgeProvider')]
    public function testOldPriceAge(int $days, string $age): void
    {
        $product = $this->createProduct(['title' => 'Stari sir', 'priceUpdatedAt' => new \DateTime("-$days days"), 'deletedAt' => new \DateTime()]);

        $crawler = $this->client->request('GET', '/', ['q' => 'sir', 'o' => '1']);

        self::assertSame('Cena izpred '.$age, $crawler->filter('[data-product-id="'.$product->getId().'"] [data-row-age]')->text());
    }

    public function testLegalPages(): void
    {
        foreach (['/pravno-obvestilo' => 'Pravno obvestilo', '/pogoji-uporabe' => 'Pogoji uporabe'] as $path => $title) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('title', $title);
            self::assertNotEmpty($this->client->getCrawler()->filter('meta[name="description"]')->attr('content'), "$path has a search description");
        }
    }

    public function testPostIsNotAllowed(): void
    {
        $this->client->request('POST', '/');

        self::assertResponseStatusCodeSame(405);
    }
}
