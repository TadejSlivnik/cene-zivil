<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count the items of a sync run, so a run that fetched none deletes nothing';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sync_run ADD items INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sync_run DROP items');
    }
}
