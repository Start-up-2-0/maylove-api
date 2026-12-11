<?php

declare(strict_types=1);

namespace App\Application\Tribute;

use App\Application\Billing\OrderCheckoutService;
use App\Domain\Tribute\Exception\TributeException;
use App\Domain\Tribute\TributeStatus;
use App\Infrastructure\Persistence\Entity\Tribute;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\Repository\TributeRepository;

final class TributeCheckoutService
{
    public function __construct(
        private readonly TributeValidationService $validationService,
        private readonly OrderCheckoutService $orderCheckoutService,
        private readonly TributeRepository $tributeRepository,
        private readonly bool $billingEnabled,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function checkout(Tribute $tribute, User $user): array
    {
        if (!$this->billingEnabled) {
            throw new TributeException(
                'Pagamentos desativados neste ambiente.',
                'BILLING_DISABLED',
                503,
            );
        }
        if ($tribute->getStatus() === TributeStatus::Published) {
            throw new TributeException('Homenagem já publicada.', 'ALREADY_PUBLISHED', 409);
        }

        if (!$tribute->isEditable()) {
            throw new TributeException('Homenagem não pode iniciar checkout.', 'TRIBUTE_NOT_EDITABLE', 403);
        }

        $validation = $this->validationService->validate($tribute);
        if (!$validation['valid']) {
            throw new TributeException('Homenagem incompleta para checkout.', 'VALIDATION_FAILED', 422);
        }

        $this->orderCheckoutService->quote($tribute);

        $tribute->markAwaitingPayment();
        $this->tributeRepository->save($tribute);

        return $this->orderCheckoutService->checkout($tribute, $user);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCheckout(Tribute $tribute, User $user): ?array
    {
        return $this->orderCheckoutService->getCheckoutForTribute($tribute, $user);
    }

    /** @return array<string, int|string|null> */
    public function quote(Tribute $tribute): array
    {
        return $this->orderCheckoutService->quote($tribute);
    }
}
