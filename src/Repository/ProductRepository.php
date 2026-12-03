<?php

namespace App\Repository;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Entity\ProductSort;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\Expr\Andx;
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

        $this->applyTerms($qb, $and, $terms);

        if ($and->count() > 0) {
            $qb->andWhere($and);
        }

        return $qb->getQuery()->getResult();
    }

    private function applyTerms(QueryBuilder $qb, Andx $and, array $terms): void
    {
        foreach ($terms as $k => $term) {
            $and->add($qb->expr()->orX(
                $qb->expr()->like('p.title', ":termA$k"),
                $qb->expr()->like('p.ean', ":termB$k")
            ));
            $qb->setParameter("termA$k", "%$term%")->setParameter("termB$k", "%,$term,%");
        }
    }

    /**
     * Matches per store for the search terms, ignoring the store filter and the discount switch.
     *
     * @return array<string, array{total: int, discounted: int}> one entry per Product::SOURCES key, in that order
     */
    public function countBySource(array $terms): array
    {
        $qb = $this->createQueryBuilder('p')
            ->select('p.source AS source', 'COUNT(p.id) AS total', 'SUM(CASE WHEN p.discount > 0 THEN 1 ELSE 0 END) AS discounted')
            ->andWhere('p.deletedAt IS NULL')
            ->groupBy('p.source');

        $and = $qb->expr()->andX();
        $this->applyTerms($qb, $and, $terms);
        if ($and->count() > 0) {
            $qb->andWhere($and);
        }

        $counts = array_fill_keys(array_keys(Product::SOURCES), ['total' => 0, 'discounted' => 0]);
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if (isset($counts[$row['source']])) {
                $counts[$row['source']] = ['total' => (int) $row['total'], 'discounted' => (int) $row['discounted']];
            }
        }

        return $counts;
    }

    /**
     * @param int[] $productIds
     *
     * @return array<int, int> productId => number of ProductPriceHistory rows
     */
    public function countPriceHistories(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }

        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(h.product) AS productId', 'COUNT(h.id) AS records')
            ->from(ProductPriceHistory::class, 'h')
            ->where('h.product IN (:ids)')
            ->setParameter('ids', $productIds)
            ->groupBy('h.product')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['productId']] = (int) $row['records'];
        }

        return $counts;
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
