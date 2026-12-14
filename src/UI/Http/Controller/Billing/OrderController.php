<?php

declare(strict_types=1);

namespace App\UI\Http\Controller\Billing;

use App\Application\Billing\OrderCheckoutService;
use App\Infrastructure\Security\MayLoveUser;
use App\Infrastructure\Persistence\Repository\Billing\PaymentUpdateRepository;
use App\UI\Http\ApiResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/orders', name: 'orders_')]
final class OrderController extends AbstractController
{
    public function __construct(
        private readonly OrderCheckoutService $orderCheckoutService,
        private readonly PaymentUpdateRepository $paymentUpdateRepository,
    ) {
    }

    #[Route('/{id}', name: 'show', methods: ['GET'])]
    public function show(string $id, #[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if ($user === null) {
            return ApiResponse::error('Não autorizado.', 'UNAUTHORIZED', Response::HTTP_UNAUTHORIZED);
        }

        return ApiResponse::success('OK', $this->orderCheckoutService->getOwnedOrder($id, $user->getUser()));
    }

    #[Route('/{id}/payment/sync', name: 'payment_sync', methods: ['POST'])]
    public function sync(string $id, #[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if ($user === null) {
            return ApiResponse::error('Não autorizado.', 'UNAUTHORIZED', Response::HTTP_UNAUTHORIZED);
        }

        return ApiResponse::success(
            'Pagamento sincronizado.',
            $this->orderCheckoutService->synchronizeOwnedPayment($id, $user->getUser()),
        );
    }

    #[Route('/{id}/payment-stream', name: 'payment_stream', methods: ['GET'])]
    public function paymentStream(string $id, Request $request, #[CurrentUser] ?MayLoveUser $user): Response
    {
        if ($user === null) {
            return ApiResponse::error('Não autorizado.', 'UNAUTHORIZED', Response::HTTP_UNAUTHORIZED);
        }

        $order = $this->orderCheckoutService->getOwnedOrderEntity($id, $user->getUser());
        $lastEventId = (int) ($request->headers->get('Last-Event-ID') ?? $request->query->get('last_event_id', 0));
        $lastEventId = max(0, $lastEventId);

        $response = new StreamedResponse(function () use ($order, $lastEventId): void {
            $cursor = $lastEventId;
            $deadline = microtime(true) + 25;

            echo "retry: 1500\n\n";
            @ob_flush();
            @flush();

            while (!connection_aborted() && microtime(true) < $deadline) {
                $updates = $this->paymentUpdateRepository->findAfter($order, $cursor);
                foreach ($updates as $update) {
                    $cursor = $update->getId() ?? $cursor;
                    $payload = $update->getPayload();
                    $payload['event_type'] = $update->getEventType();
                    $payload['status'] = $update->getStatus();
                    $payload['attempt_id'] = $update->getAttemptId();

                    echo 'id: '.($update->getId() ?? $cursor)."\n";
                    echo "event: payment.update\n";
                    echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n";
                    @ob_flush();
                    @flush();

                    if ($update->getStatus() === 'paid') {
                        return;
                    }
                }

                echo ": heartbeat\n\n";
                @ob_flush();
                @flush();
                usleep(1000000);
            }
        });
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');

        return $response;
    }
}
