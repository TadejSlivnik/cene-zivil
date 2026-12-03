<?php

namespace App\Repository;

use Doctrine\ORM\EntityRepository;

class ProductRepository extends EntityRepository
{
    public function findByTerms(array $terms, bool $discountedOnly = false, array $sources = []): array
    {
        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.deletedAt IS NULL')
            ->setMaxResults(500);

        $and = $qb->expr()->andX();

        if ($discountedOnly) {
            $and->add($qb->expr()->gt('p.discount', 0));
            $and->add($qb->expr()->isNotNull('p.discount'));

            $qb->addOrderBy('p.discount', 'DESC')
                ->addOrderBy('p.regularPrice', 'DESC')
                ->addOrderBy('p.price', 'ASC')
                ->addOrderBy('p.unitPrice', 'ASC');
        } else {
            $qb->addOrderBy('p.regularPrice', 'ASC')
                ->addOrderBy('p.price', 'ASC')
                ->addOrderBy('p.unitPrice', 'ASC');
        }

        if (!empty($sources)) {
            $and->add($qb->expr()->in('p.source', ':sources'));
            $qb->setParameter('sources', $sources);
        }

        foreach ($terms as $k => $term) {
            $and->add($qb->expr()->orX(
                $qb->expr()->like('p.title', ":termA$k"),
                $qb->expr()->like('p.ean', ":termB$k")
            ));
            $qb->setParameter("termA$k", "%$term%")->setParameter("termB$k", "%,$term,%");
        }

        if ($and->count() > 0) {
            $qb->andWhere($and);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find products with their price histories in batches.
     */
    public function findProductsWithPriceHistory(array $sources, int $limit, int $page): array
    {
        $offset = ($page - 1) * $limit;

        return $this->createQueryBuilder('p')
            ->leftJoin('p.priceHistories', 'ph')
            ->addSelect('ph')
            ->where('p.ean IS NOT NULL')
            ->andWhere('p.deletedAt IS NULL')
            ->andWhere('p.source IN (:sources)')
            ->setParameter('sources', $sources)
            ->orderBy('p.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
