<?php

declare(strict_types=1);

namespace App\Application\Public;

use App\Domain\Tribute\Exception\TributeException;
use App\Infrastructure\Persistence\Entity\Tribute;
use App\Infrastructure\Persistence\Repository\TributeRepository;

final class PublicTributeQueryService
{
    public function __construct(
        private readonly TributeRepository $tributeRepository,
    ) {
    }

    public function getPublishedBySlug(string $slug): Tribute
    {
        $slug = trim($slug);
        if ($slug === '') {
            throw new TributeException('Homenagem não encontrada.', 'TRIBUTE_NOT_FOUND', 404);
        }

        $tribute = $this->tributeRepository->findPublishedBySlug($slug);
        if ($tribute === null) {
            throw new TributeException('Homenagem não encontrada.', 'TRIBUTE_NOT_FOUND', 404);
        }

        if ($tribute->isDisabled()) {
            throw new TributeException('Esta homenagem não está disponível no momento.', 'TRIBUTE_DISABLED', 404);
        }

        if ($tribute->isExpired()) {
            throw new TributeException('O prazo de acesso desta homenagem expirou.', 'TRIBUTE_EXPIRED', 410);
        }

        return $tribute;
    }

    public function assertUnlocked(Tribute $tribute, ?string $password): void
    {
        if (!$tribute->hasAccessPassword()) {
            return;
        }

        if ($password === null || trim($password) === '') {
            throw new TributeException('Esta homenagem é protegida por senha.', 'PASSWORD_REQUIRED', 403);
        }

        $hash = $tribute->getAccessPasswordHash();
        if ($hash === null || !password_verify(trim($password), $hash)) {
            throw new TributeException('Senha incorreta. Tente novamente.', 'INVALID_PASSWORD', 403);
        }
    }
}
