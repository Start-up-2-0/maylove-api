<?php

declare(strict_types=1);

namespace App\Application\Billing;

use App\Domain\Billing\PaymentAttemptStatus;
use App\Domain\Billing\OrderStatus;
use App\Domain\Billing\PaymentStatus;
use App\Domain\Tribute\BillingModeUsed;
use App\Infrastructure\Payment\AbacatePayClient;
use App\Infrastructure\Persistence\Entity\Billing\Order;
use App\Infrastructure\Persistence\Entity\Billing\Payment;
use App\Infrastructure\Persistence\Entity\Billing\PaymentAttempt;
use App\Infrastructure\Persistence\Entity\Billing\PaymentUpdate;
use App\Infrastructure\Persistence\Repository\Billing\OrderRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentAttemptRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentUpdateRepository;
use Doctrine\ORM\EntityManagerInterface;

final class OrderPaymentConfirmationService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AbacatePayClient $abacatePayClient,
        private readonly OrderRepository $orderRepository,
        private readonly PaymentAttemptRepository $attemptRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly PaymentUpdateRepository $paymentUpdateRepository,
        private readonly TributePublicationService $tributePublicationService,
    ) {
    }

    /**
     * Confirma uma cobrança transparente depois que o webhook ou uma
     * sincronização pontual confirmou o estado PAID na AbacatePay.
     *
     * @param array<string, mixed> $transparent
     * @param array<string, mixed> $rawPayload
     */
    public function confirmTransparent(array $transparent, array $rawPayload = []): ?Order
    {
        if (strtoupper($this->stringValue($transparent['status'] ?? null) ?? '') !== 'PAID') {
            return null;
        }

        $providerPaymentId = $this->stringValue($transparent['id'] ?? null);
        if ($providerPaymentId === null) {
            return null;
        }

        $externalReference = $this->extractExternalReference($transparent);
        $attemptByProvider = $this->attemptRepository->findByProviderPaymentId($providerPaymentId);
        $attemptByReference = $externalReference !== null
            ? $this->attemptRepository->findByExternalReference($externalReference)
            : null;
        if ($attemptByProvider !== null && $attemptByReference !== null
            && $attemptByProvider->getId()->toRfc4122() !== $attemptByReference->getId()->toRfc4122()) {
            return null;
        }
        $attempt = $attemptByProvider ?? $attemptByReference;
        if ($attempt !== null && $attempt->getProviderPaymentId() !== null && $attempt->getProviderPaymentId() !== $providerPaymentId) return null;
        $order = $attempt?->getOrder();

        if ($order === null && $externalReference !== null) {
            $order = $this->orderRepository->findByExternalReference($this->orderReference($externalReference));
        }

        if ($order === null) {
            return null;
        }

        if ($order->getStatus() !== OrderStatus::Pending && $order->getStatus() !== OrderStatus::Paid) return null;
        if ($attempt !== null && !in_array($attempt->getStatus(), [PaymentAttemptStatus::Pending, PaymentAttemptStatus::Creating, PaymentAttemptStatus::Expired, PaymentAttemptStatus::Paid], true)) return null;
        if ($attempt !== null && $this->attemptRepository->findLatestByOrder($order)?->getId()->toRfc4122() !== $attempt->getId()->toRfc4122()) return null;
        $selectedTheme = $order->getTribute()->getCompositionJson()['catalogThemeId']
            ?? $order->getTribute()->getCompositionJson()['formValues']['experience_model'] ?? null;
        if ($selectedTheme !== $order->getThemeId()) return null;

        $verified = $this->abacatePayClient->getTransparent($providerPaymentId);
        if (strtoupper($this->stringValue($verified['status'] ?? null) ?? '') !== 'PAID') return null;
        $amountCents = $this->intValue($verified['paidAmount'] ?? null)
            ?? $this->intValue($verified['amount'] ?? null);
        if ($amountCents === null || $amountCents !== $order->getAmountCents()) {
            return null;
        }

        $orderId = $order->getId();
        $shouldPublish = false;
        $lockedOrder = $this->entityManager->wrapInTransaction(function () use (
            $orderId,
            $providerPaymentId,
            $externalReference,
            $amountCents,
            $rawPayload,
            &$shouldPublish,
        ): Order {
            $locked = $this->orderRepository->findByIdForUpdate($orderId);
            if ($locked === null) {
                throw new \RuntimeException('Pedido não encontrado durante a confirmação do pagamento.');
            }

            $lockedTheme = $locked->getTribute()->getCompositionJson()['catalogThemeId']
                ?? $locked->getTribute()->getCompositionJson()['formValues']['experience_model'] ?? null;
            if ($lockedTheme !== $locked->getThemeId() || !in_array($locked->getStatus(), [OrderStatus::Pending, OrderStatus::Paid], true)) {
                throw new \RuntimeException('O tema ou o estado do pedido mudou antes da confirmação.');
            }

            $attemptByProvider = $this->attemptRepository->findByProviderPaymentId($providerPaymentId);
            $attemptByReference = $externalReference !== null
                ? $this->attemptRepository->findByExternalReference($externalReference)
                : null;
            if ($attemptByProvider !== null && $attemptByReference !== null
                && $attemptByProvider->getId()->toRfc4122() !== $attemptByReference->getId()->toRfc4122()) {
                throw new \RuntimeException('A cobrança não pertence ao pedido informado.');
            }
            $attempt = $attemptByProvider ?? $attemptByReference;
            if ($attempt !== null && $attempt->getOrder()->getId()->toRfc4122() !== $locked->getId()->toRfc4122()) {
                throw new \RuntimeException('A cobrança não pertence ao pedido informado.');
            }
            if ($attempt !== null && $attempt->getProviderPaymentId() !== null && $attempt->getProviderPaymentId() !== $providerPaymentId) {
                throw new \RuntimeException('A cobrança não corresponde à tentativa do pedido.');
            }
            if ($attempt !== null && !in_array($attempt->getStatus(), [PaymentAttemptStatus::Pending, PaymentAttemptStatus::Creating, PaymentAttemptStatus::Expired, PaymentAttemptStatus::Paid], true)) {
                throw new \RuntimeException('A tentativa de pagamento não está mais ativa.');
            }
            if ($attempt !== null && $this->attemptRepository->findLatestByOrder($locked)?->getId()->toRfc4122() !== $attempt->getId()->toRfc4122()) {
                throw new \RuntimeException('A tentativa de pagamento não é a mais recente.');
            }

            if ($attempt === null && $locked->getProviderCheckoutId() === $providerPaymentId) {
                $attempt = new PaymentAttempt(
                    $locked,
                    $locked->getAmountCents(),
                    'legacy-'.$providerPaymentId,
                    $locked->getExternalReference().':legacy',
                );
                $attempt->assignProviderCheckout(
                    $providerPaymentId,
                    $locked->getCheckoutUrl(),
                    $locked->getPixQrCode() ?? '',
                    $locked->getPixQrCodeBase64(),
                    $locked->getPixExpiresAt(),
                );
                $this->attemptRepository->save($attempt, false);
            }

            $payment = $this->paymentRepository->findByProviderPaymentId($providerPaymentId);
            if ($payment === null) {
                $payment = new Payment(
                    $providerPaymentId,
                    PaymentStatus::Approved,
                    $amountCents,
                    $locked,
                    null,
                    $rawPayload,
                );
                $this->paymentRepository->save($payment, false);
            }

            if ($attempt !== null && $attempt->getStatus() !== PaymentAttemptStatus::Paid) {
                $attempt->markPaid();
                $this->attemptRepository->save($attempt, false);
            }

            if ($locked->getStatus()->value !== 'paid') {
                $locked->markPaid();
                $this->orderRepository->save($locked);
                $shouldPublish = true;
            } elseif (!$locked->getTribute()->getStatus()->isPublic()) {
                $shouldPublish = true;
            }

            return $locked;
        });

        if ($shouldPublish) {
            $this->tributePublicationService->publishFromPayment(
                $lockedOrder->getTribute(),
                BillingModeUsed::PerTribute,
            );
        }

        $this->entityManager->wrapInTransaction(function () use (
            $lockedOrder,
            $providerPaymentId,
            $externalReference,
        ): void {
            $attempt = $this->attemptRepository->findByProviderPaymentId($providerPaymentId)
                ?? ($externalReference !== null ? $this->attemptRepository->findByExternalReference($externalReference) : null);
            $eventId = 'payment-approved:'.$lockedOrder->getId()->toRfc4122().':'.$providerPaymentId;
            if ($this->paymentUpdateRepository->existsByEventId($eventId)) {
                return;
            }

            $update = new PaymentUpdate(
                $lockedOrder,
                $eventId,
                'payment.approved',
                'paid',
                $attempt?->getId()->toRfc4122(),
                [
                    'order_id' => $lockedOrder->getId()->toRfc4122(),
                    'attempt_id' => $attempt?->getId()->toRfc4122(),
                    'status' => 'paid',
                    'paid_at' => $lockedOrder->getPaidAt()?->format(\DateTimeInterface::ATOM),
                ],
            );
            $this->paymentUpdateRepository->save($update);
        });

        return $lockedOrder;
    }

    public function synchronize(Order $order): void
    {
        $attempt = $this->attemptRepository->findLatestByOrder($order);
        if ($attempt === null || $attempt->getStatus() === PaymentAttemptStatus::Paid) {
            return;
        }

        if ($attempt->getProviderPaymentId() === null) {
            return;
        }

        $snapshot = $this->abacatePayClient->checkTransparent($attempt->getProviderPaymentId());
        $status = strtoupper($this->stringValue($snapshot['status'] ?? null) ?? '');
        if ($status === 'PAID') {
            $this->confirmTransparent($snapshot, ['source' => 'sync', 'data' => ['transparent' => $snapshot]]);
        } elseif (in_array($status, ['EXPIRED', 'CANCELLED'], true)) {
            $this->markExpired($order, $attempt);
        }
    }

    private function markExpired(Order $order, PaymentAttempt $attempt): void
    {
        $this->entityManager->wrapInTransaction(function () use ($order, $attempt): void {
            $locked = $this->orderRepository->findByIdForUpdate($order->getId());
            if ($locked === null || $locked->getStatus()->value === 'paid') {
                return;
            }

            $latest = $this->attemptRepository->findLatestByOrder($locked);
            if ($latest === null || $latest->getId()->toRfc4122() !== $attempt->getId()->toRfc4122()) {
                return;
            }

            if ($latest->getStatus() !== PaymentAttemptStatus::Expired) {
                $latest->markExpired();
                $this->attemptRepository->save($latest, false);
            }

            $eventId = 'payment-expired:'.$locked->getId()->toRfc4122().':'.$attempt->getId()->toRfc4122();
            if (!$this->paymentUpdateRepository->existsByEventId($eventId)) {
                $this->paymentUpdateRepository->save(new PaymentUpdate(
                    $locked,
                    $eventId,
                    'payment.expired',
                    'expired',
                    $attempt->getId()->toRfc4122(),
                    [
                        'order_id' => $locked->getId()->toRfc4122(),
                        'attempt_id' => $attempt->getId()->toRfc4122(),
                        'status' => 'expired',
                    ],
                ), false);
            }
        });
    }

    private function orderReference(string $externalReference): string
    {
        if (!str_starts_with($externalReference, 'order:')) {
            return $externalReference;
        }

        $parts = explode(':', $externalReference);
        return count($parts) >= 2 ? 'order:'.$parts[1] : $externalReference;
    }

    /** @param array<string, mixed> $data */
    private function extractExternalReference(array $data): ?string
    {
        $externalId = $this->stringValue($data['externalId'] ?? null);
        if ($externalId !== null) {
            return $externalId;
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        return $this->stringValue($metadata['external_reference'] ?? null);
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function intValue(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }
}
