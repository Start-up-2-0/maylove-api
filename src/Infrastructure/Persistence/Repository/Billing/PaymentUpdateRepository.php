<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository\Billing;

use App\Infrastructure\Persistence\Entity\Billing\Order;
use App\Infrastructure\Persistence\Entity\Billing\PaymentUpdate;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentUpdate>
 */
final class PaymentUpdateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentUpdate::class);
    }

    /** @return list<PaymentUpdate> */
    public function findAfter(Order $order, int $lastId): array
    {
        /** @var list<PaymentUpdate> $updates */
        $updates = $this->createQueryBuilder('u')
            ->andWhere('u.order = :order')
            ->andWhere('u.id > :lastId')
            ->setParameter('order', $order)
            ->setParameter('lastId', $lastId)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();

        return $updates;
    }

    public function existsByEventId(string $eventId): bool
    {
        return $this->count(['eventId' => $eventId]) > 0;
    }

    public function save(PaymentUpdate $update, bool $flush = true): void
    {
        $em = $this->getEntityManager();
        $em->persist($update);
        if ($flush) {
            $em->flush();
        }
    }
}
