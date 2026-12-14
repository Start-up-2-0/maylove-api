<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261212113000 extends AbstractMigration
{
    public function getDescription(): string { return 'Add version-specific Pix publication records for couple maps'; }
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE couple_map_publications (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', couple_map_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', status VARCHAR(24) NOT NULL, version_number INT NOT NULL, amount_cents INT NOT NULL, snapshot JSON NOT NULL, provider_payment_id VARCHAR(120) DEFAULT NULL, pix_code LONGTEXT DEFAULT NULL, pix_base64 LONGTEXT DEFAULT NULL, expires_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', paid_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX UNIQ_MAP_PUBLICATION_PROVIDER (provider_payment_id), INDEX IDX_MAP_PUBLICATION_MAP_CREATED (couple_map_id, created_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
        $this->addSql('ALTER TABLE couple_map_publications ADD CONSTRAINT FK_MAP_PUBLICATION_MAP FOREIGN KEY (couple_map_id) REFERENCES couple_maps (id)');
    }
    public function down(Schema $schema): void { $this->addSql('DROP TABLE couple_map_publications'); }
}
