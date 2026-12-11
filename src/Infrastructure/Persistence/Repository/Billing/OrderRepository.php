<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository\Billing;

use App\Infrastructure\Persistence\Entity\Billing\Order;
use App\Infrastructure\Persistence\Entity\Tribute;
use App\Infrastructure\Persistence\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Order>
 */
final class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function findByTribute(Tribute $tribute): ?Order
    {
        return $this->findOneBy(['tribute' => $tribute]);
    }

    public function findByTributeForUpdate(Tribute $tribute): ?Order
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.tribute = :tribute')
            ->setParameter('tribute', $tribute)
            ->setMaxResults(1)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }

    public function findByExternalReference(string $externalReference): ?Order
    {
        return $this->findOneBy(['externalReference' => $externalReference]);
    }

    public function findByIdForUpdate(Uuid $id): ?Order
    {
        $query = $this->createQueryBuilder('o')
            ->addSelect('t', 'pp')
            ->innerJoin('o.tribute', 't')
            ->innerJoin('o.productPrice', 'pp')
            ->andWhere('o.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery();

        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);

        return $query->getOneOrNullResult();
    }

    public function findOwnedById(Uuid $id, Uuid $userId): ?Order
    {
        return $this->createQueryBuilder('o')
            ->addSelect('t', 'pp')
            ->innerJoin('o.tribute', 't')
            ->innerJoin('o.productPrice', 'pp')
            ->andWhere('o.id = :id')
            ->andWhere('o.user = :userId')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('userId', $userId, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOwnedByIdForUpdate(Uuid $id, Uuid $userId): ?Order
    {
        $query = $this->createQueryBuilder('o')
            ->addSelect('t', 'pp')
            ->innerJoin('o.tribute', 't')
            ->innerJoin('o.productPrice', 'pp')
            ->andWhere('o.id = :id')
            ->andWhere('o.user = :userId')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('userId', $userId, 'uuid')
            ->getQuery();

        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);

        return $query->getOneOrNullResult();
    }

    public function save(Order $order, bool $flush = true): void
    {
        $em = $this->getEntityManager();
        $em->persist($order);
        if ($flush) {
            $em->flush();
        }
    }
}
