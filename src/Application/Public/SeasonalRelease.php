<?php

declare(strict_types=1);

namespace App\Application\Public;

use App\Infrastructure\Persistence\Entity\Tribute;

final class SeasonalRelease
{
    private const SCHEDULED_MODELS = ['meia-noite-com-voce', 'capsula-do-tempo'];
    private const TIME_ZONES = ['America/Sao_Paulo', 'America/Manaus', 'America/Recife', 'America/New_York', 'Europe/Lisbon', 'UTC'];

    public static function releaseAt(Tribute $tribute): ?\DateTimeImmutable
    {
        $composition = $tribute->getCompositionJson() ?? [];
        if (!in_array($composition['catalogThemeId'] ?? null, self::SCHEDULED_MODELS, true)) return null;
        $settings = $composition['formValues']['seasonal'] ?? null;
        if (!is_array($settings) || ($settings['mode'] ?? null) !== 'scheduled') return null;
        $zone = $settings['timeZone'] ?? null;
        $local = $settings['revealAt'] ?? null;
        if (!is_string($zone) || !in_array($zone, self::TIME_ZONES, true) || !is_string($local)) return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, new \DateTimeZone($zone));
        if (!$date || $date->format('Y-m-d\TH:i') !== $local) return null;
        return $date->setTimezone(new \DateTimeZone('UTC'));
    }

    /** @return array{reveal_at: string, server_now: string}|null */
    public static function lockInfo(Tribute $tribute): ?array
    {
        $release = self::releaseAt($tribute);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($release === null || $release <= $now) return null;
        return ['reveal_at' => $release->format(\DateTimeInterface::ATOM), 'server_now' => $now->format(\DateTimeInterface::ATOM)];
    }
}
