<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Troca os identificadores de billing para nomes neutros e armazena o PIX transparente da AbacatePay.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_prices CHANGE mp_plan_id provider_plan_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE user_subscriptions CHANGE mp_subscription_id provider_subscription_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE user_subscriptions CHANGE mp_preference_id provider_checkout_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders CHANGE mp_preference_id provider_checkout_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE payments CHANGE mp_payment_id provider_payment_id VARCHAR(120) NOT NULL');
        $this->addSql('ALTER TABLE payments RENAME INDEX uniq_payments_mp TO uniq_payments_provider');
        $this->addSql('ALTER TABLE user_subscriptions RENAME INDEX uniq_user_subscriptions_mp TO uniq_user_subscriptions_provider');
        $this->addSql('ALTER TABLE orders ADD pix_qr_code LONGTEXT DEFAULT NULL, ADD pix_qr_code_base64 LONGTEXT DEFAULT NULL, ADD pix_expires_at DATETIME(6) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP pix_qr_code, DROP pix_qr_code_base64, DROP pix_expires_at');
        $this->addSql('ALTER TABLE user_subscriptions RENAME INDEX uniq_user_subscriptions_provider TO uniq_user_subscriptions_mp');
        $this->addSql('ALTER TABLE payments RENAME INDEX uniq_payments_provider TO uniq_payments_mp');
        $this->addSql('ALTER TABLE payments CHANGE provider_payment_id mp_payment_id VARCHAR(120) NOT NULL');
        $this->addSql('ALTER TABLE orders CHANGE provider_checkout_id mp_preference_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE user_subscriptions CHANGE provider_checkout_id mp_preference_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE user_subscriptions CHANGE provider_subscription_id mp_subscription_id VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE product_prices CHANGE provider_plan_id mp_plan_id VARCHAR(120) DEFAULT NULL');
    }
}
