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
     * Old prices (Product::isOld()) are left out unless $withOld. With it, "Popust ↓" lists them after the current
     * products of their tier, because an old discount does not count as one.
     *
     * @return list<Product>
     */
    public function findByTerms(array $terms, bool $discountedOnly = false, array $sources = [], ?ProductSort $sort = null, bool $withOld = false): array
    {
        $sort ??= ProductSort::defaultFor($discountedOnly);

        $qb = $this->createQueryBuilder('p')
            ->setMaxResults(self::RESULT_LIMIT);

        $this->applyFilters($qb, $discountedOnly, $sources, $withOld);
        $this->applyTerms($qb, $terms);

        if ($terms) {
            $qb->addSelect($this->matchTier($qb, $terms).' AS HIDDEN matchTier')
                ->addOrderBy('matchTier', 'ASC');
        }

        $this->applySort($qb, $sort, $withOld);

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
     * Letters the whole-word match treats as one letter, the base letter first: the accented Latin letters that the
     * utf8mb4_unicode_ci collation of the LIKE search compares equal to their base letter, and đ with d.
     */
    private const LETTER_GROUPS = [
        'aàáâãäåāăą', 'cčćçĉċ', 'dđď', 'eèéêëēėęě', 'gğ', 'iìíîïīį', 'lĺľ', 'nñńň',
        'oòóôõöōő', 'rŕř', 'sšśş', 'tťţ', 'uùúûüūůű', 'yýÿ', 'zžźż',
    ];

    /**
     * Regular expression that finds $term as a whole word, ignoring case and the accents in LETTER_GROUPS, as the
     * LIKE search does. As there, a percentage matches with and without a space before the %.
     */
    public static function wholeWordPattern(string $term): string
    {
        $letters = [];
        foreach (self::LETTER_GROUPS as $group) {
            foreach (mb_str_split($group) as $letter) {
                $letters[$letter] = '['.$group.']';
            }
        }
        $pattern = '';
        foreach (mb_str_split(mb_strtolower($term)) as $char) {
            $pattern .= $letters[$char] ?? preg_quote($char);
        }
        $pattern = preg_replace('/(?<=\d)%/', ' ?%', $pattern);

        return '(?i)(^|[^\p{L}\p{N}])'.$pattern.'($|[^\p{L}\p{N}])';
    }

    /** DQL that is 0 when every term is a whole word of the title or the whole EAN, else 1. */
    private function matchTier(QueryBuilder $qb, array $terms): string
    {
        $conditions = [];
        foreach ($terms as $k => $term) {
            $qb->setParameter("word$k", self::wholeWordPattern($term))->setParameter("eanWord$k", '%,'.self::escapeLike($term).',%');
            $conditions[] = "(REGEXP(p.title, :word$k) = 1 OR p.ean LIKE :eanWord$k)";
        }

        return 'CASE WHEN '.implode(' AND ', $conditions).' THEN 0 ELSE 1 END';
    }

    /** DQL condition for an old price, the same rule as Product::isOld(). */
    private function oldCondition(QueryBuilder $qb): string
    {
        $qb->setParameter('agingSources', Product::AGING_SOURCES)->setParameter('oldBefore', Product::oldBefore());

        return '(p.deletedAt IS NOT NULL OR (p.source IN (:agingSources) AND p.priceUpdatedAt < :oldBefore))';
    }

    private function applyFilters(QueryBuilder $qb, bool $discountedOnly, array $sources, bool $withOld): void
    {
        if (!$withOld) {
            $qb->andWhere('NOT '.$this->oldCondition($qb));
        }

        if ($discountedOnly) {
            $qb->andWhere('p.discount > 0')->andWhere('p.discount IS NOT NULL');
        }

        if (!empty($sources)) {
            $qb->andWhere('p.source IN (:sources)')->setParameter('sources', $sources);
        }
    }

    /** The term as LIKE matches it literally: %, _ and \ have a meaning there. */
    private static function escapeLike(string $term): string
    {
        return addcslashes($term, '%_\\');
    }

    /** Shops write a percentage as "100%" and as "100 %", so a term like "100%" finds both. */
    private function applyTerms(QueryBuilder $qb, array $terms): void
    {
        foreach ($terms as $k => $term) {
            $like = self::escapeLike($term);
            $match = $qb->expr()->orX(
                $qb->expr()->like('p.title', ":termA$k"),
                $qb->expr()->like('p.ean', ":termB$k")
            );
            $spaced = preg_replace('/(?<=\d)%/', ' %', $term);
            if ($spaced !== $term) {
                $match->add($qb->expr()->like('p.title', ":termC$k"));
                $qb->setParameter("termC$k", '%'.self::escapeLike($spaced).'%');
            }
            $qb->andWhere($match);
            $qb->setParameter("termA$k", "%$like%")->setParameter("termB$k", "%,$like,%");
        }
    }

    /**
     * Matches per store for the search terms, ignoring the store filter and the switches. "total" and "discounted"
     * count current prices, "old" the old ones (Product::isOld()).
     *
     * @return array<string, array{total: int, discounted: int, old: int}> one entry per Product::SOURCES key, in that order
     */
    public function countBySource(array $terms): array
    {
        $qb = $this->createQueryBuilder('p');
        $old = $this->oldCondition($qb);
        $qb->select(
            'p.source AS source',
            "SUM(CASE WHEN $old THEN 0 ELSE 1 END) AS total",
            "SUM(CASE WHEN p.discount > 0 AND NOT $old THEN 1 ELSE 0 END) AS discounted",
            "SUM(CASE WHEN $old THEN 1 ELSE 0 END) AS old"
        )->groupBy('p.source');

        $this->applyTerms($qb, $terms);

        $counts = array_fill_keys(array_keys(Product::SOURCES), ['total' => 0, 'discounted' => 0, 'old' => 0]);
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if (isset($counts[$row['source']])) {
                $counts[$row['source']] = ['total' => (int) $row['total'], 'discounted' => (int) $row['discounted'], 'old' => (int) $row['old']];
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

    private function applySort(QueryBuilder $qb, ProductSort $sort, bool $withOld): void
    {
        $discount = 'p.discount';
        if ($withOld && ProductSort::DiscountDesc === $sort) {
            $qb->addSelect('CASE WHEN '.$this->oldCondition($qb).' THEN -1 ELSE COALESCE(p.discount, 0) END AS HIDDEN currentDiscount');
            $discount = 'currentDiscount';
        }

        match ($sort) {
            ProductSort::PriceAsc => $qb->addOrderBy('p.price', 'ASC')->addOrderBy('p.unitPrice', 'ASC'),
            ProductSort::PriceDesc => $qb->addOrderBy('p.price', 'DESC')->addOrderBy('p.unitPrice', 'ASC'),
            // One list across units: €/l, €/kg and €/kos rows are ordered by their number alone.
            ProductSort::UnitAsc => $qb->addOrderBy('p.unitPrice', 'ASC')->addOrderBy('p.price', 'ASC'),
            ProductSort::UnitDesc => $qb->addOrderBy('p.unitPrice', 'DESC')->addOrderBy('p.price', 'ASC'),
            ProductSort::DiscountDesc => $qb->addOrderBy($discount, 'DESC')->addOrderBy('p.regularPrice', 'DESC')
                ->addOrderBy('p.price', 'ASC')->addOrderBy('p.unitPrice', 'ASC'),
        };

        $qb->addOrderBy('p.id', 'ASC');
    }
}
