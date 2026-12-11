<?php

declare(strict_types=1);

namespace App\Infrastructure\Messenger\Handler;

use App\Application\Billing\AbacatePayWebhookProcessor;
use App\Infrastructure\Messenger\Message\ProcessAbacatePayWebhookMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ProcessAbacatePayWebhookHandler
{
    public function __construct(
        private readonly AbacatePayWebhookProcessor $webhookProcessor,
    ) {
    }

    public function __invoke(ProcessAbacatePayWebhookMessage $message): void
    {
        $this->webhookProcessor->process(
            $message->externalEventId,
            $message->eventType,
            $message->payload,
        );
    }
}
