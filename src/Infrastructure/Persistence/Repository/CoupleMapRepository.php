<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Repository;
use App\Infrastructure\Persistence\Entity\CoupleMap;
use App\Infrastructure\Persistence\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;
/** @extends ServiceEntityRepository<CoupleMap> */
final class CoupleMapRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry,CoupleMap::class); }
    /** @return list<CoupleMap> */
    public function findByUser(User $user): array { return $this->createQueryBuilder('m')->andWhere('m.user = :user')->setParameter('user',$user)->orderBy('m.updatedAt','DESC')->getQuery()->getResult(); }
    public function findOwned(string $id, User $user): ?CoupleMap { if (!Uuid::isValid($id)) return null; return $this->findOneBy(['id'=>Uuid::fromString($id),'user'=>$user]); }
    public function findOwnedForUpdate(string $id, User $user): ?CoupleMap
    {
        if (!Uuid::isValid($id)) return null;
        return $this->createQueryBuilder('m')->andWhere('m.id=:id')->andWhere('m.user=:user')
            ->setParameter('id',Uuid::fromString($id),'uuid')->setParameter('user',$user)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
    }
    public function findForUpdate(Uuid $id): ?CoupleMap
    {
        $query=$this->createQueryBuilder('m')->andWhere('m.id=:id')->setParameter('id',$id,'uuid')->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH,true);
        return $query->getOneOrNullResult();
    }
    public function findPublished(string $slug): ?CoupleMap { return $this->createQueryBuilder('m')->andWhere('m.slug=:slug')->andWhere('m.publishedVersion IS NOT NULL')->setParameter('slug',$slug)->getQuery()->getOneOrNullResult(); }
    public function save(CoupleMap $map): void { $this->getEntityManager()->persist($map); $this->getEntityManager()->flush(); }
}
