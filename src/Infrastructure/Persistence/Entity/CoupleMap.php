<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Entity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
#[ORM\Entity]
#[ORM\Table(name: 'couple_maps')]
#[ORM\Index(name: 'idx_couple_maps_user_updated', columns: ['user_id', 'updated_at'])]
#[ORM\HasLifecycleCallbacks]
class CoupleMap
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
    private User $user;
    #[ORM\Column(length: 100, unique: true)]
    private string $slug;
    #[ORM\Column(length: 24)]
    private string $status = 'draft';
    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $draft = [];
    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'published_version', type: Types::JSON, nullable: true)]
    private ?array $publishedVersion = null;
    #[ORM\Column(name: 'version_number', type: Types::INTEGER, options: ['default' => 0])]
    private int $versionNumber = 0;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;
    public function __construct(User $user)
    {
        $this->id = Uuid::v7(); $this->user = $user;
        $this->slug = 'mapa-'.strtolower(substr(str_replace('-', '', $this->id->toRfc4122()), 0, 20));
        $this->createdAt = new \DateTimeImmutable(); $this->updatedAt = $this->createdAt;
        $this->draft = ['firstName'=>'','secondName'=>'','title'=>'Os lugares da nossa história','intro'=>'','theme'=>'atlas','places'=>[]];
    }
    public function getId(): Uuid { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getSlug(): string { return $this->slug; }
    public function getStatus(): string { return $this->status; }
    /** @return array<string, mixed> */
    public function getDraft(): array { return $this->draft; }
    /** @return array<string, mixed>|null */
    public function getPublishedVersion(): ?array { return $this->publishedVersion; }
    public function getVersionNumber(): int { return $this->versionNumber; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    /** @param array<string, mixed> $draft */
    public function saveDraft(array $draft): void { $this->draft=$draft; $this->status=$this->publishedVersion===null?'draft':'has_unpublished_changes'; $this->touch(); }
    /** @param array<string, mixed> $snapshot */
    public function publishSnapshot(array $snapshot, int $versionNumber): void
    {
        if ($versionNumber <= $this->versionNumber) return;
        $this->publishedVersion=$snapshot;
        $this->versionNumber=$versionNumber;
        $this->status=$this->draft===$snapshot?'published':'has_unpublished_changes';
        $this->touch();
    }
    #[ORM\PreUpdate]
    public function touch(): void { $this->updatedAt=new \DateTimeImmutable(); }
}
