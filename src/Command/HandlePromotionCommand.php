<?php

namespace App\Command;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Sync\ProductUpdater;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Resets a product to its regular price once its promotion has ended (promotionEndsDate before today's midnight;
 * only the Lidl and Spar syncs record an end date). It runs while the night's syncs may still be running, so it resets
 * a promotion only while it is the product's newest price-history row and no sync has stored the product since it
 * ended: otherwise the sync stored the shop's current price. Every ended promotion is marked handled, reset or not.
 *
 * Lidl keeps listing some offers after their end date, so the sync stores the offer price again. Such an offer, and one
 * without a stored end date, is reset once no sync has stored the product for LIDL_UNLISTED_DAYS: every Lidl offer is
 * temporary, and Lidl no longer lists it.
 */
class HandlePromotionCommand extends AbstractCommand
{
    /** More than one day, so that a single failed sync resets nothing. */
    private const LIDL_UNLISTED_DAYS = 3;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductUpdater $productUpdater,
        ParameterBagInterface $parameterBag,
        LoggerInterface $logger,
    ) {
        $this->setName('app:handle:promotions');
        parent::__construct($parameterBag, $logger);
    }

    protected function executeCommand(InputInterface $input, OutputInterface $output): int
    {
        $midnight = (new \DateTime())->format('Y-m-d 00:00:00');

        $productPriceHistories = $this->em->getRepository(ProductPriceHistory::class)
            ->createQueryBuilder('p')
            ->addSelect('pr')
            ->innerJoin('p.product', 'pr')
            ->andWhere('p.promotionHandled IS NULL')
            ->andWhere('p.promotionEndsDate < :midnight')
            ->andWhere('pr.priceUpdatedAt < p.promotionEndsDate')
            ->andWhere('NOT EXISTS (SELECT n.id FROM '.ProductPriceHistory::class.' n WHERE IDENTITY(n.product) = IDENTITY(p.product) AND n.id > p.id)')
            ->setParameter('midnight', $midnight)
            ->getQuery()
            ->getResult();

        foreach ($productPriceHistories as $ph) {
            $product = $ph->getProduct();
            if (!$product) {
                continue;
            }

            $ph->setPromotionHandled(new \DateTime());
            $this->resetToRegularPrice($product, $ph->getRegularPrice());
        }

        $this->em->flush();

        // after the flush, so that the products reset above no longer have a price below the regular one
        foreach ($this->findUnlistedLidlOffers($midnight) as $product) {
            $this->resetToRegularPrice($product, $product->getRegularPrice());
        }

        $this->em->flush();

        // The rest were replaced by a newer price, or the sync stored the product after they ended
        $skipped = $this->em->createQueryBuilder()
            ->update(ProductPriceHistory::class, 'p')
            ->set('p.promotionHandled', ':handled')
            ->andWhere('p.promotionHandled IS NULL')
            ->andWhere('p.promotionEndsDate < :midnight')
            ->setParameter('handled', new \DateTime())
            ->setParameter('midnight', $midnight)
            ->getQuery()
            ->execute();
        $this->io->writeln('Ended promotions left to the sync: '.$skipped);

        return Command::SUCCESS;
    }

    /**
     * Lidl products still at an offer price, whose newest price-history row has no end date or one that has passed, and
     * which no sync has stored for LIDL_UNLISTED_DAYS.
     *
     * @return list<Product>
     */
    private function findUnlistedLidlOffers(string $midnight): array
    {
        return $this->em->getRepository(Product::class)
            ->createQueryBuilder('pr')
            ->andWhere('pr.source = :source')
            ->andWhere('pr.deletedAt IS NULL')
            ->andWhere('pr.price < pr.regularPrice')
            ->andWhere('pr.priceUpdatedAt < :unlistedSince')
            ->andWhere('NOT EXISTS (SELECT h.id FROM '.ProductPriceHistory::class.' h WHERE h.product = pr AND h.promotionEndsDate >= :midnight'
                .' AND NOT EXISTS (SELECT n.id FROM '.ProductPriceHistory::class.' n WHERE n.product = pr AND n.id > h.id))')
            ->setParameter('source', Product::SOURCE_LIDL)
            ->setParameter('unlistedSince', (new \DateTime($midnight))->modify('-'.self::LIDL_UNLISTED_DAYS.' days'))
            ->setParameter('midnight', $midnight)
            ->getQuery()
            ->getResult();
    }

    private function resetToRegularPrice(Product $product, float $regularPrice): void
    {
        $this->io->writeln('Promotion ended for product: '.$product->getTitle().' (ID: '.$product->getId().')');

        if ($product->getPrice() > 0) {
            $product->setUnitPrice($product->getUnitPrice() * $regularPrice / $product->getPrice());
        }
        $product->setPrice($regularPrice);
        $product->setDiscount(null);
        $this->productUpdater->createProductPriceHistory($product);
    }
}
