<?php

declare(strict_types=1);

namespace App\UI\Http\Controller\Public;

use App\Application\Public\PublicTributeQueryService;
use App\Application\Public\PublicTributeSerializer;
use App\Application\Public\TributeViewService;
use App\UI\Http\ApiResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/public/tributes', name: 'public_tributes_')]
final class PublicTributeController extends AbstractController
{
    public function __construct(
        private readonly PublicTributeQueryService $queryService,
        private readonly PublicTributeSerializer $serializer,
        private readonly TributeViewService $viewService,
    ) {
    }

    #[Route('/{slug}', name: 'show', methods: ['GET'])]
    public function show(string $slug, Request $request): JsonResponse
    {
        $tribute = $this->queryService->getPublishedBySlug($slug);
        $password = $request->headers->get('X-Tribute-Password');
        $this->queryService->assertUnlocked($tribute, $password);

        return ApiResponse::success('OK', $this->serializer->serialize($tribute));
    }

    #[Route('/{slug}/unlock', name: 'unlock', methods: ['POST'])]
    public function unlock(string $slug, Request $request): JsonResponse
    {
        /** @var array{password?: string} $payload */
        $payload = json_decode($request->getContent(), true) ?? [];
        $tribute = $this->queryService->getPublishedBySlug($slug);
        $this->queryService->assertUnlocked($tribute, isset($payload['password']) ? (string) $payload['password'] : null);

        return ApiResponse::success('Homenagem desbloqueada.', $this->serializer->serialize($tribute));
    }

    #[Route('/{slug}/view', name: 'view', methods: ['POST'])]
    public function recordView(string $slug, Request $request): Response
    {
        /** @var array{session_id?: string} $payload */
        $payload = json_decode($request->getContent(), true) ?? [];

        $this->viewService->recordView($slug, (string) ($payload['session_id'] ?? ''));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
