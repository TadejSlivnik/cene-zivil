<?php

namespace App\Tests\Integration\Repository;

use App\Entity\Product;
use App\Entity\ProductSort;
use App\Repository\ProductRepository;
use App\Sync\ShopSyncs;
use App\Tests\Support\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProductRepositoryTest extends KernelTestCase
{
    use ProductFactory;

    /** @var array<string, Product> */
    private array $p = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->p['A'] = $this->createProduct(['title' => 'sorttest A', 'price' => 2.00, 'regularPrice' => 2.00, 'unit' => 'l', 'unitPrice' => 4.00, 'discount' => null]);
        $this->p['B'] = $this->createProduct(['title' => 'sorttest B', 'price' => 1.00, 'regularPrice' => 2.00, 'unit' => 'kg', 'unitPrice' => 10.00, 'discount' => 50]);
        $this->p['C'] = $this->createProduct(['title' => 'sorttest C', 'price' => 3.00, 'regularPrice' => 4.00, 'unit' => 'l', 'unitPrice' => 1.50, 'discount' => 25]);
        $this->p['D'] = $this->createProduct(['title' => 'sorttest D', 'price' => 0.50, 'regularPrice' => 0.50, 'unit' => 'kos', 'unitPrice' => 0.50, 'discount' => null]);
        $this->p['E'] = $this->createProduct(['title' => 'sorttest E', 'price' => 5.00, 'regularPrice' => 5.00, 'unit' => 'm', 'unitPrice' => 2.00, 'discount' => null]);
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return iterable<string, array{ProductSort, string}>
     */
    public static function sortProvider(): iterable
    {
        yield 'price ascending' => [ProductSort::PriceAsc, 'DBACE'];
        yield 'price descending' => [ProductSort::PriceDesc, 'ECABD'];
        yield 'discount descending' => [ProductSort::DiscountDesc, 'BCEAD'];
        yield 'unit price ascending, units mixed' => [ProductSort::UnitAsc, 'DCEAB'];
        yield 'unit price descending, units mixed' => [ProductSort::UnitDesc, 'BAECD'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sortProvider')]
    public function testSortOrder(ProductSort $sort, string $expected): void
    {
        self::assertSame($this->ids($expected), $this->ids(null, $this->repository()->findByTerms(['sorttest'], false, [], $sort)));
    }

    public function testDiscountedOnlyDefaultsToDiscountOrder(): void
    {
        self::assertSame($this->ids('BC'), $this->ids(null, $this->repository()->findByTerms(['sorttest'], true)));
    }

    public function testSearchDefaultsToUnitPriceOrder(): void
    {
        self::assertSame($this->ids('DCEAB'), $this->ids(null, $this->repository()->findByTerms(['sorttest'])));
    }

    /**
     * @return iterable<string, array{ProductSort}>
     */
    public static function everySortProvider(): iterable
    {
        foreach (ProductSort::cases() as $sort) {
            yield $sort->value => [$sort];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('everySortProvider')]
    public function testWholeWordMatchesComeBeforePartialOnes(ProductSort $sort): void
    {
        $partial = $this->createProduct(['title' => 'Balzam s kokosovim zlmlekom', 'unit' => 'l', 'price' => 0.10, 'regularPrice' => 0.20, 'discount' => 50, 'unitPrice' => 0.10]);
        $whole = $this->createProduct(['title' => 'Trajno ZLMLEKO, 1 l', 'unit' => 'l', 'price' => 0.89, 'regularPrice' => 0.99, 'discount' => 10, 'unitPrice' => 0.89]);

        $found = $this->repository()->findByTerms(['zlmleko'], false, [], $sort);

        self::assertSame([$whole->getId(), $partial->getId()], $this->ids(null, $found));
        self::assertSame([$partial->getId() => true], $this->repository()->partialMatchIds(['zlmleko'], $this->ids(null, $found)));
    }

    public function testWholeWordMatchIgnoresDiacriticsLikeTheSearch(): void
    {
        $tea = $this->createProduct(['title' => 'ZELENI ZLČAJ, 20/1']);

        $found = $this->repository()->findByTerms(['zlcaj']);

        self::assertSame([$tea->getId()], $this->ids(null, $found));
        self::assertSame([], $this->repository()->partialMatchIds(['zlcaj'], [$tea->getId()]));
    }

    public function testWholeWordMatchIgnoresLatinAccentsLikeTheSearch(): void
    {
        $muller = $this->createProduct(['title' => 'Jogurt ZLMÜLLER, 500 g']);
        $carre = $this->createProduct(['title' => 'Fin zlcarré čokolada']);
        $partial = $this->createProduct(['title' => 'Zlmüllerjev jogurt']);

        self::assertSame([$muller->getId(), $partial->getId()], $this->ids(null, $this->repository()->findByTerms(['zlmuller'])));
        self::assertSame([$partial->getId() => true], $this->repository()->partialMatchIds(['zlmuller'], [$muller->getId(), $partial->getId()]));
        self::assertSame([], $this->repository()->partialMatchIds(['zlmüller'], [$muller->getId()]));
        self::assertSame([], $this->repository()->partialMatchIds(['zlcarre'], [$carre->getId()]));
    }

    public function testEanMatchCountsAsWholeWord(): void
    {
        $product = $this->createProduct(['title' => 'Brez kode v imenu', 'ean' => ',3830000000999,']);

        self::assertSame([], $this->repository()->partialMatchIds(['3830000000999'], [$product->getId()]));
    }

    public function testEveryTermMustBeAWholeWord(): void
    {
        $both = $this->createProduct(['title' => 'Zlsveze zlmleko', 'unitPrice' => 2.00]);
        $one = $this->createProduct(['title' => 'Zlsveze zlmlekovo', 'unitPrice' => 1.00]);

        $found = $this->repository()->findByTerms(['zlsveze', 'zlmleko']);

        self::assertSame([$both->getId(), $one->getId()], $this->ids(null, $found));
        self::assertSame([$one->getId() => true], $this->repository()->partialMatchIds(['zlsveze', 'zlmleko'], $this->ids(null, $found)));
    }

    public function testWholeWordPatternEscapesTheTerm(): void
    {
        self::assertSame('(?i)(^|[^\p{L}\p{N}])3\.5 [zžźż][iìíîïīį][tťţ][cčćçĉċ][eèéêëēėęě]($|[^\p{L}\p{N}])', ProductRepository::wholeWordPattern('3.5 Žitče'));
    }

    public function testWildcardsInATermAreMatchedLiterally(): void
    {
        $percent = $this->createProduct(['title' => 'Zlkakav 100% v prahu']);
        $this->createProduct(['title' => 'Zlkakav 100 g']);
        $underscore = $this->createProduct(['title' => 'Zlkakav a_b']);
        $backslash = $this->createProduct(['title' => 'Zlkakav a\b']);

        self::assertSame([$percent->getId()], $this->ids(null, $this->repository()->findByTerms(['zlkakav', '100%'])));
        self::assertSame([], $this->repository()->findByTerms(['zlkakav', '%%%']));
        self::assertSame([$underscore->getId()], $this->ids(null, $this->repository()->findByTerms(['zlkakav', 'a_b'])));
        self::assertSame([$backslash->getId()], $this->ids(null, $this->repository()->findByTerms(['zlkakav', 'a\b'])));
        self::assertSame([], $this->repository()->partialMatchIds(['100%'], [$percent->getId()]));
    }

    public function testPercentageMatchesWithAndWithoutASpace(): void
    {
        $joined = $this->createProduct(['title' => 'Zlkakav 100% v prahu', 'unitPrice' => 1.00]);
        $spaced = $this->createProduct(['title' => 'Zlkakav 100 % v prahu', 'unitPrice' => 2.00]);
        $longer = $this->createProduct(['title' => 'Zlkakav 2100 % v prahu', 'unitPrice' => 0.50]);
        $this->createProduct(['title' => 'Zlkakav 100 g']);
        $ids = [$joined->getId(), $spaced->getId(), $longer->getId()];

        self::assertSame($ids, $this->ids(null, $this->repository()->findByTerms(['zlkakav', '100%'])));
        self::assertSame([$longer->getId() => true], $this->repository()->partialMatchIds(['zlkakav', '100%'], $ids));
        self::assertSame(3, array_sum(array_column($this->repository()->countBySource(['zlkakav', '100%']), 'total')));
    }

    public function testWildcardIsNotAWholeEan(): void
    {
        $product = $this->createProduct(['title' => 'Brez kode v imenu', 'ean' => ',3830000000999,']);

        self::assertSame([$product->getId() => true], $this->repository()->partialMatchIds(['%'], [$product->getId()]));
    }

    public function testCountBySource(): void
    {
        $this->createProduct(['title' => 'counttest a', 'source' => Product::SOURCE_MERCATOR]);
        $this->createProduct(['title' => 'counttest b', 'source' => Product::SOURCE_MERCATOR, 'discount' => 20]);
        $this->createProduct(['title' => 'counttest c', 'source' => Product::SOURCE_SPAR, 'discount' => 10]);
        $this->createProduct(['title' => 'counttest d', 'source' => Product::SOURCE_HOFER, 'deletedAt' => new \DateTime()]);
        $this->createProduct(['title' => 'other', 'source' => Product::SOURCE_LIDL]);
        $this->createProduct(['title' => 'counttest e', 'source' => Product::SOURCE_LIDL, 'discount' => 30, 'priceUpdatedAt' => new \DateTime('today -91 days')]);

        $counts = $this->repository()->countBySource(['counttest']);

        self::assertSame(array_keys(Product::SOURCES), array_keys($counts));
        self::assertSame(['total' => 2, 'discounted' => 1, 'old' => 0], $counts[Product::SOURCE_MERCATOR]);
        self::assertSame(['total' => 1, 'discounted' => 1, 'old' => 0], $counts[Product::SOURCE_SPAR]);
        foreach ([Product::SOURCE_HOFER, Product::SOURCE_LIDL] as $source) {
            self::assertSame(['total' => 0, 'discounted' => 0, 'old' => 1], $counts[$source]);
        }
        foreach ([Product::SOURCE_DM, Product::SOURCE_TUS] as $source) {
            self::assertSame(['total' => 0, 'discounted' => 0, 'old' => 0], $counts[$source]);
        }
    }

    public function testOldPricesAreLeftOutUnlessAskedFor(): void
    {
        $aged = new \DateTime('today -91 days');
        $lidl = $this->createProduct(['title' => 'zlstaro', 'source' => Product::SOURCE_LIDL]);
        $mercator = $this->createProduct(['title' => 'zlstaro', 'source' => Product::SOURCE_MERCATOR, 'priceUpdatedAt' => $aged]);
        $old = [
            $this->createProduct(['title' => 'zlstaro', 'source' => Product::SOURCE_LIDL, 'priceUpdatedAt' => $aged])->getId(),
            $this->createProduct(['title' => 'zlstaro', 'source' => Product::SOURCE_DM, 'priceUpdatedAt' => $aged])->getId(),
            $this->createProduct(['title' => 'zlstaro', 'source' => Product::SOURCE_SPAR, 'deletedAt' => new \DateTime()])->getId(),
        ];

        self::assertSame([$lidl->getId(), $mercator->getId()], $this->ids(null, $this->repository()->findByTerms(['zlstaro'])));

        $all = $this->repository()->findByTerms(['zlstaro'], withOld: true);

        self::assertSame([$lidl->getId(), $mercator->getId(), ...$old], $this->ids(null, $all));
        self::assertSame($old, $this->ids(null, array_values(array_filter($all, fn (Product $product) => $product->isOld()))));
    }

    public function testOldDiscountSortsAsNoDiscount(): void
    {
        $deleted = $this->createProduct(['title' => 'zlpopust', 'regularPrice' => 2.00, 'discount' => 50, 'deletedAt' => new \DateTime()]);
        $plain = $this->createProduct(['title' => 'zlpopust']);
        $discounted = $this->createProduct(['title' => 'zlpopust', 'discount' => 10]);

        $found = $this->repository()->findByTerms(['zlpopust'], sort: ProductSort::DiscountDesc, withOld: true);

        self::assertSame([$discounted->getId(), $plain->getId(), $deleted->getId()], $this->ids(null, $found));
    }

    public function testDiscountedOnlyLeavesOutAnOldPrice(): void
    {
        $this->createProduct(['title' => 'zlakcija', 'source' => Product::SOURCE_LIDL, 'discount' => 30, 'priceUpdatedAt' => new \DateTime('today -91 days')]);

        self::assertSame([], $this->repository()->findByTerms(['zlakcija'], true));
    }

    /** A shop whose sync never deletes has to age by date, or its prices are never old. */
    public function testAgingSourcesAreTheShopsWhoseSyncNeverDeletes(): void
    {
        $syncs = self::getContainer()->get(ShopSyncs::class);
        $neverDelete = array_values(array_filter($syncs->getSources(), fn (string $source) => null === $syncs->get($source)->getDeleteProductsOlderThanDays()));

        self::assertEqualsCanonicalizing(Product::AGING_SOURCES, $neverDelete);
    }

    public function testCountPriceHistories(): void
    {
        $x = $this->createProduct(['title' => 'histtest x']);
        $y = $this->createProduct(['title' => 'histtest y']);
        for ($i = 0; $i < 3; ++$i) {
            $this->createPriceHistory($x);
        }

        self::assertSame([$x->getId() => 3], $this->repository()->countPriceHistories([$x->getId(), $y->getId()]));
        self::assertSame([], $this->repository()->countPriceHistories([]));
    }

    private function repository(): ProductRepository
    {
        return $this->getEntityManager()->getRepository(Product::class);
    }

    /**
     * @param list<Product>|null $products
     *
     * @return list<int>
     */
    private function ids(?string $letters, ?array $products = null): array
    {
        if (null !== $products) {
            return array_map(fn (Product $product) => $product->getId(), $products);
        }

        return array_map(fn (string $letter) => $this->p[$letter]->getId(), str_split($letters));
    }
}
