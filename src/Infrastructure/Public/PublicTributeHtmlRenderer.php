<?php

declare(strict_types=1);

namespace App\Infrastructure\Public;

use App\Infrastructure\Persistence\Entity\Tribute;
use App\Application\Public\SeasonalRelease;

final class PublicTributeHtmlRenderer
{
    public function render(Tribute $tribute, string $canonicalUrl, string $frontendUrl, ?string $ogImageUrl): string
    {
        $protected = $tribute->hasAccessPassword() || SeasonalRelease::lockInfo($tribute) !== null;
        $title = $this->escape($protected ? 'Uma homenagem especial' : ($tribute->getTitle() ?: $tribute->getHonoreeName() ?: 'MayLov'));
        $description = $this->escape($protected ? 'Uma homenagem protegida feita com MayLov.' : $this->buildDescription($tribute));
        $canonical = $this->escape($canonicalUrl);
        $viewUrl = rtrim($frontendUrl, '/').'/app/h/'.rawurlencode($tribute->getSlug());
        $viewHref = $this->escape($viewUrl);
        $viewScript = json_encode($viewUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $ogImage = $this->escape($protected || $ogImageUrl === null || $ogImageUrl === ''
            ? rtrim($frontendUrl, '/').'/favicon.png' : $ogImageUrl);

        return <<<HTML
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>{$title} | MayLov</title>
    <meta name="description" content="{$description}">
    <link rel="canonical" href="{$canonical}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{$title}">
    <meta property="og:description" content="{$description}">
    <meta property="og:url" content="{$canonical}">
    <meta property="og:image" content="{$ogImage}">
    <meta name="twitter:image" content="{$ogImage}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{$title}">
    <meta name="twitter:description" content="{$description}">
</head>
<body>
    <main><p>Preparando sua homenagem…</p><p><a href="{$viewHref}">Abrir homenagem</a></p></main>
    <script>window.location.replace({$viewScript});</script>
</body>
</html>
HTML;
    }

    private function buildDescription(Tribute $tribute): string
    {
        $message = trim(strip_tags((string) $tribute->getMessage()));
        if ($message === '') {
            return 'Uma homenagem especial feita com MayLov.';
        }

        if (mb_strlen($message) > 160) {
            return mb_substr($message, 0, 157).'...';
        }

        return $message;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
