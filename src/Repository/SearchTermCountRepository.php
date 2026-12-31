<?php

namespace App\Repository;

use App\Entity\SearchTermCount;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<SearchTermCount>
 */
class SearchTermCountRepository extends EntityRepository
{
    /**
     * Counts each term once. The database decides which terms are equal, because the collation of the primary key
     * ignores accents: "čaj" and "caj" share one row, under the spelling stored first.
     *
     * @param array<string> $terms
     */
    public function addSearchTerms(array $terms): void
    {
        $now = new \DateTime();
        foreach ($terms as $term) {
            $this->getEntityManager()->getConnection()->executeStatement(
                'INSERT INTO search_term_count (search_term, count, created_at, updated_at) VALUES (?, 1, ?, ?)
                ON DUPLICATE KEY UPDATE count = count + 1, updated_at = VALUES(updated_at)',
                [$term, $now, $now],
                [Types::STRING, Types::DATETIME_MUTABLE, Types::DATETIME_MUTABLE],
            );
        }
    }
}
