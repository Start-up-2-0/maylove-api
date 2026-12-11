<?php

declare(strict_types=1);

namespace App\Application\Billing;

use App\Domain\Billing\OrderStatus;
use App\Domain\Billing\PaymentAttemptStatus;
use App\Domain\Tribute\TributeStatus;
use App\Domain\Tribute\Exception\TributeException;
use App\Infrastructure\Persistence\Entity\Tribute;
use App\Infrastructure\Persistence\Repository\Billing\OrderRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentAttemptRepository;
use App\Infrastructure\Persistence\Repository\TributeRepository;

final class PendingOrderInvalidationService
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly PaymentAttemptRepository $attemptRepository,
        private readonly TributeRepository $tributeRepository,
    ) {
    }

    public function invalidateIfAwaitingPayment(Tribute $tribute): void
    {
        if ($tribute->getStatus() !== TributeStatus::AwaitingPayment) {
            return;
        }

        $order = $this->orderRepository->findByTribute($tribute);
        if ($order !== null && $order->getStatus() === OrderStatus::Paid) {
            throw new TributeException('O pagamento desta homenagem já foi confirmado.', 'ORDER_ALREADY_PAID', 409);
        }
        if ($order !== null && $order->getStatus() === OrderStatus::Pending) {
            $attempt = $this->attemptRepository->findLatestByOrder($order);
            if ($attempt !== null && in_array($attempt->getStatus(), [PaymentAttemptStatus::Creating, PaymentAttemptStatus::Pending], true)) {
                throw new TributeException('Aguarde a confirmação ou expiração do Pix antes de alterar a homenagem.', 'PAYMENT_IN_PROGRESS', 409);
            }
            $order->markCancelled();
            $this->orderRepository->save($order);
        }

        $tribute->markDraft();
        $this->tributeRepository->save($tribute);
    }
}
