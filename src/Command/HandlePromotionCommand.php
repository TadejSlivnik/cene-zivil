<?php

namespace App\Command;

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
 */
class HandlePromotionCommand extends AbstractCommand
{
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

            $this->io->writeln('Promotion ended for product: '.$product->getTitle().' (ID: '.$product->getId().')');

            $ph->setPromotionHandled(new \DateTime());
            if ($product->getPrice() > 0) {
                $product->setUnitPrice($product->getUnitPrice() * $ph->getRegularPrice() / $product->getPrice());
            }
            $product->setPrice($ph->getRegularPrice());
            $product->setDiscount(null);
            $this->productUpdater->createProductPriceHistory($product);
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
}
