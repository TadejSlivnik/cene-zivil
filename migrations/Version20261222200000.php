<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the errors of a sync run\'s skipped batches';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sync_run ADD skipped_errors LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sync_run DROP skipped_errors');
    }
}
