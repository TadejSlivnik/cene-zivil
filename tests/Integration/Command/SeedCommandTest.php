<?php

namespace App\Tests\Integration\Command;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Sync\ProductUpdater;
use App\Tests\Seed\SeedResponseParser;
use App\Tests\Support\Fixtures;
use App\Tests\Support\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedCommandTest extends KernelTestCase
{
    use ProductFactory;

    protected function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testSeedsTheResponseFilesWithBackdatedHistory(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:seed'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Seeded', $tester->getDisplay());

        $em = $this->getEntityManager();
        $files = glob(Fixtures::path('seed/0').'/*.json');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $source = basename($file, '.json');
            $items = self::getContainer()->get(SeedResponseParser::class)->parse($source, Fixtures::json("seed/0/$source.json"));
            self::assertSame(count($items), $em->getRepository(Product::class)->count(['source' => $source]), "no $source item was dropped");
        }

        $expectedDates = array_map(
            fn (string $dir) => (new \DateTimeImmutable('-'.basename($dir).' days'))->format('Y-m-d'),
            glob(Fixtures::path('seed').'/*', \GLOB_ONLYDIR)
        );
        $dates = $em->getConnection()->fetchFirstColumn('SELECT DISTINCT DATE(created_at) FROM product_price_history');
        self::assertSame([], array_values(array_diff($dates, $expectedDates)), 'history rows are dated to a snapshot');
        self::assertContains((new \DateTimeImmutable('-84 days'))->format('Y-m-d'), $dates);

        $historyRows = array_map('intval', $em->getConnection()->fetchFirstColumn('SELECT COUNT(*) FROM product_price_history GROUP BY product_id'));
        self::assertNotContains(2, $historyRows, 'a product that changes price changes at least twice, so it shows the price chart');
        self::assertGreaterThanOrEqual(40, count(array_filter($historyRows, fn (int $rows) => $rows > 2)), 'most products that change price show the chart');
    }

    public function testSeedsACrossShopCatalog(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:seed'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $products = $em->getRepository(Product::class);

        foreach (array_keys(Product::SOURCES) as $source) {
            self::assertGreaterThanOrEqual(15, $products->count(['source' => $source]), "$source is stocked");
        }

        $milkSources = array_unique(array_map(fn (Product $p) => $p->getSource(), $products->findByTerms(['mleko'])));
        self::assertCount(count(Product::SOURCES), $milkSources, '"mleko" compares every shop');

        $sourcesByEan = [];
        foreach ($products->createQueryBuilder('p')->where('p.ean IS NOT NULL')->getQuery()->getResult() as $product) {
            foreach ($product->getEanArray() as $ean) {
                $sourcesByEan[$ean][$product->getSource()] = true;
            }
        }
        $shared = array_filter($sourcesByEan, fn (array $sources) => count($sources) >= 2);
        self::assertGreaterThanOrEqual(3, count($shared), 'EANs are shared between shops');

        $historyCounts = $em->createQuery('SELECT IDENTITY(h.product) AS product, COUNT(h.id) AS n FROM App\Entity\ProductPriceHistory h GROUP BY h.product')->getArrayResult();
        $changed = array_filter($historyCounts, fn (array $row) => $row['n'] >= 2);
        $share = count($changed) / $products->count([]);
        self::assertGreaterThanOrEqual(0.25, $share, 'about a third of the products change price');
        self::assertLessThanOrEqual(0.45, $share, 'most products stay flat');

        $updater = self::getContainer()->get(ProductUpdater::class);
        $histories = [];
        foreach ($em->getRepository(ProductPriceHistory::class)->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']) as $history) {
            $histories[$history->getProduct()->getId()][] = $updater->normalizePrice($history->getPrice());
        }
        $dippedAndRecovered = array_filter(
            $histories,
            fn (array $prices) => count($prices) >= 3 && min($prices) < $prices[0] && $prices[count($prices) - 1] === $prices[0]
        );
        self::assertNotEmpty($dippedAndRecovered, 'a promotion dips and recovers');

        self::assertGreaterThanOrEqual(10, count($products->findByTerms([], true)), 'the homepage has promotions');
    }

    public function testRefusesWhenTheProductTableHasRows(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:seed'));
        $this->createProduct();

        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        // the error block wraps long lines
        self::assertStringContainsString('already has 1 rows', preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(1, $this->getEntityManager()->getRepository(Product::class)->count([]));
        self::assertSame(0, $this->getEntityManager()->getRepository(ProductPriceHistory::class)->count([]));
    }

    public function testIsRegisteredInDevAndTestOnly(): void
    {
        self::assertTrue((new Application(self::bootKernel()))->has('app:seed'));
        // debug rebuilds the prod container when the config changes, so a stale var/cache/prod cannot pass
        self::assertFalse((new Application(self::bootKernel(['environment' => 'prod', 'debug' => true])))->has('app:seed'));
    }
}
