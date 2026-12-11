<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Entity\Billing;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'payment_updates')]
#[ORM\Index(name: 'idx_payment_updates_order_id', columns: ['order_id', 'id'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_updates_event', columns: ['event_id'])]
class PaymentUpdate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Order $order;

    #[ORM\Column(name: 'event_id', length: 180, unique: true)]
    private string $eventId;

    #[ORM\Column(name: 'event_type', length: 50)]
    private string $eventType;

    #[ORM\Column(length: 30)]
    private string $status;

    #[ORM\Column(name: 'attempt_id', length: 36, nullable: true)]
    private ?string $attemptId;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $payload;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        Order $order,
        string $eventId,
        string $eventType,
        string $status,
        ?string $attemptId,
        array $payload,
    ) {
        $this->order = $order;
        $this->eventId = $eventId;
        $this->eventType = $eventType;
        $this->status = $status;
        $this->attemptId = $attemptId;
        $this->payload = $payload;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getEventType(): string
    {
        return $this->eventType;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getAttemptId(): ?string
    {
        return $this->attemptId;
    }

    /** @return array<string, mixed> */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
