<?php
declare(strict_types=1);

namespace App\Application\Map;

use App\Domain\Billing\Exception\BillingException;
use App\Domain\Billing\ProductBillingMode;
use App\Infrastructure\Payment\AbacatePayClient;
use App\Infrastructure\Persistence\Entity\CoupleMap;
use App\Infrastructure\Persistence\Entity\CoupleMapPublication;
use App\Infrastructure\Persistence\Entity\Billing\ProductPrice;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\Repository\Billing\ProductPriceRepository;
use App\Infrastructure\Persistence\Repository\Billing\ProductRepository;
use App\Infrastructure\Persistence\Repository\CoupleMapPublicationRepository;
use App\Infrastructure\Persistence\Repository\CoupleMapRepository;
use Doctrine\ORM\EntityManagerInterface;

final class CoupleMapCheckoutService
{
    private const CREATING_STALE_AFTER_SECONDS = 300;

    public function __construct(
        private readonly ProductRepository $products,
        private readonly ProductPriceRepository $prices,
        private readonly CoupleMapPublicationRepository $publications,
        private readonly CoupleMapRepository $maps,
        private readonly AbacatePayClient $gateway,
        private readonly CoupleMapMediaService $media,
        private readonly EntityManagerInterface $em,
    ) {}

    /** @return array<string,int|string> */
    public function quote(CoupleMap $map): array
    {
        $this->validateSnapshot($map->getDraft());
        $this->media->validateDraft($map, $map->getDraft());
        if ($map->getPublishedVersion() === $map->getDraft()) {
            throw new BillingException('Não há alterações para publicar.', 'ALREADY_PUBLISHED', 409);
        }
        $price = $this->publicationPrice();

        return [
            'publication_price_cents' => $price->getPriceCents(),
            'total_price_cents' => $price->getPriceCents(),
            'version_number' => $map->getVersionNumber() + 1,
            'publication_type' => $map->getVersionNumber() === 0 ? 'initial' : 'update',
        ];
    }

    /** @return array<string,mixed> */
    public function checkout(CoupleMap $map, User $user): array
    {
        $this->assertOwner($map, $user);
        // Resolve late Pix confirmations before deciding whether a new charge is needed.
        $this->synchronize($map, $user);
        $this->validateSnapshot($map->getDraft());
        $this->media->validateDraft($map, $map->getDraft());
        $price = $this->publicationPrice();

        /** @var array{publication:CoupleMapPublication,create_pix:bool} $state */
        $state = $this->em->wrapInTransaction(function () use ($map, $price): array {
            $lockedMap = $this->maps->findForUpdate($map->getId());
            if ($lockedMap === null) {
                throw new BillingException('Mapa não encontrado.', 'MAP_NOT_FOUND', 404);
            }

            $snapshot = $lockedMap->getDraft();
            $this->validateSnapshot($snapshot);
            if ($lockedMap->getPublishedVersion() === $snapshot) {
                throw new BillingException('Não há alterações para publicar.', 'ALREADY_PUBLISHED', 409);
            }

            $latest = $this->publications->latest($lockedMap);
            if ($latest !== null && $latest->getStatus() === 'pending') {
                $expiresAt = $latest->getExpiresAt();
                if ($expiresAt === null || $expiresAt > new \DateTimeImmutable()) {
                    return ['publication' => $latest, 'create_pix' => false];
                }
                $latest->markExpired();
                $this->publications->save($latest, false);
            }
            if ($latest !== null && $latest->getStatus() === 'creating') {
                $staleAt = new \DateTimeImmutable('-'.self::CREATING_STALE_AFTER_SECONDS.' seconds');
                if ($latest->getUpdatedAt() > $staleAt) {
                    return ['publication' => $latest, 'create_pix' => false];
                }
                $latest->markFailed();
                $this->publications->save($latest, false);
            }

            $publication = new CoupleMapPublication(
                $lockedMap,
                $lockedMap->getVersionNumber() + 1,
                $price->getPriceCents(),
                $snapshot,
            );
            $this->publications->save($publication, false);
            $this->em->flush();

            return ['publication' => $publication, 'create_pix' => true];
        });

        $publication = $state['publication'];
        if (!$state['create_pix']) {
            return $this->serialize($publication);
        }

        try {
            $pix = $this->gateway->createTransparentPix(
                $publication->getAmountCents(),
                'couple-map:'.$map->getId().':publication:'.$publication->getId(),
                'Publicação do mapa: '.(string) $publication->getSnapshot()['title'],
                ['couple_map_id' => (string) $map->getId(), 'publication_id' => (string) $publication->getId()],
            );
            $publication->attachPix($pix);
            $this->publications->save($publication);
        } catch (\Throwable $error) {
            $publication->markFailed();
            $this->publications->save($publication);
            throw $error;
        }

        return $this->serialize($publication);
    }

    /** A webhook only publishes after the provider confirms the amount and status. */
    public function confirmTransparent(array $event): bool
    {
        $id = $event['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return false;
        }
        if ($this->publications->findByProviderId($id) === null) {
            return false;
        }

        $verified = $this->gateway->getTransparent($id);
        if (strtoupper((string) ($verified['status'] ?? '')) !== 'PAID') {
            return true;
        }

        return $this->em->wrapInTransaction(function () use ($id, $verified): bool {
            $publication = $this->publications->findByProviderIdForUpdate($id);
            if ($publication === null || $publication->getStatus() === 'paid') {
                return true;
            }

            $amount = $verified['paidAmount'] ?? $verified['amount'] ?? null;
            if (!is_numeric($amount) || (int) $amount !== $publication->getAmountCents()) {
                return true;
            }

            $map = $this->maps->findForUpdate($publication->getMap()->getId());
            if ($map === null) {
                throw new BillingException('Mapa da publicação não encontrado.', 'MAP_NOT_FOUND', 404);
            }

            $publication->markPaid();
            $map->publishSnapshot($publication->getSnapshot(), $publication->getVersionNumber());
            $this->publications->save($publication, false);
            $this->maps->save($map);

            return true;
        });
    }

    /** @return array<string,mixed>|null */
    public function synchronize(CoupleMap $map, User $user): ?array
    {
        $this->assertOwner($map, $user);
        $publication = $this->publications->latest($map);
        if ($publication === null) {
            return null;
        }

        if ($publication->getStatus() === 'pending' && $publication->getProviderPaymentId()) {
            $remote = $this->gateway->checkTransparent($publication->getProviderPaymentId());
            $status = strtoupper((string) ($remote['status'] ?? ''));
            if ($status === 'PAID') {
                $this->confirmTransparent($remote);
            } elseif (in_array($status, ['EXPIRED', 'CANCELLED', 'REFUNDED'], true)
                || ($publication->getExpiresAt() !== null && $publication->getExpiresAt() <= new \DateTimeImmutable())) {
                $publication->markExpired();
                $this->publications->save($publication);
            }
        } elseif ($publication->getStatus() === 'creating') {
            $staleAt = new \DateTimeImmutable('-'.self::CREATING_STALE_AFTER_SECONDS.' seconds');
            if ($publication->getUpdatedAt() <= $staleAt) {
                $publication->markFailed();
                $this->publications->save($publication);
            }
        }

        return $this->serialize($publication);
    }

    private function assertOwner(CoupleMap $map, User $user): void
    {
        if ($map->getUser()->getId()->toRfc4122() !== $user->getId()->toRfc4122()) {
            throw new BillingException('Mapa não encontrado.', 'MAP_NOT_FOUND', 404);
        }
    }

    private function publicationPrice(): ProductPrice
    {
        $product = $this->products->findActivePremium();
        $price = $product ? $this->prices->findByProductAndMode($product, ProductBillingMode::PerTribute) : null;
        if ($price === null) {
            throw new BillingException('Preço avulso não encontrado.', 'PRODUCT_NOT_FOUND', 404);
        }
        return $price;
    }

    /** @param array<string,mixed> $snapshot */
    private function validateSnapshot(array $snapshot): void
    {
        foreach (['firstName' => 80, 'secondName' => 80, 'title' => 120] as $field => $maxLength) {
            $value = $snapshot[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $maxLength) {
                throw new BillingException('Preencha os nomes e o título do mapa.', 'MAP_INCOMPLETE', 422);
            }
        }
        if (isset($snapshot['intro']) && (!is_string($snapshot['intro']) || mb_strlen($snapshot['intro']) > 3000)) {
            throw new BillingException('A mensagem de apresentação excede o limite permitido.', 'INVALID_MAP', 422);
        }
        if (!is_array($snapshot['places'] ?? null) || count($snapshot['places']) === 0 || count($snapshot['places']) > 100) {
            throw new BillingException('Adicione ao menos um lugar.', 'MAP_INCOMPLETE', 422);
        }
        foreach ($snapshot['places'] as $place) {
            if (!is_array($place)
                || !is_string($place['id'] ?? null) || trim($place['id']) === ''
                || !is_string($place['title'] ?? null) || trim($place['title']) === '' || mb_strlen($place['title']) > 120
                || !is_string($place['location'] ?? null) || trim($place['location']) === '' || mb_strlen($place['location']) > 500
                || !is_numeric($place['lat'] ?? null) || !is_numeric($place['lon'] ?? null)
                || (float) $place['lat'] < -90 || (float) $place['lat'] > 90
                || (float) $place['lon'] < -180 || (float) $place['lon'] > 180
                || (isset($place['story']) && (!is_string($place['story']) || mb_strlen($place['story']) > 5000))) {
                throw new BillingException('Cada lembrança precisa de título e local confirmado.', 'MAP_INCOMPLETE', 422);
            }
        }
        if (!in_array($snapshot['theme'] ?? null, ['atlas', 'postcards', 'night'], true)) {
            throw new BillingException('Tema inválido.', 'INVALID_THEME', 422);
        }
        if (isset($snapshot['themeColors'])) {
            $colors = $snapshot['themeColors'];
            if (!is_array($colors) || array_diff(['bg', 'ink', 'accent'], array_keys($colors)) !== []) {
                throw new BillingException('Personalização de cores inválida.', 'INVALID_MAP', 422);
            }
            foreach (['bg', 'ink', 'accent'] as $color) {
                if (!is_string($colors[$color]) || preg_match('/^#[0-9a-fA-F]{6}$/', $colors[$color]) !== 1) {
                    throw new BillingException('Personalização de cores inválida.', 'INVALID_MAP', 422);
                }
            }
        }
    }

    /** @return array<string,mixed> */
    private function serialize(CoupleMapPublication $publication): array
    {
        return [
            'id' => (string) $publication->getId(),
            'status' => $publication->getStatus(),
            'version_number' => $publication->getVersionNumber(),
            'amount_cents' => $publication->getAmountCents(),
            'snapshot' => $publication->getSnapshot(),
            'provider_payment_id' => $publication->getProviderPaymentId(),
            'pix' => $publication->getPixCode() ? [
                'qr_code' => $publication->getPixCode(),
                'qr_code_base64' => $publication->getPixBase64(),
                'expires_at' => $publication->getExpiresAt()?->format(\DateTimeInterface::ATOM),
            ] : null,
        ];
    }
}
