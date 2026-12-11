<?php

declare(strict_types=1);

namespace App\Application\Billing;

use App\Domain\Billing\PaymentStatus;
use App\Application\Map\CoupleMapCheckoutService;
use App\Domain\Billing\ProductBillingMode;
use App\Domain\Shared\UuidValue;
use App\Infrastructure\Persistence\Entity\Billing\Payment;
use App\Infrastructure\Persistence\Entity\Billing\PaymentEvent;
use App\Infrastructure\Persistence\Repository\Billing\PaymentEventRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentRepository;
use App\Infrastructure\Persistence\Repository\Billing\UserSubscriptionRepository;

final class AbacatePayWebhookProcessor
{
    public function __construct(
        private readonly PaymentEventRepository $paymentEventRepository,
        private readonly UserSubscriptionRepository $subscriptionRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly OrderPaymentConfirmationService $orderPaymentConfirmationService,
        private readonly CoupleMapCheckoutService $coupleMapCheckoutService,
        private readonly SubscriptionCapabilityService $subscriptionCapability,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function process(string $externalEventId, string $eventType, array $payload): void
    {
        if ($this->paymentEventRepository->findByExternalEventId($externalEventId) !== null) {
            return;
        }

        switch ($eventType) {
            case 'transparent.completed':
                $this->processTransparentPayment($payload);
                break;
            case 'subscription.completed':
            case 'subscription.renewed':
                $this->processSubscriptionPayment($payload);
                break;
            case 'subscription.payment_failed':
                $this->processSubscriptionFailure($payload);
                break;
            case 'subscription.cancelled':
                $this->processSubscriptionCancellation($payload);
                break;
        }

        $event = new PaymentEvent($externalEventId, $eventType, $payload);
        $event->markProcessed();
        $this->paymentEventRepository->save($event);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function processTransparentPayment(array $payload): void
    {
        $data = $this->arrayValue($payload['data'] ?? null);
        $transparent = $this->arrayValue($data['transparent'] ?? null);
        if (!$this->coupleMapCheckoutService->confirmTransparent($transparent)) {
            $this->orderPaymentConfirmationService->confirmTransparent($transparent, $payload);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function processSubscriptionPayment(array $payload): void
    {
        $data = $this->arrayValue($payload['data'] ?? null);
        $providerSubscription = $this->arrayValue($data['subscription'] ?? null);
        $checkout = $this->arrayValue($data['checkout'] ?? null);
        $paymentData = $this->arrayValue($data['payment'] ?? null);

        $providerSubscriptionId = $this->stringValue($providerSubscription['id'] ?? null);
        $externalReference = $this->extractExternalReference($checkout);
        $subscription = $providerSubscriptionId !== null
            ? $this->subscriptionRepository->findByProviderSubscriptionId($providerSubscriptionId)
            : null;

        if ($subscription === null && $externalReference !== null) {
            $subscription = $this->findSubscriptionByExternalReference($externalReference);
        }

        if ($subscription === null) {
            return;
        }

        $paymentId = $this->stringValue($paymentData['id'] ?? null);
        if ($paymentId !== null && $this->paymentRepository->findByProviderPaymentId($paymentId) !== null) {
            return;
        }

        if ($paymentId !== null) {
            $amountCents = $this->intValue($paymentData['paidAmount'] ?? null)
                ?? $this->intValue($paymentData['amount'] ?? null)
                ?? $this->intValue($providerSubscription['amount'] ?? null)
                ?? $subscription->getProductPrice()->getPriceCents();
            $payment = new Payment($paymentId, PaymentStatus::Approved, $amountCents, null, $subscription, $payload);
            $this->paymentRepository->save($payment);
        }

        $periodStart = $subscription->getCurrentPeriodEnd();
        if ($periodStart === null || $periodStart <= new \DateTimeImmutable()) {
            $periodStart = new \DateTimeImmutable();
        }
        $periodEnd = $this->nextPeriodEnd($periodStart, $subscription->getProductPrice()->getBillingMode());
        $subscription->activate($periodStart, $periodEnd, $providerSubscriptionId);
        $this->subscriptionRepository->save($subscription);
        $this->subscriptionCapability->invalidateCache((string) $subscription->getUser()->getId());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function processSubscriptionFailure(array $payload): void
    {
        $subscription = $this->findSubscriptionFromPayload($payload);
        if ($subscription === null) {
            return;
        }

        $subscription->markPastDue();
        $this->subscriptionRepository->save($subscription);
        $this->subscriptionCapability->invalidateCache((string) $subscription->getUser()->getId());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function processSubscriptionCancellation(array $payload): void
    {
        $subscription = $this->findSubscriptionFromPayload($payload);
        if ($subscription === null) {
            return;
        }

        $subscription->markCancelled();
        $this->subscriptionRepository->save($subscription);
        $this->subscriptionCapability->invalidateCache((string) $subscription->getUser()->getId());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function findSubscriptionFromPayload(array $payload): ?\App\Infrastructure\Persistence\Entity\Billing\UserSubscription
    {
        $data = $this->arrayValue($payload['data'] ?? null);
        $providerSubscription = $this->arrayValue($data['subscription'] ?? null);
        $checkout = $this->arrayValue($data['checkout'] ?? null);
        $providerId = $this->stringValue($providerSubscription['id'] ?? null);
        if ($providerId !== null) {
            $subscription = $this->subscriptionRepository->findByProviderSubscriptionId($providerId);
            if ($subscription !== null) {
                return $subscription;
            }
        }

        $externalReference = $this->extractExternalReference($checkout);

        return $externalReference !== null ? $this->findSubscriptionByExternalReference($externalReference) : null;
    }

    private function findSubscriptionByExternalReference(string $externalReference): ?\App\Infrastructure\Persistence\Entity\Billing\UserSubscription
    {
        if (!str_starts_with($externalReference, 'subscription:')) {
            return null;
        }

        $subscriptionId = substr($externalReference, strlen('subscription:'));
        if (!UuidValue::isValid($subscriptionId)) {
            return null;
        }

        return $this->subscriptionRepository->find(UuidValue::fromString($subscriptionId));
    }

    private function nextPeriodEnd(\DateTimeImmutable $periodStart, ProductBillingMode $mode): \DateTimeImmutable
    {
        return match ($mode) {
            ProductBillingMode::SubscriptionMonthly => $periodStart->modify('+1 month'),
            ProductBillingMode::SubscriptionYearly => $periodStart->modify('+1 year'),
            default => $periodStart->modify('+1 month'),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function extractExternalReference(array $data): ?string
    {
        $externalId = $this->stringValue($data['externalId'] ?? null);
        if ($externalId !== null) {
            return $externalId;
        }

        $metadata = $this->arrayValue($data['metadata'] ?? null);
        $metadataReference = $this->stringValue($metadata['external_reference'] ?? null);
        if ($metadataReference !== null) {
            return $metadataReference;
        }

        $subscriptionId = $this->stringValue($metadata['subscription_id'] ?? null);
        if ($subscriptionId !== null) {
            return str_starts_with($subscriptionId, 'subscription:')
                ? $subscriptionId
                : 'subscription:'.$subscriptionId;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayValue(mixed $value): array
    {
        return is_array($value) ? $value : [];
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
