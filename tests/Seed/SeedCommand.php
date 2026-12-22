<?php

namespace App\Tests\Seed;

use App\Sync\ProductUpdater;
use App\Tests\Support\Fixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * This class and its response files live in tests/ (autoload-dev) and are registered only in dev and test
 * (config/services.yaml). Production installs with `composer install --no-dev`, so it has no such command.
 *
 * Imports tests/Fixtures/seed/<days ago>/<source>.json, oldest first, through SeedResponseParser and
 * ProductUpdater::updateProducts(), so rows match what a real sync writes. Gedmo stamps created_at/updated_at
 * on flush, so each snapshot's new rows are backdated with SQL afterwards. The files in tests/Fixtures/shops are not
 * seed data: they hold parser edge cases.
 *
 * It refuses to run when product has any row (soft-deleted included) and has no wipe mode. The whole import is
 * one transaction, so a failure leaves the database empty and the command can be run again.
 */
#[AsCommand(name: 'app:seed', description: 'Dev and test only: fill an empty database with products and price history from tests/Fixtures/seed')]
final class SeedCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductUpdater $productUpdater,
        private readonly SeedResponseParser $parser,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connection = $this->em->getConnection();

        $existing = (int) $connection->fetchOne('SELECT COUNT(*) FROM product');
        if ($existing > 0) {
            $io->error(sprintf('The product table already has %d rows. app:seed only fills an empty database, so seed data never mixes with real data.', $existing));

            return Command::FAILURE;
        }

        $snapshots = $this->snapshots();
        if (!$snapshots) {
            $io->error('No response files in tests/Fixtures/seed.');

            return Command::FAILURE;
        }

        $connection->transactional(function () use ($connection, $snapshots, $io): void {
            foreach ($snapshots as $daysAgo => $files) {
                $date = (new \DateTimeImmutable("-$daysAgo days"))->format('Y-m-d H:i:s');
                $lastProductId = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM product');
                $lastHistoryId = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM product_price_history');

                $counts = [];
                foreach ($files as $source => $path) {
                    $items = $this->parser->parse($source, json_decode(file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR));
                    $this->productUpdater->updateProducts($items);
                    $counts[] = $source.' '.count($items);
                }

                $connection->executeStatement(
                    'UPDATE product SET created_at = :date WHERE id > :id',
                    ['date' => $date, 'id' => $lastProductId]
                );
                $connection->executeStatement(
                    'UPDATE product_price_history SET created_at = :date, updated_at = :date WHERE id > :id',
                    ['date' => $date, 'id' => $lastHistoryId]
                );

                $io->writeln(sprintf('%d days ago: %s', $daysAgo, implode(', ', $counts)));
            }
        });

        $io->success(sprintf(
            'Seeded %d products with %d price-history rows.',
            $connection->fetchOne('SELECT COUNT(*) FROM product'),
            $connection->fetchOne('SELECT COUNT(*) FROM product_price_history')
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array<int, array<string, string>> days ago => source => path, oldest first
     */
    private function snapshots(): array
    {
        $snapshots = [];
        foreach (glob(Fixtures::path('seed').'/*/*.json') as $path) {
            $dir = basename(dirname($path));
            if (!ctype_digit($dir)) {
                throw new \UnexpectedValueException(sprintf('Seed snapshot directory "%s" must be a number of days.', $dir));
            }
            $snapshots[(int) $dir][basename($path, '.json')] = $path;
        }

        krsort($snapshots);
        foreach ($snapshots as &$files) {
            ksort($files);
        }

        return $snapshots;
    }
}
