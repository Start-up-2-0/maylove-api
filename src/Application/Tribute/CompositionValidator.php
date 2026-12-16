<?php

declare(strict_types=1);

namespace App\Application\Tribute;

use App\Domain\Tribute\Exception\TributeException;

/**
 * Valida e sanitiza o documento modular composition_json antes de persistir no MySQL.
 * Garante tipos permitidos, limites de instâncias, profundidade máxima de aninhamento (1)
 * e proteção contra HTML inseguro.
 */
final class CompositionValidator
{
    public function __construct(private readonly TributeThemeCatalog $themeCatalog) {}
    public const ALLOWED_ELEMENT_TYPES = [
        'envelope',
        'letter',
        'bouquet',
        'album',
        'gallery',
        'gift-box',
        'music',
        'messages',
        'counter',
        'timeline',
        'vow-book',
        'proposal-question',
        'final-message',
    ];

    public const CONTAINER_ELEMENT_TYPES = [
        'envelope',
        'gift-box',
    ];

    public const SINGLETON_ELEMENT_TYPES = [
        'music',
        'proposal-question',
    ];

    public const ALLOWED_THEMES = [
        'romantic-classic',
        'delicate',
        'elegant',
        'minimalist',
        'playful',
        'cinematic',
        'christmas-evergreen',
        'christmas-candlelight',
        'christmas-classic',
        'christmas-winter',
        'christmas-hearth',
    ];

    public const ALLOWED_ANIMATION_PRESETS = [
        'soft-romantic',
        'garden',
        'hearts',
        'elegance',
        'cinematic',
        'none',
    ];

    private const MAX_ELEMENTS = 40;
    private const MAX_NESTING_DEPTH = 1;
    private const ALLOWED_RICH_HTML_TAGS = '<p><br><strong><em><u><h2><h3><ul><ol><li><blockquote><span>';

    /**
     * @param array<string, mixed> $composition
     * @return array<string, mixed>
     */
    public function validateAndSanitize(array $composition): array
    {
        $schemaVersion = isset($composition['schemaVersion']) ? (int) $composition['schemaVersion'] : 1;
        if ($schemaVersion < 1 || $schemaVersion > 10) {
            throw new TributeException('Versão de schema da composição inválida.', 'INVALID_COMPOSITION', 400);
        }

        $themeId = isset($composition['themeId']) && is_string($composition['themeId'])
            ? trim($composition['themeId'])
            : 'romantic-classic';
        if (!in_array($themeId, self::ALLOWED_THEMES, true)) {
            throw new TributeException('Tema visual inválido na composição.', 'INVALID_THEME', 400);
        }

        $animationPreset = isset($composition['animationPreset']) && is_string($composition['animationPreset'])
            ? trim($composition['animationPreset'])
            : 'soft-romantic';
        if (!in_array($animationPreset, self::ALLOWED_ANIMATION_PRESETS, true)) {
            throw new TributeException('Preset de animação inválido.', 'INVALID_ANIMATION_PRESET', 400);
        }

        $elements = $composition['elements'] ?? [];
        if (!is_array($elements)) {
            throw new TributeException('Lista de elementos da composição inválida.', 'INVALID_COMPOSITION', 400);
        }

        if (count($elements) > self::MAX_ELEMENTS) {
            throw new TributeException(
                sprintf('Limite máximo de %d componentes por homenagem excedido.', self::MAX_ELEMENTS),
                'COMPOSITION_LIMIT_EXCEEDED',
                422,
            );
        }

        $singletonCounts = [];
        $sanitizedElements = [];

        foreach ($elements as $index => $element) {
            if (!is_array($element)) {
                throw new TributeException('Elemento de composição malformado.', 'INVALID_COMPOSITION', 400);
            }
            $sanitizedElements[] = $this->sanitizeElement($element, $index, 0, $singletonCounts);
        }

        $formValues = isset($composition['formValues']) && is_array($composition['formValues'])
            ? $this->sanitizeScalarMap($composition['formValues'])
            : [];

        $seasonalLimits = [
            'meias-de-natal-presente-surpresa' => [1, 4], 'globo-de-neve' => [1, 5],
            'arvore-dos-desejos' => [3, 8], 'nossa-retrospectiva' => [1, 12], 'capsula-do-tempo' => [1, 8],
        ];
        $seasonalIds = ['meias-de-natal-presente-surpresa', 'cartinha-de-natal', 'globo-de-neve', 'arvore-dos-desejos',
            'meia-noite-com-voce', 'um-brinde-a-nos', 'nossa-retrospectiva', 'capsula-do-tempo'];
        $modelId = $composition['catalogThemeId'] ?? null;
        if (in_array($modelId, $seasonalIds, true)) {
            $settings = $formValues['seasonal'] ?? null;
            if (!is_array($settings) || !isset($settings['items']) || !is_array($settings['items'])) {
                throw new TributeException('Configure os conteúdos da experiência.', 'INVALID_COMPOSITION', 422);
            }
            $items = $settings['items'];
            if (isset($seasonalLimits[$modelId])) {
                [$min, $max] = $seasonalLimits[$modelId];
                if (count($items) < $min || count($items) > $max) {
                    throw new TributeException('Quantidade de surpresas inválida.', 'INVALID_COMPOSITION', 422);
                }
            }
            $photoCount = 0;
            foreach ($sanitizedElements as $element) if (($element['type'] ?? null) === 'album') {
                $photoCount += is_array($element['content']['photos'] ?? null) ? count($element['content']['photos']) : 0;
            }
            if (in_array($modelId, ['globo-de-neve', 'nossa-retrospectiva'], true) && $photoCount === 0) {
                throw new TributeException('Inclua ao menos uma fotografia neste tema.', 'INVALID_COMPOSITION', 422);
            }
            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['title'] ?? null) || trim($item['title']) === ''
                    || !is_string($item['message'] ?? null) || trim($item['message']) === '') {
                    throw new TributeException('Preencha título e mensagem de cada surpresa.', 'INVALID_COMPOSITION', 422);
                }
                $kind = $item['kind'] ?? 'message';
                $photoIndex = $item['photoIndex'] ?? -1;
                if (!in_array($kind, ['letter', 'photo', 'message', 'album'], true) || !is_int($photoIndex)
                    || $photoIndex < -1 || $photoIndex >= max(1, $photoCount)
                    || ($kind === 'photo' && $photoIndex < 0) || ($kind === 'album' && $photoCount === 0)) {
                    throw new TributeException('A fotografia de uma surpresa é inválida.', 'INVALID_COMPOSITION', 422);
                }
            }
            if ($modelId === 'meia-noite-com-voce' && (!is_string($settings['year'] ?? null)
                || !preg_match('/^\d{4}$/', $settings['year']) || (int) $settings['year'] < 2000 || (int) $settings['year'] > 2200)) {
                throw new TributeException('Ano da virada inválido.', 'INVALID_COMPOSITION', 422);
            }
        }

        if (in_array($composition['catalogThemeId'] ?? null, ['meia-noite-com-voce', 'capsula-do-tempo'], true)) {
            $settings = $formValues['seasonal'] ?? null;
            if (!is_array($settings) || !in_array($settings['mode'] ?? null, ['immediate', 'scheduled'], true)) {
                throw new TributeException('Configuração da abertura inválida.', 'INVALID_COMPOSITION', 422);
            }
            if ($settings['mode'] === 'scheduled') {
                $zone = $settings['timeZone'] ?? null;
                $local = $settings['revealAt'] ?? null;
                if (!is_string($zone) || !in_array($zone, ['America/Sao_Paulo', 'America/Manaus', 'America/Recife', 'America/New_York', 'Europe/Lisbon', 'UTC'], true)
                    || !is_string($local) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $local)) {
                    throw new TributeException('Informe data, horário e fuso válidos para a abertura.', 'INVALID_RELEASE_DATE', 422);
                }
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, new \DateTimeZone($zone));
                if (!$date || $date->format('Y-m-d\TH:i') !== $local) {
                    throw new TributeException('Data de abertura inválida.', 'INVALID_RELEASE_DATE', 422);
                }
            }
        }

        if (isset($composition['catalogThemeId'])
            && $composition['catalogThemeId'] !== ($formValues['experience_model'] ?? null)) {
            throw new TributeException('A identidade do tema está inconsistente.', 'INVALID_THEME', 422);
        }
        $catalogTheme = $this->themeCatalog->forComposition($composition);

        $result = [
            'schemaVersion' => $schemaVersion,
            'typeSlug' => isset($composition['typeSlug']) && is_string($composition['typeSlug'])
                ? mb_substr(trim($composition['typeSlug']), 0, 64)
                : 'declaracao-amor',
            'creationMode' => isset($composition['creationMode']) && in_array($composition['creationMode'], ['template', 'guided', 'custom'], true)
                ? $composition['creationMode']
                : 'guided',
            'themeId' => $themeId,
            'animationPreset' => $animationPreset,
            'animationConfig' => $this->sanitizeAnimationConfig($composition['animationConfig'] ?? null),
            'formValues' => $formValues,
            'elements' => $sanitizedElements,
        ];

        if ($catalogTheme !== null) {
            $result['catalogThemeId'] = $catalogTheme['id'];
        }

        if (isset($composition['themeOverrides']) && is_array($composition['themeOverrides'])) {
            $result['themeOverrides'] = $this->sanitizeScalarMap($composition['themeOverrides']);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $element
     * @param array<string, int> $singletonCounts
     * @return array<string, mixed>
     */
    private function sanitizeElement(array $element, int $index, int $depth, array &$singletonCounts): array
    {
        $type = isset($element['type']) && is_string($element['type']) ? trim($element['type']) : '';
        if (!in_array($type, self::ALLOWED_ELEMENT_TYPES, true)) {
            throw new TributeException(
                sprintf('Tipo de componente desconhecido: "%s".', $type),
                'INVALID_ELEMENT_TYPE',
                400,
            );
        }

        if (in_array($type, self::SINGLETON_ELEMENT_TYPES, true)) {
            $singletonCounts[$type] = ($singletonCounts[$type] ?? 0) + 1;
            if ($singletonCounts[$type] > 1) {
                throw new TributeException(
                    sprintf('O componente "%s" só pode ser adicionado uma vez por homenagem.', $type),
                    'DUPLICATE_SINGLETON_ELEMENT',
                    422,
                );
            }
        }

        $id = isset($element['id']) && is_string($element['id']) && trim($element['id']) !== ''
            ? mb_substr(trim($element['id']), 0, 64)
            : sprintf('el-%d-%d', $depth, $index);

        $sanitized = [
            'id' => $id,
            'type' => $type,
            'version' => isset($element['version']) ? max(1, (int) $element['version']) : 1,
            'variant' => isset($element['variant']) && is_string($element['variant'])
                ? mb_substr(trim($element['variant']), 0, 48)
                : 'classic',
            'order' => isset($element['order']) ? (int) $element['order'] : $index,
            'visible' => !isset($element['visible']) || (bool) $element['visible'],
            'config' => isset($element['config']) && is_array($element['config'])
                ? $this->sanitizeRecursive($element['config'], allowRichHtml: false)
                : [],
            'content' => isset($element['content']) && is_array($element['content'])
                ? $this->sanitizeRecursive($element['content'], allowRichHtml: $type === 'letter')
                : [],
        ];

        if (isset($element['children']) && is_array($element['children']) && count($element['children']) > 0) {
            if (!in_array($type, self::CONTAINER_ELEMENT_TYPES, true)) {
                throw new TributeException(
                    sprintf('O componente "%s" não aceita elementos internos.', $type),
                    'NESTING_NOT_ALLOWED',
                    422,
                );
            }
            if ($depth >= self::MAX_NESTING_DEPTH) {
                throw new TributeException(
                    'Limite máximo de aninhamento atingido (não é permitido aninhar caixas/envelopes indefinidamente).',
                    'MAX_NESTING_EXCEEDED',
                    422,
                );
            }

            $children = [];
            foreach ($element['children'] as $childIdx => $child) {
                if (!is_array($child)) {
                    throw new TributeException('Elemento interno malformado.', 'INVALID_COMPOSITION', 400);
                }
                if (isset($child['type']) && in_array($child['type'], self::CONTAINER_ELEMENT_TYPES, true)) {
                    throw new TributeException(
                        'Não é permitido inserir um envelope ou caixa dentro de outro container.',
                        'MAX_NESTING_EXCEEDED',
                        422,
                    );
                }
                $children[] = $this->sanitizeElement($child, $childIdx, $depth + 1, $singletonCounts);
            }
            $sanitized['children'] = $children;
        }

        return $sanitized;
    }

    /**
     * @param mixed $config
     * @return array{speed: string, intensity: string}
     */
    private function sanitizeAnimationConfig(mixed $config): array
    {
        $speed = is_array($config) && isset($config['speed']) && in_array($config['speed'], ['slow', 'normal', 'fast'], true)
            ? $config['speed']
            : 'normal';

        $intensity = is_array($config) && isset($config['intensity']) && in_array($config['intensity'], ['low', 'medium', 'high'], true)
            ? $config['intensity']
            : 'medium';

        return [
            'speed' => $speed,
            'intensity' => $intensity,
        ];
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private function sanitizeScalarMap(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            if (!is_string($key) || mb_strlen($key) > 64) {
                continue;
            }
            if (is_string($value)) {
                $out[$key] = mb_substr(strip_tags($value), 0, 5000);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$key] = $value;
            } elseif (is_array($value)) {
                $out[$key] = $this->sanitizeRecursive($value, allowRichHtml: false);
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function sanitizeRecursive(array $data, bool $allowRichHtml): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                if ($allowRichHtml && $key === 'html') {
                    $clean = strip_tags($value, self::ALLOWED_RICH_HTML_TAGS);
                    $clean = (string) preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
                    $clean = (string) preg_replace('/javascript\s*:/i', '', $clean);
                    $out[$key] = mb_substr($clean, 0, 12000);
                } else {
                    $out[$key] = mb_substr(strip_tags($value), 0, 5000);
                }
            } elseif (is_array($value)) {
                $out[$key] = $this->sanitizeRecursive($value, $allowRichHtml);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
