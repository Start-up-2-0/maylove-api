<?php

declare(strict_types=1);

namespace App\Application\Tribute;

use App\Domain\Tribute\Exception\TributeException;
use App\Infrastructure\Persistence\Entity\Tribute;

/** Theme identity and price are server-owned. Palette overrides never change entitlement. */
final class TributeThemeCatalog
{
    private const STANDARD = [
        'declaracao-amor' => ['carta-secreta', 'nossa-historia', 'mapa-do-nosso-amor', 'jardim-do-amor', 'memorias-cinematograficas', 'caixa-de-surpresas', 'amor-minimalista', 'album-de-memorias', 'jornal-do-nosso-amor', 'nossa-playlist'],
        'buque-digital' => ['buque-de-carinho'],
        'pedido-namoro' => ['convite-a-dois'],
        'pedido-casamento' => ['o-grande-sim'],
        'aniversario-namoro' => ['tempo-juntos', 'contador-do-nosso-amor'],
        'surpresa-romantica' => ['presente-em-capitulos', 'carta-surpresa'],
        'carta' => ['carta-pessoal'],
        'aniversario-casamento' => ['bodas-a-dois'],
        'renovacao-votos' => ['promessas-renovadas'],
        'pedido-desculpas' => ['espaco-para-conversar'],
        'aniversario' => ['dia-de-festa'],
        'casamento' => ['album-dos-noivos'],
        'datas-especiais' => ['cartao-da-ocasiao', 'carta-de-natal', 'presente-de-natal', 'meias-magicas-de-natal', 'meias-de-natal-presente-surpresa', 'cartinha-de-natal', 'globo-de-neve', 'arvore-dos-desejos', 'meia-noite-com-voce', 'um-brinde-a-nos', 'nossa-retrospectiva', 'capsula-do-tempo'],
        'familia' => ['album-de-familia'],
        'amizade' => ['por-onde-andamos'],
        'conquistas' => ['chegada-ao-topo'],
    ];

    private const PREMIUM = [
        'pedido-namoro' => ['antes-da-pergunta'],
        'aniversario-namoro' => ['capitulos-de-nos'],
        'pedido-desculpas' => ['palavras-com-cuidado'],
        'aniversario' => ['festa-de-memorias'],
        'casamento' => ['promessas-em-cena'],
        'familia' => ['raizes-e-ramos'],
        'amizade' => ['mapa-da-amizade'],
    ];

    /** @return array<string, int> */
    private function configuredPrices(): array
    {
        $raw = $_SERVER['MAYLOV_THEME_PRICES'] ?? $_ENV['MAYLOV_THEME_PRICES'] ?? (getenv('MAYLOV_THEME_PRICES') ?: '{}');
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $prices = [];
        foreach ($decoded as $id => $amount) {
            if (is_string($id) && is_int($amount) && $amount > 0) {
                $prices[$id] = $amount;
            }
        }
        return $prices;
    }

    /** @return list<array{id: string, type: string, category: string, tier: string, price_cents: ?int, available: bool}> */
    public function list(): array
    {
        $prices = $this->configuredPrices();
        $result = [];
        foreach (['standard' => self::STANDARD, 'premium' => self::PREMIUM] as $tier => $types) {
            foreach ($types as $type => $ids) {
                $category = in_array($type, ['aniversario', 'casamento', 'datas-especiais'], true) ? 'datas'
                    : (in_array($type, ['familia', 'amizade', 'conquistas'], true) ? 'conexoes' : 'amor');
                foreach ($ids as $id) {
                    $price = $tier === 'premium' ? ($prices[$id] ?? null) : 0;
                    $result[] = ['id' => $id, 'type' => $type, 'category' => $category, 'tier' => $tier,
                        'price_cents' => $price, 'available' => $price !== null];
                }
            }
        }
        return $result;
    }

    /** @return array{id: string, type: string, category: string, tier: string, price_cents: ?int, available: bool}|null */
    public function find(string $id): ?array
    {
        foreach ($this->list() as $theme) {
            if ($theme['id'] === $id) return $theme;
        }
        return null;
    }

    /** @return array{id: string, type: string, category: string, tier: string, price_cents: ?int, available: bool}|null */
    public function forComposition(?array $composition): ?array
    {
        $id = $composition['catalogThemeId'] ?? $composition['formValues']['experience_model'] ?? null;
        if (!is_string($id) || $id === '') return null;
        $theme = $this->find($id);
        if ($theme === null || $theme['type'] !== ($composition['typeSlug'] ?? null)) {
            throw new TributeException('Tema incompatível com o tipo de homenagem.', 'INVALID_THEME', 422);
        }
        return $theme;
    }

    public function requireAvailable(?Tribute $tribute): int
    {
        $theme = $this->forComposition($tribute?->getCompositionJson());
        if ($theme === null || $theme['tier'] === 'standard') return 0;
        if ($theme['price_cents'] === null) {
            throw new TributeException('O valor deste tema premium ainda não foi definido.', 'PREMIUM_THEME_UNAVAILABLE', 409);
        }
        return $theme['price_cents'];
    }
}
