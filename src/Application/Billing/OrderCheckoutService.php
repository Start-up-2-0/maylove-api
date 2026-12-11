<?php

declare(strict_types=1);

namespace App\Application\Billing;

use App\Domain\Billing\Exception\BillingException;
use App\Application\Tribute\TributeThemeCatalog;
use App\Domain\Billing\OrderStatus;
use App\Domain\Billing\PaymentAttemptStatus;
use App\Domain\Billing\ProductBillingMode;
use App\Domain\Shared\UuidValue;
use App\Infrastructure\Payment\AbacatePayClient;
use App\Infrastructure\Persistence\Entity\Billing\Order;
use App\Infrastructure\Persistence\Entity\Billing\PaymentAttempt;
use App\Infrastructure\Persistence\Entity\Billing\PaymentUpdate;
use App\Infrastructure\Persistence\Entity\Tribute;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\Repository\Billing\OrderRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentAttemptRepository;
use App\Infrastructure\Persistence\Repository\Billing\PaymentUpdateRepository;
use App\Infrastructure\Persistence\Repository\Billing\ProductPriceRepository;
use App\Infrastructure\Persistence\Repository\Billing\ProductRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class OrderCheckoutService
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ProductPriceRepository $productPriceRepository,
        private readonly OrderRepository $orderRepository,
        private readonly PaymentAttemptRepository $attemptRepository,
        private readonly PaymentUpdateRepository $paymentUpdateRepository,
        private readonly AbacatePayClient $abacatePayClient,
        private readonly OrderPaymentConfirmationService $paymentConfirmationService,
        private readonly EntityManagerInterface $entityManager,
        private readonly TributeThemeCatalog $themeCatalog,
    ) {
    }

    /** @return array{publication_price_cents: int, theme_price_cents: int, total_price_cents: int, theme_id: ?string} */
    public function quote(Tribute $tribute): array
    {
        $product = $this->productRepository->findActivePremium();
        $price = $product ? $this->productPriceRepository->findByProductAndMode($product, ProductBillingMode::PerTribute) : null;
        if ($price === null) throw new BillingException('Preço avulso não encontrado.', 'PRODUCT_NOT_FOUND', 404);
        $theme = $this->themeCatalog->forComposition($tribute->getCompositionJson());
        $themeAmount = $this->themeCatalog->requireAvailable($tribute);
        return ['publication_price_cents' => $price->getPriceCents(), 'theme_price_cents' => $themeAmount,
            'total_price_cents' => $price->getPriceCents() + $themeAmount, 'theme_id' => $theme['id'] ?? null];
    }

    /**
     * Cria ou recupera uma única tentativa válida para o pedido.
     * A linha do pedido é bloqueada antes de decidir se uma nova tentativa é necessária.
     *
     * @return array<string, mixed>
     */
    public function checkout(Tribute $tribute, User $user): array
    {
        $product = $this->productRepository->findActivePremium();
        if ($product === null) {
            throw new BillingException('Produto não encontrado.', 'PRODUCT_NOT_FOUND', 404);
        }

        $price = $this->productPriceRepository->findByProductAndMode($product, ProductBillingMode::PerTribute);
        if ($price === null) {
            throw new BillingException('Preço avulso não encontrado.', 'PRODUCT_NOT_FOUND', 404);
        }

        $theme = $this->themeCatalog->forComposition($tribute->getCompositionJson());
        $themeAmount = $this->themeCatalog->requireAvailable($tribute);
        $publicationAmount = $price->getPriceCents();
        $totalAmount = $publicationAmount + $themeAmount;

        $existingOrder = $this->orderRepository->findByTribute($tribute);
        if ($existingOrder !== null && $existingOrder->getStatus() === OrderStatus::Pending) {
            $this->paymentConfirmationService->synchronize($existingOrder);
        }

        /** @var array{attempt: PaymentAttempt, should_create: bool} $claim */
        $claim = $this->entityManager->wrapInTransaction(function () use ($tribute, $user, $price, $theme, $themeAmount, $publicationAmount, $totalAmount): array {
            $lockedTribute = $this->entityManager->find(
                Tribute::class,
                $tribute->getId(),
                LockMode::PESSIMISTIC_WRITE,
            ) ?? $tribute;
            $order = $this->orderRepository->findByTributeForUpdate($lockedTribute);

            if ($order !== null && $order->getStatus() === OrderStatus::Paid) {
                throw new BillingException('Homenagem já paga.', 'ORDER_ALREADY_PAID', 409);
            }

            if ($order === null) {
                $order = new Order(
                    $user,
                    $lockedTribute,
                    $price,
                    $totalAmount,
                    '',
                    $theme['id'] ?? null,
                    $publicationAmount,
                    $themeAmount,
                );
                $this->orderRepository->save($order, false);
            } elseif ($order->getAmountCents() !== $totalAmount || $order->getThemeId() !== ($theme['id'] ?? null) || $order->getStatus() !== OrderStatus::Pending) {
                $previous = $this->attemptRepository->findLatestByOrder($order);
                if ($previous !== null && in_array($previous->getStatus(), [PaymentAttemptStatus::Pending, PaymentAttemptStatus::Creating], true)) {
                    $previous->markExpired();
                    $this->attemptRepository->save($previous, false);
                }
                $order->resetPricing($publicationAmount, $themeAmount, $theme['id'] ?? null);
                $this->orderRepository->save($order, false);
            }

            $activeAttempt = $this->attemptRepository->findActiveByOrder($order);
            if ($activeAttempt !== null) {
                return ['attempt' => $activeAttempt, 'should_create' => false];
            }

            $latestAttempt = $this->attemptRepository->findLatestByOrder($order);
            if ($latestAttempt !== null && $latestAttempt->isCreating() && !$latestAttempt->isStaleCreating()) {
                return ['attempt' => $latestAttempt, 'should_create' => false];
            }

            if ($latestAttempt !== null && $latestAttempt->getStatus() === PaymentAttemptStatus::Pending) {
                $latestAttempt->markExpired();
                $this->attemptRepository->save($latestAttempt, false);
                $this->recordUpdate($order, $latestAttempt, 'payment.expired', 'expired', [
                    'status' => 'expired',
                    'order_id' => $order->getId()->toRfc4122(),
                    'attempt_id' => $latestAttempt->getId()->toRfc4122(),
                ], false);
            }

            if ($latestAttempt !== null && $latestAttempt->isStaleCreating()) {
                $latestAttempt->markFailed();
                $this->attemptRepository->save($latestAttempt, false);
            }

            if ($latestAttempt === null && $order->hasActivePixCheckout() && $order->getProviderCheckoutId() !== null) {
                $legacy = new PaymentAttempt(
                    $order,
                    $order->getAmountCents(),
                    'legacy-'.$order->getProviderCheckoutId(),
                    $order->getExternalReference().':legacy',
                );
                $legacy->assignProviderCheckout(
                    $order->getProviderCheckoutId(),
                    $order->getCheckoutUrl(),
                    $order->getPixQrCode() ?? '',
                    $order->getPixQrCodeBase64(),
                    $order->getPixExpiresAt(),
                );
                $this->attemptRepository->save($legacy, false);

                return ['attempt' => $legacy, 'should_create' => false];
            }

            $attemptKey = Uuid::v7()->toRfc4122();
            $attempt = new PaymentAttempt(
                $order,
                $order->getAmountCents(),
                'pix:'.$order->getId()->toRfc4122().':'.$attemptKey,
                'order:'.$order->getId()->toRfc4122().':attempt:'.$attemptKey,
            );
            $this->attemptRepository->save($attempt, false);
            $this->recordUpdate($order, $attempt, 'payment.creating', 'creating', [
                'status' => 'creating',
                'order_id' => $order->getId()->toRfc4122(),
                'attempt_id' => $attempt->getId()->toRfc4122(),
            ], false);

            return ['attempt' => $attempt, 'should_create' => true];
        });

        $attempt = $claim['attempt'];
        if (!$claim['should_create']) {
            return $this->serializeCheckout($attempt->getOrder(), $attempt);
        }

        try {
            $title = $tribute->getTitle() ?: 'Homenagem MayLov';
            $pix = $this->abacatePayClient->createTransparentPix(
                $attempt->getAmountCents(),
                $attempt->getExternalReference(),
                $title,
                [
                    'order_id' => $attempt->getOrder()->getId()->toRfc4122(),
                    'attempt_id' => $attempt->getId()->toRfc4122(),
                    'tribute_id' => $tribute->getId()->toRfc4122(),
                ],
            );
        } catch (\Throwable $exception) {
            $this->markAttemptFailed($attempt);
            throw $exception;
        }

        $this->attachProviderCheckout($attempt, $pix);

        $freshAttempt = $this->attemptRepository->find($attempt->getId()) ?? $attempt;
        return $this->serializeCheckout($freshAttempt->getOrder(), $freshAttempt);
    }

    /**
     * Retorna o checkout existente sem criar uma cobrança. Usado na recarga da página.
     *
     * @return array<string, mixed>|null
     */
    public function getCheckoutForTribute(Tribute $tribute, User $user): ?array
    {
        $order = $this->orderRepository->findByTribute($tribute);
        if ($order === null || $order->getUser()->getId()->toRfc4122() !== $user->getId()->toRfc4122()) {
            return null;
        }

        $attempt = $this->attemptRepository->findLatestByOrder($order);

        return $this->serializeCheckout($order, $attempt);
    }

    /**
     * Sincronização pontual após a carga inicial ou perda de conexão do SSE.
     *
     * @return array<string, mixed>
     */
    public function synchronizeOwnedPayment(string $orderId, User $user): array
    {
        if (!UuidValue::isValid($orderId)) {
            throw new BillingException('Pedido não encontrado.', 'ORDER_NOT_FOUND', 404);
        }

        $order = $this->orderRepository->findOwnedById(UuidValue::fromString($orderId), $user->getId());
        if ($order === null) {
            throw new BillingException('Pedido não encontrado.', 'ORDER_NOT_FOUND', 404);
        }

        $this->paymentConfirmationService->synchronize($order);
        $freshOrder = $this->orderRepository->findOwnedById(UuidValue::fromString($orderId), $user->getId()) ?? $order;
        $attempt = $this->attemptRepository->findLatestByOrder($freshOrder);

        return $this->serializeCheckout($freshOrder, $attempt);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOwnedOrder(string $orderId, User $user): array
    {
        $order = $this->getOwnedOrderEntity($orderId, $user);

        $attempt = $this->attemptRepository->findLatestByOrder($order);

        return $this->serializeCheckout($order, $attempt);
    }

    public function getOwnedOrderEntity(string $orderId, User $user): Order
    {
        if (!UuidValue::isValid($orderId)) {
            throw new BillingException('Pedido não encontrado.', 'ORDER_NOT_FOUND', 404);
        }

        $order = $this->orderRepository->findOwnedById(
            UuidValue::fromString($orderId),
            $user->getId(),
        );
        if ($order === null) {
            throw new BillingException('Pedido não encontrado.', 'ORDER_NOT_FOUND', 404);
        }

        return $order;
    }

    /** @param array<string, mixed> $pix */
    private function attachProviderCheckout(PaymentAttempt $attempt, array $pix): void
    {
        $providerId = is_string($pix['id'] ?? null) ? (string) $pix['id'] : null;
        $brCode = is_string($pix['brCode'] ?? null) ? (string) $pix['brCode'] : null;
        if ($providerId === null || $brCode === null) {
            $this->markAttemptFailed($attempt);
            throw new BillingException('A AbacatePay não retornou os dados do PIX.', 'PAYMENT_GATEWAY_ERROR', 502);
        }

        $this->entityManager->wrapInTransaction(function () use ($attempt, $pix, $providerId, $brCode): void {
            $lockedOrder = $this->orderRepository->findByIdForUpdate($attempt->getOrder()->getId());
            $lockedAttempt = $this->attemptRepository->find($attempt->getId());
            if ($lockedOrder === null || $lockedAttempt === null || $lockedOrder->getStatus() === OrderStatus::Paid) {
                return;
            }

            if (!$lockedAttempt->isCreating()) {
                return;
            }

            $expiresAt = $this->parseDate($pix['expiresAt'] ?? null);
            $lockedAttempt->assignProviderCheckout(
                $providerId,
                is_string($pix['url'] ?? null) ? (string) $pix['url'] : null,
                $brCode,
                is_string($pix['brCodeBase64'] ?? null) ? (string) $pix['brCodeBase64'] : null,
                $expiresAt,
            );
            $this->attemptRepository->save($lockedAttempt, false);
            $lockedOrder->setPixCheckoutSession(
                $providerId,
                is_string($pix['url'] ?? null) ? (string) $pix['url'] : null,
                $brCode,
                is_string($pix['brCodeBase64'] ?? null) ? (string) $pix['brCodeBase64'] : null,
                $expiresAt,
            );
            $this->orderRepository->save($lockedOrder, false);
            $this->recordUpdate($lockedOrder, $lockedAttempt, 'payment.pending', 'pending', [
                'status' => 'pending',
                'order_id' => $lockedOrder->getId()->toRfc4122(),
                'attempt_id' => $lockedAttempt->getId()->toRfc4122(),
                'expires_at' => $expiresAt?->format(\DateTimeInterface::ATOM),
                'pix' => [
                    'qr_code' => $brCode,
                    'qr_code_base64' => is_string($pix['brCodeBase64'] ?? null) ? $pix['brCodeBase64'] : null,
                    'expires_at' => $expiresAt?->format(\DateTimeInterface::ATOM),
                ],
            ], false);
            $this->entityManager->flush();
        });
    }

    private function markAttemptFailed(PaymentAttempt $attempt): void
    {
        try {
            $this->entityManager->wrapInTransaction(function () use ($attempt): void {
                $current = $this->attemptRepository->find($attempt->getId());
                if ($current === null || !$current->isCreating()) {
                    return;
                }

                $current->markFailed();
                $this->attemptRepository->save($current, false);
                $this->recordUpdate($current->getOrder(), $current, 'payment.failed', 'failed', [
                    'status' => 'failed',
                    'order_id' => $current->getOrder()->getId()->toRfc4122(),
                    'attempt_id' => $current->getId()->toRfc4122(),
                ], false);
                $this->entityManager->flush();
            });
        } catch (\Throwable) {
            // A falha de comunicação com o gateway não deve mascarar o erro original.
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function recordUpdate(
        Order $order,
        PaymentAttempt $attempt,
        string $eventType,
        string $status,
        array $payload,
        bool $flush,
    ): void {
        $eventId = $eventType.':'.$order->getId()->toRfc4122().':'.$attempt->getId()->toRfc4122();
        if ($this->paymentUpdateRepository->existsByEventId($eventId)) {
            return;
        }

        $this->paymentUpdateRepository->save(new PaymentUpdate(
            $order,
            $eventId,
            $eventType,
            $status,
            $attempt->getId()->toRfc4122(),
            $payload,
        ), $flush);
    }

    /** @return array<string, mixed> */
    private function serializeCheckout(Order $order, ?PaymentAttempt $attempt): array
    {
        $status = $attempt?->getStatus()->value
            ?? ($order->getStatus() === OrderStatus::Paid ? 'paid' : 'pending');

        return [
            'order_id' => $order->getId()->toRfc4122(),
            'tribute_id' => $order->getTribute()->getId()->toRfc4122(),
            'status' => $status,
            'order_status' => $order->getStatus()->value,
            'price_cents' => $order->getAmountCents(),
            'publication_price_cents' => $order->getPublicationAmountCents(),
            'theme_price_cents' => $order->getThemeAmountCents(),
            'theme_id' => $order->getThemeId(),
            'checkout_url' => $attempt?->getCheckoutUrl() ?? $order->getCheckoutUrl(),
            'payment_method' => 'pix',
            'attempt_id' => $attempt?->getId()->toRfc4122(),
            'attempt_created_at' => $attempt?->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'pix' => $this->serializePix($attempt, $order),
            'paid_at' => $order->getPaidAt()?->format(\DateTimeInterface::ATOM),
            'server_time' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, string|null>|null */
    private function serializePix(?PaymentAttempt $attempt, Order $order): ?array
    {
        $qrCode = $attempt?->getPixQrCode() ?? $order->getPixQrCode();
        if ($qrCode === null || $qrCode === '') {
            return null;
        }

        $expiresAt = $attempt?->getExpiresAt() ?? $order->getPixExpiresAt();

        return [
            'qr_code' => $qrCode,
            'qr_code_base64' => $attempt?->getPixQrCodeBase64() ?? $order->getPixQrCodeBase64(),
            'expires_at' => $expiresAt?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
