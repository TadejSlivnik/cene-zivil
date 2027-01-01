<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Leaves updated_at and price_updated_at alone: they say when a sync last stored the product.
 */
final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Clear the discount and correct the unit price of Lidl products that are back at their regular price';
    }

    public function up(Schema $schema): void
    {
        // first, while the discount still marks the products: the reset added a history row at the regular price, so the
        // ended promotion is the newest row with a price below the regular one
        $this->addSql(<<<'SQL'
            UPDATE product p
            INNER JOIN product_price_history h ON h.id = (SELECT MAX(n.id) FROM product_price_history n WHERE n.product_id = p.id AND n.price < n.regular_price)
            SET p.unit_price = h.unit_price * h.regular_price / h.price
            WHERE p.source = 'lidl' AND p.discount > 0 AND p.price >= p.regular_price
              AND h.price > 0
              AND p.price = h.regular_price AND p.unit_price = h.unit_price
            SQL);
        $this->addSql("UPDATE product SET discount = NULL WHERE source = 'lidl' AND discount > 0 AND price >= regular_price");
    }

    public function down(Schema $schema): void
    {
        // the wrong values are not worth restoring
    }
}
