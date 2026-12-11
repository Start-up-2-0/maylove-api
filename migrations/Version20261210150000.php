<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Separa tentativas de PIX e cria o log persistido de atualizações em tempo real.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE payment_attempts (
                id CHAR(36) NOT NULL,
                order_id CHAR(36) NOT NULL,
                provider_payment_id VARCHAR(120) DEFAULT NULL,
                idempotency_key VARCHAR(120) NOT NULL,
                external_reference VARCHAR(160) NOT NULL,
                status VARCHAR(30) NOT NULL,
                amount_cents INT NOT NULL,
                checkout_url VARCHAR(500) DEFAULT NULL,
                pix_qr_code LONGTEXT DEFAULT NULL,
                pix_qr_code_base64 LONGTEXT DEFAULT NULL,
                expires_at DATETIME(6) DEFAULT NULL,
                paid_at DATETIME(6) DEFAULT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                UNIQUE INDEX uniq_payment_attempts_provider (provider_payment_id),
                UNIQUE INDEX uniq_payment_attempts_idempotency (idempotency_key),
                UNIQUE INDEX uniq_payment_attempts_external (external_reference),
                INDEX idx_payment_attempts_order_status (order_id, status, created_at),
                PRIMARY KEY (id),
                CONSTRAINT fk_payment_attempts_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE payment_updates (
                id INT AUTO_INCREMENT NOT NULL,
                order_id CHAR(36) NOT NULL,
                event_id VARCHAR(180) NOT NULL,
                event_type VARCHAR(50) NOT NULL,
                status VARCHAR(30) NOT NULL,
                attempt_id VARCHAR(36) DEFAULT NULL,
                payload JSON NOT NULL,
                created_at DATETIME(6) NOT NULL,
                UNIQUE INDEX uniq_payment_updates_event (event_id),
                INDEX idx_payment_updates_order_id (order_id, id),
                PRIMARY KEY (id),
                CONSTRAINT fk_payment_updates_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE payment_updates');
        $this->addSql('DROP TABLE payment_attempts');
    }
}
