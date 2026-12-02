<?php

namespace App\Tests\Integration\Command;

use App\Entity\CommandQueueImage;
use App\Entity\Product;
use App\Entity\ProductPriceHistory;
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

        $changed = $em->getConnection()->fetchFirstColumn('SELECT product_id FROM product_price_history GROUP BY product_id HAVING COUNT(*) >= 2');
        self::assertNotEmpty($changed, 'some products changed price');

        self::assertSame(0, $em->getRepository(CommandQueueImage::class)->count([]), 'no images are queued');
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
