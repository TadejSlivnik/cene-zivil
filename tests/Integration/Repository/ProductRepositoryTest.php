<?php

namespace App\Tests\Integration\Repository;

use App\Entity\Product;
use App\Entity\ProductSort;
use App\Repository\ProductRepository;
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
        yield 'unit price ascending' => [ProductSort::UnitAsc, 'CABDE'];
        yield 'unit price descending' => [ProductSort::UnitDesc, 'ACBDE'];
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
