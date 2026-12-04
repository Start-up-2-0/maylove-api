<?php

declare(strict_types=1);

namespace App\UI\Http\Controller\Admin;

use App\Domain\User\UserRole;
use App\Infrastructure\Security\MayLoveUser;
use App\UI\Http\ApiResponse;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/admin', name: 'admin_')]
final class AdminCatalogController extends AbstractController
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    #[Route('/overview', name: 'overview', methods: ['GET'])]
    public function overview(#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($user)) {
            return $denied;
        }

        $types = $this->connection->fetchAllAssociative(
            'SELECT id, slug, name, icon, sort_order, is_active FROM tribute_types ORDER BY sort_order ASC, name ASC',
        );

        $templates = $this->connection->fetchAllAssociative(
            'SELECT t.id, t.slug, t.name, t.primary_color, t.max_photos, t.is_active, c.name AS category_name FROM templates t LEFT JOIN template_categories c ON c.id = t.category_id ORDER BY t.name ASC',
        );

        $tributesTotal = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tributes WHERE deleted_at IS NULL');
        $publishedTotal = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM tributes WHERE status = 'published' AND deleted_at IS NULL");

        return ApiResponse::success('OK', [
            'stats' => [
                'tributes_total' => $tributesTotal,
                'published_total' => $publishedTotal,
                'tribute_types_total' => count($types),
                'templates_total' => count($templates),
            ],
            'tribute_types' => $types,
            'templates' => $templates,
        ]);
    }

    #[Route('/tribute-types', name: 'tribute_types_create', methods: ['POST'])]
    public function createTributeType(Request $request, #[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($user)) {
            return $denied;
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode($request->getContent(), true) ?? [];
        $name = trim((string) ($payload['name'] ?? ''));
        $slug = strtolower(trim((string) ($payload['slug'] ?? '')));
        $icon = trim((string) ($payload['icon'] ?? '❤️')) ?: '❤️';
        $sortOrder = isset($payload['sort_order']) ? (int) $payload['sort_order'] : 50;

        if ($name === '' || $slug === '' || !preg_match('/^[a-z0-9-]+$/', $slug)) {
            return ApiResponse::error(
                'Informe nome válido e slug contendo apenas letras minúsculas, números e hífen.',
                'VALIDATION_ERROR',
                Response::HTTP_BAD_REQUEST,
            );
        }

        $exists = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tribute_types WHERE slug = ?', [$slug]);
        if ($exists > 0) {
            return ApiResponse::error('Já existe um tipo com este slug.', 'DUPLICATE_SLUG', Response::HTTP_CONFLICT);
        }

        $id = (string) Uuid::v7();
        $this->connection->insert('tribute_types', [
            'id' => $id,
            'slug' => $slug,
            'name' => mb_substr($name, 0, 120),
            'icon' => mb_substr($icon, 0, 16),
            'default_palette' => json_encode(['primary' => '#E11D7A', 'secondary' => '#FCE7F3', 'background' => '#FFF8FB']),
            'default_texts' => json_encode(['title_suggestion' => $name]),
            'sort_order' => $sortOrder,
            'is_active' => 1,
        ]);

        // Vincula automaticamente aos templates ativos
        $this->connection->executeStatement(
            'INSERT IGNORE INTO template_tribute_types (id, template_id, tribute_type_id) SELECT UUID(), id, ? FROM templates WHERE is_active = 1',
            [$id],
        );

        return ApiResponse::success('Tipo de homenagem criado.', [
            'id' => $id,
            'slug' => $slug,
            'name' => $name,
            'icon' => $icon,
            'sort_order' => $sortOrder,
            'is_active' => 1,
        ], Response::HTTP_CREATED);
    }

    #[Route('/tribute-types/{id}', name: 'tribute_types_update', methods: ['PATCH'])]
    public function updateTributeType(string $id, Request $request, #[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($user)) {
            return $denied;
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode($request->getContent(), true) ?? [];
        $updates = [];

        if (isset($payload['name']) && trim((string) $payload['name']) !== '') {
            $updates['name'] = mb_substr(trim((string) $payload['name']), 0, 120);
        }
        if (array_key_exists('is_active', $payload)) {
            $updates['is_active'] = $payload['is_active'] ? 1 : 0;
        }
        if (isset($payload['sort_order']) && is_numeric($payload['sort_order'])) {
            $updates['sort_order'] = (int) $payload['sort_order'];
        }

        if ($updates !== []) {
            $this->connection->update('tribute_types', $updates, ['id' => $id]);
        }

        $row = $this->connection->fetchAssociative(
            'SELECT id, slug, name, icon, sort_order, is_active FROM tribute_types WHERE id = ?',
            [$id],
        );

        if ($row === false) {
            return ApiResponse::error('Tipo não encontrado.', 'NOT_FOUND', Response::HTTP_NOT_FOUND);
        }

        return ApiResponse::success('Tipo atualizado.', $row);
    }

    private function denyUnlessAdmin(?MayLoveUser $user): ?JsonResponse
    {
        if ($user === null) {
            return ApiResponse::error('Não autorizado.', 'UNAUTHORIZED', Response::HTTP_UNAUTHORIZED);
        }

        if ($user->getUser()->getRole() !== UserRole::Admin) {
            return ApiResponse::error(
                'Acesso restrito a administradores.',
                'FORBIDDEN',
                Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }
}
