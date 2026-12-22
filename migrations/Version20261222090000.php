<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop product.check404: nothing reads or writes it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP check404');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD check404 DATETIME DEFAULT NULL');
    }
}
