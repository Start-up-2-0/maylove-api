<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment;

final class AbacatePayWebhookSignatureValidator
{
    public function __construct(
        private readonly string $webhookSecret,
        private readonly string $publicKey,
    ) {
    }

    public function validate(
        ?string $headerSecret,
        ?string $querySecret,
        ?string $signature,
        string $payload,
    ): bool {
        if ($this->webhookSecret === '' || $signature === null || $signature === '') {
            return false;
        }

        $receivedSecret = $headerSecret ?: $querySecret;
        if ($receivedSecret === null || !$this->safeEquals($receivedSecret, $this->webhookSecret)) {
            return false;
        }

        if ($headerSecret !== null && $querySecret !== null && !$this->safeEquals($headerSecret, $querySecret)) {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $payload, $this->publicKey, true));

        return $this->safeEquals($expected, $signature);
    }

    private function safeEquals(string $left, string $right): bool
    {
        return strlen($left) === strlen($right) && hash_equals($left, $right);
    }
}
