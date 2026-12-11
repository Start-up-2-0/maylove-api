<?php

declare(strict_types=1);

namespace App\UI\Http\Controller\Web;

use App\Infrastructure\Messenger\Message\ProcessAbacatePayWebhookMessage;
use App\Infrastructure\Payment\AbacatePayWebhookSignatureValidator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('', name: 'webhook_')]
final class AbacatePayWebhookController extends AbstractController
{
    public function __construct(
        private readonly AbacatePayWebhookSignatureValidator $signatureValidator,
        private readonly MessageBusInterface $messageBus,
        private readonly bool $webhookSignatureRequired,
    ) {
    }

    #[Route('/webhooks/abacatepay', name: 'abacatepay', methods: ['POST'])]
    public function handle(Request $request): Response
    {
        $payload = $request->getContent();
        $querySecret = $request->query->get('webhookSecret');
        $querySecret = is_string($querySecret) ? $querySecret : null;

        if ($this->webhookSignatureRequired && !$this->signatureValidator->validate(
            $request->headers->get('x-webhook-secret'),
            $querySecret,
            $request->headers->get('x-webhook-signature'),
            $payload,
        )) {
            return new Response('Assinatura inválida.', Response::HTTP_UNAUTHORIZED);
        }

        $body = json_decode($payload, true);
        if (!is_array($body)) {
            $body = [];
        }
        $eventType = is_string($body['event'] ?? null) ? (string) $body['event'] : 'unknown';
        $externalEventId = is_string($body['id'] ?? null) && $body['id'] !== ''
            ? (string) $body['id']
            : $eventType.':'.hash('sha256', $payload);

        $this->messageBus->dispatch(new ProcessAbacatePayWebhookMessage(
            $externalEventId,
            $eventType,
            $body,
        ));

        return new Response(null, Response::HTTP_OK);
    }
}
