<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Entity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
#[ORM\Entity]
#[ORM\Table(name: 'couple_map_publications')]
#[ORM\Index(name: 'idx_map_publications_map_created', columns: ['couple_map_id', 'created_at'])]
#[ORM\UniqueConstraint(name: 'uniq_map_publication_provider', columns: ['provider_payment_id'])]
#[ORM\HasLifecycleCallbacks]
class CoupleMapPublication
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;
    #[ORM\ManyToOne(targetEntity: CoupleMap::class)]
    #[ORM\JoinColumn(name: 'couple_map_id', referencedColumnName: 'id', nullable: false)]
    private CoupleMap $map;
    #[ORM\Column(length: 24)]
    private string $status = 'creating';
    #[ORM\Column(name: 'version_number', type: Types::INTEGER)]
    private int $versionNumber;
    #[ORM\Column(name: 'amount_cents', type: Types::INTEGER)]
    private int $amountCents;
    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $snapshot;
    #[ORM\Column(name: 'provider_payment_id', length: 120, nullable: true)]
    private ?string $providerPaymentId = null;
    #[ORM\Column(name: 'pix_code', type: Types::TEXT, nullable: true)]
    private ?string $pixCode = null;
    #[ORM\Column(name: 'pix_base64', type: Types::TEXT, nullable: true)]
    private ?string $pixBase64 = null;
    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;
    #[ORM\Column(name: 'paid_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;
    /** @param array<string,mixed> $snapshot */
    public function __construct(CoupleMap $map, int $versionNumber, int $amountCents, array $snapshot)
    {
        $this->id=Uuid::v7(); $this->map=$map; $this->versionNumber=$versionNumber; $this->amountCents=$amountCents;
        $this->snapshot=$snapshot; $this->createdAt=new \DateTimeImmutable(); $this->updatedAt=$this->createdAt;
    }
    public function getId(): Uuid { return $this->id; }
    public function getMap(): CoupleMap { return $this->map; }
    public function getStatus(): string { return $this->status; }
    public function getVersionNumber(): int { return $this->versionNumber; }
    public function getAmountCents(): int { return $this->amountCents; }
    /** @return array<string,mixed> */
    public function getSnapshot(): array { return $this->snapshot; }
    public function getProviderPaymentId(): ?string { return $this->providerPaymentId; }
    public function getPixCode(): ?string { return $this->pixCode; }
    public function getPixBase64(): ?string { return $this->pixBase64; }
    public function getExpiresAt(): ?\DateTimeImmutable { return $this->expiresAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function attachPix(array $data): void
    {
        $this->providerPaymentId=is_string($data['id']??null)?$data['id']:null;
        $this->pixCode=is_string($data['brCode']??null)?$data['brCode']:null;
        $this->pixBase64=is_string($data['brCodeBase64']??null)?$data['brCodeBase64']:null;
        $this->expiresAt=isset($data['expiresAt'])?new \DateTimeImmutable((string)$data['expiresAt']):null;
        $this->status='pending'; $this->touch();
    }
    public function markPaid(): void { $this->status='paid'; $this->paidAt=new \DateTimeImmutable(); $this->touch(); }
    public function markExpired(): void { if($this->status!=='paid'){$this->status='expired';$this->touch();} }
    public function markFailed(): void { if($this->status!=='paid'){$this->status='failed';$this->touch();} }
    #[ORM\PreUpdate]
    public function touch(): void { $this->updatedAt=new \DateTimeImmutable(); }
}
