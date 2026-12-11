<?php
declare(strict_types=1);
namespace App\UI\Http\Controller\Public;
use App\Application\Map\CoupleMapMediaService;
use App\Infrastructure\Persistence\Repository\CoupleMapRepository;
use App\UI\Http\ApiResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
#[Route('/public/couple-maps',name:'public_couple_maps_')]
final class PublicCoupleMapController extends AbstractController
{
    public function __construct(private readonly CoupleMapRepository $maps,private readonly CoupleMapMediaService $media){}
    #[Route('/{slug}',name:'show',methods:['GET'])]
    public function show(string $slug): JsonResponse
    {
        $map=$this->maps->findPublished($slug);
        if(!$map||!$map->getPublishedVersion())return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        return ApiResponse::success('OK',['slug'=>$map->getSlug(),'version_number'=>$map->getVersionNumber(),'content'=>$this->media->hydrateDraft($map,$map->getPublishedVersion())]);
    }
}
