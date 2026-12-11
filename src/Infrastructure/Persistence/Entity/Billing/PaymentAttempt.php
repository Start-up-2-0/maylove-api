<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Entity\Billing;

use App\Domain\Billing\PaymentAttemptStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'payment_attempts')]
#[ORM\Index(name: 'idx_payment_attempts_order_status', columns: ['order_id', 'status', 'created_at'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_attempts_provider', columns: ['provider_payment_id'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_attempts_idempotency', columns: ['idempotency_key'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_attempts_external', columns: ['external_reference'])]
#[ORM\HasLifecycleCallbacks]
class PaymentAttempt
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Order $order;

    #[ORM\Column(name: 'provider_payment_id', length: 120, nullable: true)]
    private ?string $providerPaymentId = null;

    #[ORM\Column(name: 'idempotency_key', length: 120, unique: true)]
    private string $idempotencyKey;

    #[ORM\Column(name: 'external_reference', length: 160, unique: true)]
    private string $externalReference;

    #[ORM\Column(length: 30, enumType: PaymentAttemptStatus::class)]
    private PaymentAttemptStatus $status = PaymentAttemptStatus::Creating;

    #[ORM\Column(name: 'amount_cents', type: 'integer')]
    private int $amountCents;

    #[ORM\Column(name: 'checkout_url', length: 500, nullable: true)]
    private ?string $checkoutUrl = null;

    #[ORM\Column(name: 'pix_qr_code', type: Types::TEXT, nullable: true)]
    private ?string $pixQrCode = null;

    #[ORM\Column(name: 'pix_qr_code_base64', type: Types::TEXT, nullable: true)]
    private ?string $pixQrCodeBase64 = null;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(name: 'paid_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Order $order,
        int $amountCents,
        string $idempotencyKey,
        string $externalReference,
    ) {
        $this->id = Uuid::v7();
        $this->order = $order;
        $this->amountCents = $amountCents;
        $this->idempotencyKey = $idempotencyKey;
        $this->externalReference = $externalReference;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getProviderPaymentId(): ?string
    {
        return $this->providerPaymentId;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getExternalReference(): string
    {
        return $this->externalReference;
    }

    public function getStatus(): PaymentAttemptStatus
    {
        return $this->status;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function getPixQrCode(): ?string
    {
        return $this->pixQrCode;
    }

    public function getPixQrCodeBase64(): ?string
    {
        return $this->pixQrCodeBase64;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function assignProviderCheckout(
        string $providerPaymentId,
        ?string $checkoutUrl,
        string $pixQrCode,
        ?string $pixQrCodeBase64,
        ?\DateTimeImmutable $expiresAt,
    ): void {
        $this->providerPaymentId = $providerPaymentId;
        $this->checkoutUrl = $checkoutUrl;
        $this->pixQrCode = $pixQrCode;
        $this->pixQrCodeBase64 = $pixQrCodeBase64;
        $this->expiresAt = $expiresAt;
        $this->status = PaymentAttemptStatus::Pending;
        $this->touch();
    }

    public function markPaid(): void
    {
        $this->status = PaymentAttemptStatus::Paid;
        $this->paidAt = new \DateTimeImmutable();
        $this->touch();
    }

    public function markExpired(): void
    {
        if ($this->status === PaymentAttemptStatus::Paid) {
            return;
        }

        $this->status = PaymentAttemptStatus::Expired;
        $this->touch();
    }

    public function markFailed(): void
    {
        if ($this->status === PaymentAttemptStatus::Paid) {
            return;
        }

        $this->status = PaymentAttemptStatus::Failed;
        $this->touch();
    }

    public function isCreating(): bool
    {
        return $this->status === PaymentAttemptStatus::Creating;
    }

    public function isActive(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        return $this->status === PaymentAttemptStatus::Pending
            && $this->pixQrCode !== null
            && ($this->expiresAt === null || $this->expiresAt > $now);
    }

    public function isStaleCreating(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        return $this->isCreating() && $this->createdAt <= $now->modify('-2 minutes');
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
