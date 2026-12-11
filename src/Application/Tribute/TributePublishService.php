<?php

declare(strict_types=1);

namespace App\Application\Tribute;

use App\Domain\Tribute\Exception\TributeException;
use App\Domain\Tribute\TributeStatus;
use App\Infrastructure\Persistence\Entity\Tribute;
use App\Infrastructure\Persistence\Entity\User;

final class TributePublishService
{
    public function __construct(
        private readonly TributeValidationService $validationService,
        private readonly TributeThemeCatalog $themeCatalog,
    ) {
    }

    public function publish(Tribute $tribute, User $user): Tribute
    {
        if ($tribute->getStatus() === TributeStatus::Published) {
            throw new TributeException('Homenagem já publicada.', 'ALREADY_PUBLISHED', 409);
        }

        if (!$tribute->isEditable()) {
            throw new TributeException('Homenagem não pode ser publicada.', 'TRIBUTE_NOT_EDITABLE', 403);
        }

        $validation = $this->validationService->validate($tribute);
        if (!$validation['valid']) {
            throw new TributeException('Homenagem incompleta para publicação.', 'VALIDATION_FAILED', 422);
        }

        $theme = $this->themeCatalog->forComposition($tribute->getCompositionJson());
        if ($theme !== null && $theme['tier'] === 'premium') {
            throw new TributeException('Tema premium exige pagamento avulso.', 'PAYMENT_REQUIRED', 402);
        }
        throw new TributeException(
            'Esta homenagem precisa de pagamento avulso antes da publicação.',
            'PAYMENT_REQUIRED',
            402,
        );
    }
}
