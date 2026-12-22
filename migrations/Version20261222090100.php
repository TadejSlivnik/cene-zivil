<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222090100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the image queue, which nothing reads or writes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE command_queue_image DROP FOREIGN KEY FK_94D101C54584665A');
        $this->addSql('DROP TABLE command_queue_image');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE command_queue_image (id INT AUTO_INCREMENT NOT NULL, product_id INT NOT NULL, image_url VARCHAR(255) NOT NULL, tries INT DEFAULT 0 NOT NULL, last_error LONGTEXT DEFAULT NULL, completed_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT NULL, updated_at DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_94D101C54584665A (product_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE command_queue_image ADD CONSTRAINT FK_94D101C54584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE');
    }
}
