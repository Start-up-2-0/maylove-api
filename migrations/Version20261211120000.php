<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Snapshot publication and premium theme amounts on each order'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD theme_id VARCHAR(80) DEFAULT NULL, ADD publication_amount_cents INT DEFAULT NULL, ADD theme_amount_cents INT DEFAULT NULL');
        $this->addSql('UPDATE orders SET publication_amount_cents = amount_cents, theme_amount_cents = 0 WHERE publication_amount_cents IS NULL');
        $this->addSql("UPDATE orders o INNER JOIN tributes t ON t.id = o.tribute_id SET o.theme_id = COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.composition_json, '$.catalogThemeId')), JSON_UNQUOTE(JSON_EXTRACT(t.composition_json, '$.formValues.experience_model'))) WHERE t.composition_json IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP theme_id, DROP publication_amount_cents, DROP theme_amount_cents');
    }
}
