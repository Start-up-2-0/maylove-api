<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Repository;
use App\Infrastructure\Persistence\Entity\CoupleMap;
use App\Infrastructure\Persistence\Entity\CoupleMapPublication;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
/** @extends ServiceEntityRepository<CoupleMapPublication> */
final class CoupleMapPublicationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry){parent::__construct($registry,CoupleMapPublication::class);}
    public function latest(CoupleMap $map): ?CoupleMapPublication{return $this->createQueryBuilder('p')->andWhere('p.map=:map')->setParameter('map',$map)->orderBy('p.createdAt','DESC')->addOrderBy('p.id','DESC')->setMaxResults(1)->getQuery()->getOneOrNullResult();}
    public function findByProviderId(string $id): ?CoupleMapPublication{return $this->findOneBy(['providerPaymentId'=>$id]);}
    public function findByProviderIdForUpdate(string $id): ?CoupleMapPublication
    {
        $query=$this->createQueryBuilder('p')->andWhere('p.providerPaymentId=:id')->setParameter('id',$id)->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH,true);
        return $query->getOneOrNullResult();
    }
    public function save(CoupleMapPublication $publication,bool $flush=true): void{$this->getEntityManager()->persist($publication);if($flush)$this->getEntityManager()->flush();}
}
