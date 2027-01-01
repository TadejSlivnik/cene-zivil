<?php

namespace App\Tests\Integration\Command;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Tests\Support\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class HandlePromotionCommandTest extends KernelTestCase
{
    use ProductFactory;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testEndedPromotionResetsPriceToRegularPrice(): void
    {
        $ended = $this->createProduct(['source' => Product::SOURCE_LIDL, 'price' => 0.89, 'regularPrice' => 1.19, 'discount' => 25, 'unit' => 'kg', 'unitPrice' => 1.78, 'priceUpdatedAt' => new \DateTime('-2 days')]);
        $endedHistory = $this->createPriceHistory($ended, ['promotionEndsDate' => new \DateTime('-1 day')]);
        $running = $this->createProduct(['source' => Product::SOURCE_LIDL, 'price' => 2.00, 'regularPrice' => 3.00, 'discount' => 33, 'priceUpdatedAt' => new \DateTime('-2 days')]);
        $this->createPriceHistory($running, ['promotionEndsDate' => new \DateTime('+3 days')]);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:handle:promotions'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $em = $this->getEntityManager();
        $em->clear();

        $ended = $em->find(Product::class, $ended->getId());
        self::assertEqualsWithDelta(1.19, $ended->getPrice(), 0.000001);
        self::assertNull($ended->getDiscount());
        self::assertEqualsWithDelta(2.38, $ended->getUnitPrice(), 0.000001);
        self::assertNotNull($em->find(ProductPriceHistory::class, $endedHistory->getId())->getPromotionHandled());
        $newest = $em->getRepository(ProductPriceHistory::class)->findOneBy(['product' => $ended], ['id' => 'DESC']);
        self::assertEqualsWithDelta(1.19, $newest->getPrice(), 0.000001);
        self::assertNull($newest->getDiscount());
        self::assertEqualsWithDelta(2.38, $newest->getUnitPrice(), 0.000001);
        self::assertNull($newest->getPromotionEndsDate());
        self::assertSame(2, $em->getRepository(ProductPriceHistory::class)->count(['product' => $ended]), 'a history row records the reset');

        $running = $em->find(Product::class, $running->getId());
        self::assertEqualsWithDelta(2.00, $running->getPrice(), 0.000001);

        // Running it again does not handle the same promotion twice
        $tester->execute([]);
        $em->clear();
        self::assertSame(2, $em->getRepository(ProductPriceHistory::class)->count(['product' => $ended]));
    }

    public function testPromotionReplacedByANewerPriceIsNotReset(): void
    {
        $product = $this->createProduct(['source' => Product::SOURCE_LIDL, 'price' => 0.79, 'regularPrice' => 1.19, 'discount' => 34, 'priceUpdatedAt' => new \DateTime('-2 days')]);
        $rowA = $this->createPriceHistory($product, ['price' => 0.89, 'discount' => 25, 'promotionEndsDate' => new \DateTime('-1 day')]);
        $rowB = $this->createPriceHistory($product, ['price' => 0.79, 'discount' => 34, 'promotionEndsDate' => new \DateTime('+6 days')]);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:handle:promotions'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $em = $this->getEntityManager();
        $em->clear();

        $product = $em->find(Product::class, $product->getId());
        self::assertEqualsWithDelta(0.79, $product->getPrice(), 0.000001);
        self::assertSame(34, $product->getDiscount());
        self::assertNotNull($em->find(ProductPriceHistory::class, $rowA->getId())->getPromotionHandled());
        self::assertNull($em->find(ProductPriceHistory::class, $rowB->getId())->getPromotionHandled());
        self::assertSame(2, $em->getRepository(ProductPriceHistory::class)->count(['product' => $product]));
    }

    public function testPromotionTheSyncStoredAfterItEndedIsNotReset(): void
    {
        $product = $this->createProduct(['source' => Product::SOURCE_LIDL, 'price' => 0.89, 'regularPrice' => 1.19, 'discount' => 25]);
        $row = $this->createPriceHistory($product, ['promotionEndsDate' => new \DateTime('-1 day')]);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:handle:promotions'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $em = $this->getEntityManager();
        $em->clear();

        $product = $em->find(Product::class, $product->getId());
        self::assertEqualsWithDelta(0.89, $product->getPrice(), 0.000001);
        self::assertSame(25, $product->getDiscount());
        self::assertNotNull($em->find(ProductPriceHistory::class, $row->getId())->getPromotionHandled());
        self::assertSame(1, $em->getRepository(ProductPriceHistory::class)->count(['product' => $product]));
    }

    #[DataProvider('unlistedOffers')]
    public function testLidlOfferThatIsNoLongerListedIsReset(array $product, ?string $endsDate, bool $reset): void
    {
        $product = $this->createProduct([
            'source' => Product::SOURCE_LIDL, 'price' => 0.89, 'regularPrice' => 1.19, 'discount' => 25, 'unit' => 'kg', 'unitPrice' => 1.78,
            ...$product, 'priceUpdatedAt' => new \DateTime($product['priceUpdatedAt']),
        ]);
        $row = $this->createPriceHistory($product, ['promotionEndsDate' => $endsDate ? new \DateTime($endsDate) : null]);
        // as after the night the offer ended: the sync had stored the product again, so it was left at the offer price
        $row->setPromotionHandled(new \DateTime());
        $em = $this->getEntityManager();
        $em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:handle:promotions'));
        foreach (['first run', 'second run'] as $run) {
            $tester->execute([]);
            $tester->assertCommandIsSuccessful();
            $em->clear();

            $stored = $em->find(Product::class, $product->getId());
            self::assertEqualsWithDelta($reset ? 1.19 : 0.89, $stored->getPrice(), 0.000001, $run);
            self::assertSame($reset ? null : 25, $stored->getDiscount(), $run);
            self::assertEqualsWithDelta($reset ? 2.38 : 1.78, $stored->getUnitPrice(), 0.000001, $run);
            self::assertSame($reset ? 2 : 1, $em->getRepository(ProductPriceHistory::class)->count(['product' => $stored]), $run);
        }
    }

    public static function unlistedOffers(): iterable
    {
        yield 'stored after its end date, then dropped' => [['priceUpdatedAt' => '-5 days'], '-7 days', true];
        yield 'without an end date' => [['priceUpdatedAt' => '-5 days'], null, true];
        yield 'still listed after its end date' => [['priceUpdatedAt' => '-1 day'], '-7 days', false];
        yield 'not ended yet' => [['priceUpdatedAt' => '-5 days'], '+2 days', false];
        yield 'another shop' => [['priceUpdatedAt' => '-5 days', 'source' => Product::SOURCE_SPAR], '-7 days', false];
    }
}
