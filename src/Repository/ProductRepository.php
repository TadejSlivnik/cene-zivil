<?php

namespace App\Repository;

use App\Entity\ProductSort;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

class ProductRepository extends EntityRepository
{
    public const RESULT_LIMIT = 500;

    public function findByTerms(array $terms, bool $discountedOnly = false, array $sources = [], ?ProductSort $sort = null): array
    {
        $sort ??= ProductSort::defaultFor($discountedOnly);

        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.deletedAt IS NULL')
            ->setMaxResults(self::RESULT_LIMIT);

        $and = $qb->expr()->andX();

        if ($discountedOnly) {
            $and->add($qb->expr()->gt('p.discount', 0));
            $and->add($qb->expr()->isNotNull('p.discount'));
        }

        $this->applySort($qb, $sort);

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

    private function applySort(QueryBuilder $qb, ProductSort $sort): void
    {
        if ($sort->isUnitGrouped()) {
            $qb->addSelect("CASE WHEN p.unit = 'l' THEN 0 WHEN p.unit = 'kg' THEN 1 WHEN p.unit = 'kos' THEN 2 ELSE 3 END AS HIDDEN unitGroup")
                ->addOrderBy('unitGroup', 'ASC')
                ->addOrderBy('p.unit', 'ASC')
                ->addOrderBy('p.unitPrice', ProductSort::UnitAsc === $sort ? 'ASC' : 'DESC')
                ->addOrderBy('p.price', 'ASC');
        } else {
            match ($sort) {
                ProductSort::PriceAsc => $qb->addOrderBy('p.price', 'ASC')->addOrderBy('p.unitPrice', 'ASC'),
                ProductSort::PriceDesc => $qb->addOrderBy('p.price', 'DESC')->addOrderBy('p.unitPrice', 'ASC'),
                default => $qb->addOrderBy('p.discount', 'DESC')->addOrderBy('p.regularPrice', 'DESC')
                    ->addOrderBy('p.price', 'ASC')->addOrderBy('p.unitPrice', 'ASC'),
            };
        }

        $qb->addOrderBy('p.id', 'ASC');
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
