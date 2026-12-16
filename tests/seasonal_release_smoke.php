<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use App\Application\Public\SeasonalRelease;
use App\Application\Public\PublicTributeSerializer;
use App\Application\Tribute\CompositionValidator;
use App\Application\Tribute\TributeThemeCatalog;
use App\Domain\Tribute\Exception\TributeException;
use App\Infrastructure\Persistence\Entity\Tribute;

function tributeWith(array $composition): Tribute
{
    $tribute = (new ReflectionClass(Tribute::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Tribute::class, 'compositionJson'))->setValue($tribute, $composition);
    (new ReflectionProperty(Tribute::class, 'slug'))->setValue($tribute, 'exemplo-privado');
    return $tribute;
}

function ensure(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$validator = new CompositionValidator(new TributeThemeCatalog());
$future = (new DateTimeImmutable('+2 days', new DateTimeZone('UTC')))->format('Y-m-d\TH:i');
$composition = [
    'schemaVersion' => 1, 'typeSlug' => 'datas-especiais', 'creationMode' => 'guided',
    'themeId' => 'elegant', 'animationPreset' => 'none', 'elements' => [],
    'catalogThemeId' => 'capsula-do-tempo',
    'formValues' => ['experience_model' => 'capsula-do-tempo', 'seasonal' => [
        'mode' => 'scheduled', 'revealAt' => $future, 'timeZone' => 'UTC',
        'items' => [['title' => 'Carta', 'message' => 'Texto privado']],
    ]],
];
$clean = $validator->validateAndSanitize($composition);
ensure(SeasonalRelease::lockInfo(tributeWith($clean)) !== null, 'A cápsula futura deve permanecer bloqueada.');
$serializer = (new ReflectionClass(PublicTributeSerializer::class))->newInstanceWithoutConstructor();
$lockedPayload = $serializer->serialize(tributeWith($clean));
ensure(($lockedPayload['locked'] ?? null) === true && !array_key_exists('composition_json', $lockedPayload)
    && !array_key_exists('media', $lockedPayload), 'A resposta pública bloqueada não pode conter conteúdo ou mídia.');

$past = $clean;
$past['formValues']['seasonal']['revealAt'] = '2020-01-01T00:00';
ensure(SeasonalRelease::lockInfo(tributeWith($past)) === null, 'A cápsula passada deve abrir.');

$immediate = $clean;
$immediate['formValues']['seasonal']['mode'] = 'immediate';
ensure(SeasonalRelease::lockInfo(tributeWith($immediate)) === null, 'A abertura imediata não pode ficar bloqueada.');

foreach ([['timeZone' => 'Invalid/Zone'], ['revealAt' => '2026-02-31T12:00']] as $change) {
    $invalid = $composition;
    $invalid['formValues']['seasonal'] = array_replace($invalid['formValues']['seasonal'], $change);
    try {
        $validator->validateAndSanitize($invalid);
        throw new RuntimeException('Uma configuração inválida foi aceita.');
    } catch (TributeException $expected) {
        ensure($expected->getStatusCode() === 422, 'A configuração inválida deve retornar 422.');
    }
}

echo "Liberação agendada: OK\n";
