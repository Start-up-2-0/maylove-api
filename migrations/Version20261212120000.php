<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add a shared request gate for couple-map place search';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE couple_map_geocode_rate_limit (id TINYINT UNSIGNED NOT NULL, next_allowed_at DATETIME(6) DEFAULT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB");
        $this->addSql('INSERT INTO couple_map_geocode_rate_limit (id, next_allowed_at) VALUES (1, NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE couple_map_geocode_rate_limit');
    }
}
