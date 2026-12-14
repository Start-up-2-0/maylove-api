<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261212100000 extends AbstractMigration
{
    public function getDescription(): string { return 'Create persisted couple map drafts and publication snapshots'; }
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE couple_maps (id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', user_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)', slug VARCHAR(100) NOT NULL, status VARCHAR(24) NOT NULL, draft JSON NOT NULL, published_version JSON DEFAULT NULL, version_number INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX UNIQ_COUPLE_MAPS_SLUG (slug), INDEX IDX_COUPLE_MAPS_USER_UPDATED (user_id, updated_at), INDEX IDX_COUPLE_MAPS_USER (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
        $this->addSql('ALTER TABLE couple_maps ADD CONSTRAINT FK_COUPLE_MAPS_USER FOREIGN KEY (user_id) REFERENCES users (id)');
    }
    public function down(Schema $schema): void { $this->addSql('DROP TABLE couple_maps'); }
}
