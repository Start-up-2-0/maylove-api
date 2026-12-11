<?php

declare(strict_types=1);

namespace App\UI\Http\Controller\Catalog;

use App\Application\Tribute\TributeThemeCatalog;
use App\UI\Http\ApiResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class TributeThemeController extends AbstractController
{
    #[Route('/tribute-themes', name: 'tribute_themes_list', methods: ['GET'])]
    public function list(TributeThemeCatalog $catalog): JsonResponse
    {
        return ApiResponse::success('OK', $catalog->list());
    }
}
