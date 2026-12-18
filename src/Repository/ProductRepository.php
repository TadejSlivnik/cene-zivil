<?php

namespace App\Repository;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Entity\ProductSort;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

class ProductRepository extends EntityRepository
{
    public const RESULT_LIMIT = 500;

    /**
     * With search terms, products whose title has every term as a whole word come first; products in which a term
     * is only part of a longer word ("mlekom" for "mleko") follow. partialMatchIds() tells the two apart.
     *
     * @return list<Product>
     */
    public function findByTerms(array $terms, bool $discountedOnly = false, array $sources = [], ?ProductSort $sort = null): array
    {
        $sort ??= ProductSort::defaultFor($discountedOnly);

        $qb = $this->createQueryBuilder('p')
            ->setMaxResults(self::RESULT_LIMIT);

        $this->applyFilters($qb, $discountedOnly, $sources);
        $this->applyTerms($qb, $terms);

        if ($terms) {
            $qb->addSelect($this->matchTier($qb, $terms).' AS HIDDEN matchTier')
                ->addOrderBy('matchTier', 'ASC');
        }

        $this->applySort($qb, $sort, $sort->isUnitGrouped() ? $this->unitOrder($terms, $discountedOnly, $sources) : []);

        return $qb->getQuery()->getResult();
    }

    /**
     * IDs of the given products in which a search term is only part of a longer word.
     *
     * @param int[] $productIds
     *
     * @return array<int, true>
     */
    public function partialMatchIds(array $terms, array $productIds): array
    {
        if (!$terms || !$productIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->select('p.id AS id')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', $productIds);
        $qb->addSelect($this->matchTier($qb, $terms).' AS tier');

        $ids = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if (1 === (int) $row['tier']) {
                $ids[(int) $row['id']] = true;
            }
        }

        return $ids;
    }

    /**
     * Regular expression that finds $term as a whole word, ignoring case and the diacritics of č, ć, š, ž and đ,
     * as the LIKE search does.
     */
    public static function wholeWordPattern(string $term): string
    {
        $letters = [
            'c' => '[cčć]', 'č' => '[cčć]', 'ć' => '[cčć]',
            's' => '[sš]', 'š' => '[sš]',
            'z' => '[zž]', 'ž' => '[zž]',
            'd' => '[dđ]', 'đ' => '[dđ]',
        ];
        $pattern = '';
        foreach (mb_str_split(mb_strtolower($term)) as $char) {
            $pattern .= $letters[$char] ?? preg_quote($char);
        }

        return '(?i)(^|[^\p{L}\p{N}])'.$pattern.'($|[^\p{L}\p{N}])';
    }

    /** DQL that is 0 when every term is a whole word of the title or the whole EAN, else 1. */
    private function matchTier(QueryBuilder $qb, array $terms): string
    {
        $conditions = [];
        foreach ($terms as $k => $term) {
            $qb->setParameter("word$k", self::wholeWordPattern($term))->setParameter("eanWord$k", "%,$term,%");
            $conditions[] = "(REGEXP(p.title, :word$k) = 1 OR p.ean LIKE :eanWord$k)";
        }

        return 'CASE WHEN '.implode(' AND ', $conditions).' THEN 0 ELSE 1 END';
    }

    /**
     * Units in the order the unit-price sort lists them: the unit with the most whole-word matches first, so a
     * search for "jajca" starts with eggs per piece. Ties keep l, kg, kos, then the rest by name.
     *
     * @return list<string>
     */
    private function unitOrder(array $terms, bool $discountedOnly, array $sources): array
    {
        $qb = $this->createQueryBuilder('p')
            ->select('p.unit AS unit', 'COUNT(p.id) AS total')
            ->andWhere('p.unit IS NOT NULL')
            ->groupBy('p.unit');

        $this->applyFilters($qb, $discountedOnly, $sources);
        $this->applyTerms($qb, $terms);
        $qb->addSelect($terms ? 'SUM(CASE WHEN '.$this->matchTier($qb, $terms).' = 0 THEN 1 ELSE 0 END) AS whole' : 'COUNT(p.id) AS whole');

        $rank = ['l' => 0, 'kg' => 1, 'kos' => 2];
        $rows = $qb->getQuery()->getArrayResult();
        usort($rows, fn (array $a, array $b) => [(int) $b['whole'], (int) $b['total'], $rank[$a['unit']] ?? 3, $a['unit']]
            <=> [(int) $a['whole'], (int) $a['total'], $rank[$b['unit']] ?? 3, $b['unit']]);

        return array_column($rows, 'unit');
    }

    private function applyFilters(QueryBuilder $qb, bool $discountedOnly, array $sources): void
    {
        $qb->andWhere('p.deletedAt IS NULL');

        if ($discountedOnly) {
            $qb->andWhere('p.discount > 0')->andWhere('p.discount IS NOT NULL');
        }

        if (!empty($sources)) {
            $qb->andWhere('p.source IN (:sources)')->setParameter('sources', $sources);
        }
    }

    private function applyTerms(QueryBuilder $qb, array $terms): void
    {
        foreach ($terms as $k => $term) {
            $qb->andWhere($qb->expr()->orX(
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

        $this->applyTerms($qb, $terms);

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

    /**
     * @param list<string> $units unit-price sorts list the units in this order (see unitOrder())
     */
    private function applySort(QueryBuilder $qb, ProductSort $sort, array $units = []): void
    {
        if ($sort->isUnitGrouped()) {
            $cases = '';
            foreach ($units as $i => $unit) {
                $cases .= " WHEN p.unit = :unit$i THEN $i";
                $qb->setParameter("unit$i", $unit);
            }
            if ($cases) {
                $qb->addSelect('CASE'.$cases.' ELSE '.count($units).' END AS HIDDEN unitGroup')->addOrderBy('unitGroup', 'ASC');
            }
            $qb->addOrderBy('p.unit', 'ASC')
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
