<?php
declare(strict_types=1);
namespace App\UI\Http\Controller;
use App\Infrastructure\Persistence\Entity\CoupleMap;
use App\Infrastructure\Persistence\Repository\CoupleMapRepository;
use App\Application\Map\CoupleMapCheckoutService;
use App\Application\Map\CoupleMapGeocodingService;
use App\Application\Map\CoupleMapMediaService;
use App\Infrastructure\Security\MayLoveUser;
use App\UI\Http\ApiResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Doctrine\ORM\EntityManagerInterface;
#[Route('/couple-maps',name:'couple_maps_')]
final class CoupleMapController extends AbstractController
{
    public function __construct(private readonly CoupleMapRepository $maps,private readonly CoupleMapCheckoutService $checkout,private readonly CoupleMapMediaService $media,private readonly CoupleMapGeocodingService $geocoding,private readonly EntityManagerInterface $em) {}
    #[Route('',name:'create',methods:['POST'])]
    public function create(#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if (!$user) return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=new CoupleMap($user->getUser()); $this->maps->save($map);
        return ApiResponse::success('Rascunho criado.',$this->serialize($map),Response::HTTP_CREATED);
    }
    #[Route('',name:'list',methods:['GET'])]
    public function list(#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if (!$user) return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        return ApiResponse::success('OK',array_map(fn(CoupleMap $map)=>$this->serialize($map),$this->maps->findByUser($user->getUser())));
    }
    #[Route('/geocoding/search',name:'geocoding_search',methods:['GET'])]
    public function geocode(Request $request,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if (!$user) return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $query=$request->query->get('q');
        if (!is_string($query)) return ApiResponse::error('Informe o nome ou endereço do local.','INVALID_PLACE_QUERY',422);
        try { return ApiResponse::success('OK',$this->geocoding->search($query)); }
        catch(\App\Domain\Billing\Exception\BillingException $error) { return ApiResponse::error($error->getMessage(),$error->getErrorCode(),$error->getStatusCode()); }
    }
    #[Route('/{id}',name:'show',methods:['GET'])]
    public function show(string $id,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if (!$user) return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=$this->maps->findOwned($id,$user->getUser());
        return $map?ApiResponse::success('OK',$this->serialize($map)):ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
    }
    #[Route('/{id}',name:'update',methods:['PATCH'])]
    public function update(string $id,Request $request,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if (!$user) return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $payload=json_decode($request->getContent(),true);
        if (!is_array($payload)||!is_array($payload['draft']??null)||!is_array($payload['draft']['places']??null)||count($payload['draft']['places'])>100) return ApiResponse::error('Rascunho inválido.','INVALID_MAP',422);
        foreach($payload['draft']['places'] as $place) {
            if(!is_array($place)) return ApiResponse::error('Lembrança inválida.','INVALID_MAP',422);
            $lat=$place['lat']??null; $lon=$place['lon']??null;
            if(($lat!==null&&(!is_numeric($lat)||(float)$lat < -90||(float)$lat > 90))||($lon!==null&&(!is_numeric($lon)||(float)$lon < -180||(float)$lon > 180))) return ApiResponse::error('Coordenadas inválidas.','INVALID_COORDINATES',422);
        }
        $draft=$this->media->normalizeDraft($payload['draft']);
        $map=$this->em->wrapInTransaction(function()use($id,$user,$draft):?CoupleMap{
            $owned=$this->maps->findOwnedForUpdate($id,$user->getUser());
            if(!$owned)return null;
            $owned->saveDraft($draft); $this->maps->save($owned);
            return $owned;
        });
        if(!$map)return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        return ApiResponse::success('Rascunho salvo.',$this->serialize($map));
    }
    #[Route('/{id}/media/presign',name:'media_presign',methods:['POST'])]
    public function presignMedia(string $id,Request $request,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if(!$user)return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=$this->maps->findOwned($id,$user->getUser());
        if(!$map)return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        $payload=json_decode($request->getContent(),true);
        if(!is_array($payload))return ApiResponse::error('Pedido de upload inválido.','INVALID_MEDIA',422);
        try{return ApiResponse::success('Upload pronto.',$this->media->presign($map,$user->getUser(),$payload));}
        catch(\App\Domain\Billing\Exception\BillingException $error){return ApiResponse::error($error->getMessage(),$error->getErrorCode(),$error->getStatusCode());}
    }
    #[Route('/{id}/media/{mediaId}/confirm',name:'media_confirm',methods:['POST'])]
    public function confirmMedia(string $id,string $mediaId,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if(!$user)return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=$this->maps->findOwned($id,$user->getUser());
        if(!$map)return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        try{return ApiResponse::success('Foto enviada.',$this->media->confirm($map,$mediaId));}
        catch(\App\Domain\Billing\Exception\BillingException $error){return ApiResponse::error($error->getMessage(),$error->getErrorCode(),$error->getStatusCode());}
    }
    #[Route('/{id}/checkout',name:'checkout',methods:['POST'])]
    public function checkout(string $id,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if(!$user)return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=$this->maps->findOwned($id,$user->getUser());
        if(!$map)return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        try{return ApiResponse::success('Checkout pronto.',$this->checkout->checkout($map,$user->getUser()));}
        catch(\App\Domain\Billing\Exception\BillingException $error){return ApiResponse::error($error->getMessage(),$error->getErrorCode(),$error->getStatusCode());}
    }
    #[Route('/{id}/quote',name:'quote',methods:['GET'])]
    public function quote(string $id,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if(!$user)return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=$this->maps->findOwned($id,$user->getUser());
        if(!$map)return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        try{return ApiResponse::success('OK',$this->checkout->quote($map));}
        catch(\App\Domain\Billing\Exception\BillingException $error){return ApiResponse::error($error->getMessage(),$error->getErrorCode(),$error->getStatusCode());}
    }
    #[Route('/{id}/checkout',name:'checkout_status',methods:['GET'])]
    public function checkoutStatus(string $id,#[CurrentUser] ?MayLoveUser $user): JsonResponse
    {
        if(!$user)return ApiResponse::error('Não autorizado.','UNAUTHORIZED',401);
        $map=$this->maps->findOwned($id,$user->getUser());
        if(!$map)return ApiResponse::error('Mapa não encontrado.','MAP_NOT_FOUND',404);
        try{return ApiResponse::success('OK',$this->checkout->synchronize($map,$user->getUser()));}
        catch(\App\Domain\Billing\Exception\BillingException $error){return ApiResponse::error($error->getMessage(),$error->getErrorCode(),$error->getStatusCode());}
    }
    /** @return array<string,mixed> */
    private function serialize(CoupleMap $map): array { return ['id'=>(string)$map->getId(),'slug'=>$map->getSlug(),'status'=>$map->getStatus(),'draft'=>$this->media->hydrateDraft($map,$map->getDraft()),'published_version'=>$this->media->hydrateDraft($map,$map->getPublishedVersion()),'version_number'=>$map->getVersionNumber(),'updated_at'=>$map->getUpdatedAt()->format(\DateTimeInterface::ATOM)]; }
}
