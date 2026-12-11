<?php

declare(strict_types=1);

namespace App\Application\Map;

use App\Domain\Billing\Exception\BillingException;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CoupleMapGeocodingService
{
    private const ENDPOINT = 'https://nominatim.openstreetmap.org/search';
    private const MIN_REQUEST_INTERVAL_MICROSECONDS = 1_100_000;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly Connection $connection,
        #[Autowire('%app.url%')]
        private readonly string $appUrl,
    ) {
    }

    /** @return list<array{place_id:int,lat:string,lon:string,display_name:string,address:array<string,string>}> */
    public function search(string $query): array
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $query));
        if (mb_strlen($normalized) < 3 || mb_strlen($normalized) > 240) {
            throw new BillingException('Digite entre 3 e 240 caracteres para buscar um lugar.', 'INVALID_PLACE_QUERY', 422);
        }

        $key = 'couple_map_geocoding_'.hash('sha256', mb_strtolower($normalized));

        try {
            return $this->cache->get($key, function (ItemInterface $item) use ($normalized): array {
                $item->expiresAfter(86400);
                $this->waitForProviderSlot();

                $response = $this->httpClient->request('GET', self::ENDPOINT, [
                    'query' => [
                        'q' => $normalized,
                        'format' => 'jsonv2',
                        'addressdetails' => '1',
                        'limit' => '5',
                        'accept-language' => 'pt-BR',
                    ],
                    'headers' => [
                        'Accept' => 'application/json',
                        'User-Agent' => 'MayLov/1.0 ('.$this->appUrl.')',
                        'Referer' => $this->appUrl,
                    ],
                    'timeout' => 8,
                ]);

                $status = $response->getStatusCode();
                if ($status === 429) {
                    throw new BillingException('A busca de locais atingiu o limite temporário. Aguarde um momento e tente novamente.', 'GEOCODING_RATE_LIMIT', 429);
                }
                if ($status < 200 || $status >= 300) {
                    throw new BillingException('Busca de locais temporariamente indisponível.', 'GEOCODING_UNAVAILABLE', 502);
                }

                return $this->normalizeResults($response->toArray(false));
            });
        } catch (BillingException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new BillingException('Não foi possível buscar este local. Tente novamente.', 'GEOCODING_UNAVAILABLE', 502);
        }
    }

    private function waitForProviderSlot(): void
    {
        $reservedAt = $this->connection->transactional(function (Connection $connection): float {
            $slot = $connection->fetchOne(
                "SELECT GREATEST(UTC_TIMESTAMP(6), COALESCE(next_allowed_at, '1970-01-01 00:00:00.000000')) FROM couple_map_geocode_rate_limit WHERE id = 1 FOR UPDATE",
            );
            if (!is_string($slot)) {
                throw new \RuntimeException('Geocoding rate-limit row is missing.');
            }

            $nextAllowed = (new \DateTimeImmutable($slot, new \DateTimeZone('UTC')))
                ->modify('+'.self::MIN_REQUEST_INTERVAL_MICROSECONDS.' microseconds')
                ->format('Y-m-d H:i:s.u');
            $connection->executeStatement(
                'UPDATE couple_map_geocode_rate_limit SET next_allowed_at = ? WHERE id = 1',
                [$nextAllowed],
            );

            return (float) (new \DateTimeImmutable($slot, new \DateTimeZone('UTC')))->format('U.u');
        });

        $waitMicroseconds = (int) ceil(max(0, $reservedAt - microtime(true)) * 1_000_000);
        if ($waitMicroseconds > 0) {
            usleep($waitMicroseconds);
        }
    }

    /** @param mixed $payload @return list<array{place_id:int,lat:string,lon:string,display_name:string,address:array<string,string>}> */
    private function normalizeResults(mixed $payload): array
    {
        if (!is_array($payload)) {
            throw new BillingException('Resposta de busca inválida.', 'GEOCODING_UNAVAILABLE', 502);
        }

        $results = [];
        foreach (array_slice($payload, 0, 5) as $result) {
            if (!is_array($result)
                || !is_numeric($result['place_id'] ?? null)
                || !is_numeric($result['lat'] ?? null)
                || !is_numeric($result['lon'] ?? null)
                || (float) $result['lat'] < -90 || (float) $result['lat'] > 90
                || (float) $result['lon'] < -180 || (float) $result['lon'] > 180
                || !is_string($result['display_name'] ?? null)) {
                continue;
            }

            $address = [];
            $rawAddress = is_array($result['address'] ?? null) ? $result['address'] : [];
            foreach (['city', 'town', 'village', 'state', 'country'] as $field) {
                if (is_string($rawAddress[$field] ?? null)) {
                    $address[$field] = $rawAddress[$field];
                }
            }

            $results[] = [
                'place_id' => (int) $result['place_id'],
                'lat' => (string) $result['lat'],
                'lon' => (string) $result['lon'],
                'display_name' => mb_substr($result['display_name'], 0, 500),
                'address' => $address,
            ];
        }

        return $results;
    }
}
