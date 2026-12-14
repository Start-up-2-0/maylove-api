<?php

declare(strict_types=1);

namespace App\Application\Billing;

use App\Domain\Billing\Exception\BillingException;
use App\Domain\Billing\ProductBillingMode;
use App\Domain\Billing\SubscriptionStatus;
use App\Infrastructure\Payment\AbacatePayClient;
use App\Infrastructure\Persistence\Entity\Billing\UserSubscription;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\Repository\Billing\ProductPriceRepository;
use App\Infrastructure\Persistence\Repository\Billing\ProductRepository;
use App\Infrastructure\Persistence\Repository\Billing\UserSubscriptionRepository;

final class SubscriptionService
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ProductPriceRepository $productPriceRepository,
        private readonly UserSubscriptionRepository $subscriptionRepository,
        private readonly AbacatePayClient $abacatePayClient,
        private readonly SubscriptionCapabilityService $subscriptionCapability,
        private readonly string $frontendUrl,
        private readonly string $monthlyProductId,
        private readonly string $yearlyProductId,
        private readonly bool $billingEnabled,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getSubscription(User $user): array
    {
        $subscription = $this->subscriptionRepository->findByUser($user);

        if ($subscription === null) {
            return [
                'billing_enabled' => $this->billingEnabled,
                'has_subscription' => false,
                'status' => null,
                'billing_mode' => null,
                'current_period_end' => null,
                'cancel_at_period_end' => false,
            ];
        }

        return array_merge(
            ['billing_enabled' => $this->billingEnabled],
            $this->serialize($subscription),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function startCheckout(User $user, string $billingMode): array
    {
        $mode = ProductBillingMode::tryFrom($billingMode);
        if ($mode === null || $mode === ProductBillingMode::PerTribute) {
            throw new BillingException('Modo de assinatura inválido.', 'VALIDATION_ERROR', 400);
        }

        $product = $this->productRepository->findActivePremium();
        if ($product === null) {
            throw new BillingException('Produto não encontrado.', 'PRODUCT_NOT_FOUND', 404);
        }

        $price = $this->productPriceRepository->findByProductAndMode($product, $mode);
        if ($price === null) {
            throw new BillingException('Preço não encontrado.', 'PRODUCT_NOT_FOUND', 404);
        }

        $subscription = $this->subscriptionRepository->findByUser($user);

        if ($subscription === null) {
            $subscription = new UserSubscription($user, $product, $price);
        } else {
            if ($subscription->hasActiveBenefit()) {
                throw new BillingException('Assinatura já ativa.', 'SUBSCRIPTION_ALREADY_ACTIVE', 409);
            }

            if (
                $subscription->getStatus() === SubscriptionStatus::Pending
                && $subscription->getCheckoutUrl() !== null
                && str_starts_with($subscription->getProviderCheckoutId() ?? '', 'bill_')
            ) {
                return $this->serializeCheckout($subscription);
            }

            $subscription->prepareCheckout($product, $price);
        }

        $externalReference = 'subscription:'.(string) $subscription->getId();
        $providerProductId = $this->providerProductId($mode, $price);
        $checkout = $this->abacatePayClient->createSubscriptionCheckout(
            $providerProductId,
            $externalReference,
            rtrim($this->frontendUrl, '/').'/app/dashboard/billing?status=pending',
            rtrim($this->frontendUrl, '/').'/app/dashboard/billing?status=success',
            [
                'subscription_id' => (string) $subscription->getId(),
                'billing_mode' => $mode->value,
            ],
        );

        $subscription->setCheckoutSession(
            (string) $checkout['id'],
            (string) $checkout['url'],
        );
        $this->subscriptionRepository->save($subscription);

        return $this->serializeCheckout($subscription);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(User $user): array
    {
        $subscription = $this->subscriptionRepository->findByUser($user);
        if ($subscription === null || !$subscription->hasActiveBenefit()) {
            throw new BillingException('Nenhuma assinatura ativa para cancelar.', 'SUBSCRIPTION_NOT_FOUND', 404);
        }

        $subscription->cancel();
        $this->subscriptionRepository->save($subscription);
        $this->subscriptionCapability->invalidateCache((string) $user->getId());

        return $this->serialize($subscription);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(UserSubscription $subscription): array
    {
        return [
            'has_subscription' => $subscription->hasActiveBenefit(),
            'status' => $subscription->getStatus()->value,
            'billing_mode' => $subscription->getProductPrice()->getBillingMode()->value,
            'current_period_start' => $subscription->getCurrentPeriodStart()?->format(\DateTimeInterface::ATOM),
            'current_period_end' => $subscription->getCurrentPeriodEnd()?->format(\DateTimeInterface::ATOM),
            'cancel_at_period_end' => $subscription->isCancelAtPeriodEnd(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCheckout(UserSubscription $subscription): array
    {
        return [
            'subscription_id' => (string) $subscription->getId(),
            'status' => $subscription->getStatus()->value,
            'billing_mode' => $subscription->getProductPrice()->getBillingMode()->value,
            'price_cents' => $subscription->getProductPrice()->getPriceCents(),
            'checkout_url' => $subscription->getCheckoutUrl(),
        ];
    }

    private function providerProductId(ProductBillingMode $mode, \App\Infrastructure\Persistence\Entity\Billing\ProductPrice $price): string
    {
        $configuredId = match ($mode) {
            ProductBillingMode::SubscriptionMonthly => $this->monthlyProductId,
            ProductBillingMode::SubscriptionYearly => $this->yearlyProductId,
            default => '',
        };

        $providerProductId = $price->getProviderPlanId() ?: $configuredId;
        if ($providerProductId === '') {
            throw new BillingException(
                sprintf('Produto %s da assinatura não configurado na AbacatePay.', $mode->value),
                'PAYMENT_NOT_CONFIGURED',
                503,
            );
        }

        return $providerProductId;
    }
}
