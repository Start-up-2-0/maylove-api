<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204133500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adiciona composição modular versionada, controles de privacidade/validade em tributes e novos tipos de Amor e Relacionamentos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE tributes
                ADD composition_version SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER content_json,
                ADD composition_json JSON DEFAULT NULL AFTER composition_version,
                ADD access_password_hash VARCHAR(255) DEFAULT NULL AFTER billing_mode_used,
                ADD expires_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)' AFTER access_password_hash,
                ADD is_disabled TINYINT(1) NOT NULL DEFAULT 0 AFTER expires_at
        SQL);

        $newTypes = [
            [
                '11111111-1111-1111-1111-111111111107',
                'aniversario-namoro',
                'Aniversário de namoro',
                '💞',
                '{"primary":"#E11D7A","secondary":"#FCE7F3","background":"#FFF8FB"}',
                '{"title_suggestion":"Mais um ano ao seu lado","subtitle_suggestion":"Celebrando nossa história de amor"}',
                7,
            ],
            [
                '11111111-1111-1111-1111-111111111108',
                'aniversario-casamento',
                'Aniversário de casamento',
                '🥂',
                '{"primary":"#BE185D","secondary":"#FBF1DC","background":"#FFFDF9"}',
                '{"title_suggestion":"Feliz aniversário de casamento","subtitle_suggestion":"Celebrando nossa união e nossas bodas"}',
                8,
            ],
            [
                '11111111-1111-1111-1111-111111111109',
                'surpresa-romantica',
                'Surpresa romântica',
                '🎁',
                '{"primary":"#E11D7A","secondary":"#FDE68A","background":"#FFF8FB"}',
                '{"title_suggestion":"Preparei uma surpresa para você","subtitle_suggestion":"Abra cada etapa no seu tempo"}',
                9,
            ],
            [
                '11111111-1111-1111-1111-111111111110',
                'renovacao-votos',
                'Renovação de votos',
                '✨',
                '{"primary":"#9F1239","secondary":"#FBF1DC","background":"#FFFBF7"}',
                '{"title_suggestion":"Eu escolheria você de novo","subtitle_suggestion":"Reafirmando nossos votos e promessas"}',
                10,
            ],
        ];

        foreach ($newTypes as [$id, $slug, $name, $icon, $palette, $texts, $sort]) {
            $this->addSql(
                'INSERT IGNORE INTO tribute_types (id, slug, name, icon, default_palette, default_texts, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)',
                [$id, $slug, $name, $icon, $palette, $texts, $sort],
            );

            $this->addSql(
                'INSERT IGNORE INTO template_tribute_types (id, template_id, tribute_type_id) SELECT UUID(), id, ? FROM templates WHERE is_active = 1',
                [$id],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "DELETE FROM tribute_types WHERE id IN ('11111111-1111-1111-1111-111111111107','11111111-1111-1111-1111-111111111108','11111111-1111-1111-1111-111111111109','11111111-1111-1111-1111-111111111110')",
        );

        $this->addSql(<<<'SQL'
            ALTER TABLE tributes
                DROP is_disabled,
                DROP expires_at,
                DROP access_password_hash,
                DROP composition_json,
                DROP composition_version
        SQL);
    }
}
