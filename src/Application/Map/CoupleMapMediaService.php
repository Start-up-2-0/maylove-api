<?php
declare(strict_types=1);

namespace App\Application\Map;

use App\Application\Tribute\MediaPresignRateLimitService;
use App\Domain\Billing\Exception\BillingException;
use App\Infrastructure\Persistence\Entity\CoupleMap;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Storage\StorageApiClient;

final class CoupleMapMediaService
{
    private const MAX_PHOTO_BYTES = 15 * 1024 * 1024;
    private const MAX_PHOTOS_PER_MAP = 40;
    private const PUBLIC_URL_TTL = 86400;
    private const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly StorageApiClient $storage,
        private readonly MediaPresignRateLimitService $rateLimit,
    ) {}

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function presign(CoupleMap $map, User $user, array $payload): array
    {
        $mapId = (string) $map->getId();
        if (!$this->rateLimit->canPresign($mapId)) {
            throw new BillingException('Limite de uploads atingido. Tente novamente em breve.', 'RATE_LIMIT', 429);
        }

        $filename = basename(str_replace('\\', '/', (string) ($payload['filename'] ?? '')));
        $mimeType = strtolower(trim((string) ($payload['mime_type'] ?? '')));
        $sizeBytes = (int) ($payload['size_bytes'] ?? 0);
        if ($filename === '' || str_contains($filename, '..') || !in_array($mimeType, self::PHOTO_MIMES, true)
            || $sizeBytes <= 0 || $sizeBytes > self::MAX_PHOTO_BYTES) {
            throw new BillingException('Use uma foto JPG, PNG ou WebP de até 15 MB.', 'INVALID_MEDIA', 422);
        }

        if (count($this->references($map->getDraft())) >= self::MAX_PHOTOS_PER_MAP) {
            throw new BillingException('Este mapa já atingiu o limite de fotos.', 'MEDIA_QUOTA', 422);
        }

        $ticket = $this->storage->createUploadTicket([
            'context' => 'couple-map',
            'context_id' => $mapId,
            'media_type' => 'photo',
            'original_filename' => $filename,
            'mime_type' => $mimeType,
            'max_size_bytes' => self::MAX_PHOTO_BYTES,
            'ttl_seconds' => 900,
            'user_id' => (string) $user->getId(),
        ]);
        $this->rateLimit->registerPresign($mapId);

        return [
            'media_id' => (string) ($ticket['file_id'] ?? ''),
            'upload_url' => (string) ($ticket['upload_url'] ?? ''),
            'upload_ticket' => (string) ($ticket['upload_ticket'] ?? ''),
            'expires_at' => (string) ($ticket['expires_at'] ?? ''),
        ];
    }

    /** @return array<string,mixed> */
    public function confirm(CoupleMap $map, string $mediaId): array
    {
        $file = $this->fileInMap($map, $mediaId);
        if ($file === null) {
            throw new BillingException('Foto não encontrada para este mapa.', 'MEDIA_NOT_FOUND', 404);
        }
        if (($file['status'] ?? null) !== 'active') {
            $this->storage->confirmFile($mediaId, 'photo', (string) ($file['mime_type'] ?? 'application/octet-stream'));
        }

        return ['id' => $mediaId, 'url' => $this->photoUrl($mediaId)];
    }

    /** Normalize photo references to storage IDs before persisting a draft/snapshot. */
    public function normalizeDraft(array $draft): array
    {
        $draft['coverPhoto'] = $this->photoId($draft['coverPhoto'] ?? null);
        if (is_array($draft['places'] ?? null)) {
            foreach ($draft['places'] as &$place) {
                if (!is_array($place)) {
                    continue;
                }
                $photos = is_array($place['photos'] ?? null) ? $place['photos'] : [];
                $place['photos'] = array_values(array_filter(array_map(fn ($photo) => $this->photoId($photo), $photos)));
            }
            unset($place);
        }
        return $draft;
    }

    /** Reject forged, pending, or cross-map photo references at publication time. */
    public function validateDraft(CoupleMap $map, array $draft): void
    {
        $references = $this->references($draft);
        if ($references === []) {
            return;
        }
        $valid = [];
        foreach ($this->filesFor($map) as $file) {
            if (($file['status'] ?? null) === 'active' && is_string($file['file_id'] ?? null)) {
                $valid[$file['file_id']] = true;
            }
        }

        if (count($references) > self::MAX_PHOTOS_PER_MAP) {
            throw new BillingException('Este mapa excede o limite de fotos.', 'MEDIA_QUOTA', 422);
        }
        foreach (array_unique($references) as $id) {
            if (!isset($valid[$id])) {
                throw new BillingException('Uma das fotos ainda não foi enviada ou não pertence a este mapa.', 'INVALID_MEDIA', 422);
            }
        }
    }

    /** @param array<string,mixed>|null $draft @return array<string,mixed>|null */
    public function hydrateDraft(CoupleMap $map, ?array $draft): ?array
    {
        if ($draft === null) {
            return null;
        }
        if ($this->references($draft) === []) {
            $draft['coverPhoto'] = null;
            foreach (($draft['places'] ?? []) as &$place) {
                if (is_array($place)) {
                    $place['photos'] = [];
                }
            }
            unset($place);
            return $draft;
        }
        $fileStatuses = [];
        try {
            $files = $this->filesFor($map);
        } catch (\Throwable) {
            return $this->withReferenceIds($draft);
        }
        foreach ($files as $file) {
            if (is_string($file['file_id'] ?? null)) {
                $fileStatuses[$file['file_id']] = (string) ($file['status'] ?? 'pending');
            }
        }
        $draft['coverPhoto'] = $this->photoReference($draft['coverPhoto'] ?? null, $fileStatuses);
        if (is_array($draft['places'] ?? null)) {
            foreach ($draft['places'] as &$place) {
                if (!is_array($place)) {
                    continue;
                }
                $photos = is_array($place['photos'] ?? null) ? $place['photos'] : [];
                $place['photos'] = array_values(array_filter(array_map(fn ($photo) => $this->photoReference($photo, $fileStatuses), $photos)));
            }
            unset($place);
        }
        return $draft;
    }

    private function photoReference(mixed $photo, array $fileStatuses): ?array
    {
        $id = $this->photoId($photo);
        if ($id === null || !isset($fileStatuses[$id])) {
            return null;
        }
        if ($fileStatuses[$id] !== 'active') {
            return ['id' => $id, 'url' => ''];
        }
        try {
            return ['id' => $id, 'url' => $this->photoUrl($id)];
        } catch (\Throwable) {
            return ['id' => $id, 'url' => ''];
        }
    }

    private function photoUrl(string $id): string
    {
        $data = $this->storage->getFileUrl($id, 'protected', self::PUBLIC_URL_TTL);
        $url = $data['url'] ?? null;
        if (!is_string($url) || $url === '') {
            throw new BillingException('Não foi possível preparar a foto.', 'MEDIA_URL_ERROR', 502);
        }
        return $url;
    }

    /** @return list<array<string,mixed>> */
    private function filesFor(CoupleMap $map): array
    {
        return $this->storage->listFiles('couple-map', (string) $map->getId());
    }

    /** @param list<array<string,mixed>> $files */
    private function fileInMap(CoupleMap $map, string $id): ?array
    {
        foreach ($this->filesFor($map) as $file) {
            if (($file['file_id'] ?? null) === $id) {
                return $file;
            }
        }
        return null;
    }

    private function photoId(mixed $photo): ?string
    {
        if (is_string($photo) && $photo !== '') {
            return $photo;
        }
        if (is_array($photo) && is_string($photo['id'] ?? null) && $photo['id'] !== '') {
            return $photo['id'];
        }
        return null;
    }

    /** @param array<string,mixed> $draft @return array<string,mixed> */
    private function withReferenceIds(array $draft): array
    {
        $cover = $this->photoId($draft['coverPhoto'] ?? null);
        $draft['coverPhoto'] = $cover === null ? null : ['id' => $cover, 'url' => ''];
        if (is_array($draft['places'] ?? null)) {
            foreach ($draft['places'] as &$place) {
                if (!is_array($place)) {
                    continue;
                }
                $place['photos'] = array_values(array_filter(array_map(function ($photo): ?array {
                    $id = $this->photoId($photo);
                    return $id === null ? null : ['id' => $id, 'url' => ''];
                }, is_array($place['photos'] ?? null) ? $place['photos'] : [])));
            }
            unset($place);
        }
        return $draft;
    }

    /** @param array<string,mixed> $draft @return list<string> */
    private function references(array $draft): array
    {
        $references = [];
        if (($cover = $this->photoId($draft['coverPhoto'] ?? null)) !== null) {
            $references[] = $cover;
        }
        foreach (($draft['places'] ?? []) as $place) {
            if (!is_array($place)) {
                continue;
            }
            foreach (($place['photos'] ?? []) as $photo) {
                if (($id = $this->photoId($photo)) !== null) {
                    $references[] = $id;
                }
            }
        }
        return $references;
    }
}
