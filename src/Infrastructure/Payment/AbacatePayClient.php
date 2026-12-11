<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment;

use App\Domain\Billing\Exception\BillingException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AbacatePayClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $apiKey,
        private readonly string $apiBaseUrl,
        private readonly int $pixExpiresIn,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function createTransparentPix(
        int $amountCents,
        string $externalId,
        string $description,
        array $metadata = [],
        ?int $expiresIn = null,
    ): array {
        $response = $this->request('POST', '/transparents/create', [
            'json' => [
                'method' => 'PIX',
                'data' => [
                    'amount' => $amountCents,
                    'expiresIn' => $expiresIn ?? $this->pixExpiresIn,
                    'description' => mb_substr($description, 0, 140),
                    'externalId' => $externalId,
                    'metadata' => $metadata,
                ],
            ],
        ]);

        $data = $this->extractData($response);
        if (!is_string($data['id'] ?? null) || !is_string($data['brCode'] ?? null)) {
            throw new BillingException(
                'A AbacatePay não retornou os dados do PIX.',
                'PAYMENT_GATEWAY_ERROR',
                502,
            );
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function createSubscriptionCheckout(
        string $productId,
        string $externalId,
        string $returnUrl,
        string $completionUrl,
        array $metadata = [],
    ): array {
        if ($productId === '') {
            throw new BillingException(
                'Produto de assinatura da AbacatePay não configurado.',
                'PAYMENT_NOT_CONFIGURED',
                503,
            );
        }

        $response = $this->request('POST', '/subscriptions/create', [
            'json' => [
                'items' => [['id' => $productId, 'quantity' => 1]],
                'externalId' => $externalId,
                'methods' => ['PIX'],
                'returnUrl' => $returnUrl,
                'completionUrl' => $completionUrl,
                'metadata' => $metadata,
            ],
        ]);

        $data = $this->extractData($response);
        if (!is_string($data['id'] ?? null) || !is_string($data['url'] ?? null)) {
            throw new BillingException(
                'A AbacatePay não retornou a URL do checkout PIX.',
                'PAYMENT_GATEWAY_ERROR',
                502,
            );
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function checkTransparent(string $paymentId): array
    {
        $response = $this->request('GET', '/transparents/check', [
            'query' => ['id' => $paymentId],
        ]);

        return $this->extractData($response);
    }

    /** @return array<string, mixed> */
    public function getTransparent(string $paymentId): array
    {
        $response = $this->request('GET', '/transparents/list', [
            'query' => ['id' => $paymentId, 'limit' => 1],
        ]);
        $items = $this->extractData($response);
        foreach ($items as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $paymentId) {
                return $item;
            }
        }
        throw new BillingException('Cobrança não encontrada na AbacatePay.', 'PAYMENT_GATEWAY_ERROR', 502);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $options = []): array
    {
        $this->assertConfigured();

        $response = $this->httpClient->request($method, rtrim($this->apiBaseUrl, '/').$path, array_merge([
            'headers' => [
                'Authorization' => 'Bearer '.$this->apiKey,
                'Content-Type' => 'application/json',
            ],
        ], $options));

        $body = $response->getContent(false);
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $statusCode = $response->getStatusCode();

        if ($statusCode < 200 || $statusCode >= 300 || ($decoded['success'] ?? true) === false) {
            $message = is_string($decoded['error'] ?? null)
                ? (string) $decoded['error']
                : 'Erro ao comunicar com a AbacatePay.';

            throw new BillingException($message, 'PAYMENT_GATEWAY_ERROR', 502);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private function extractData(array $response): array
    {
        if (!isset($response['data']) || !is_array($response['data'])) {
            throw new BillingException(
                'Resposta inválida da AbacatePay.',
                'PAYMENT_GATEWAY_ERROR',
                502,
            );
        }

        /** @var array<string, mixed> $data */
        return $response['data'];
    }

    private function assertConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new BillingException(
                'AbacatePay não configurado. Defina ABACATEPAY_API_KEY.',
                'PAYMENT_NOT_CONFIGURED',
                503,
            );
        }
    }
}
