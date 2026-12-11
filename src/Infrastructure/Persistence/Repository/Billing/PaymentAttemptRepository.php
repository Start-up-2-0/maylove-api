<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository\Billing;

use App\Domain\Billing\PaymentAttemptStatus;
use App\Infrastructure\Persistence\Entity\Billing\Order;
use App\Infrastructure\Persistence\Entity\Billing\PaymentAttempt;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentAttempt>
 */
final class PaymentAttemptRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentAttempt::class);
    }

    public function findLatestByOrder(Order $order): ?PaymentAttempt
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.order = :order')
            ->setParameter('order', $order)
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findActiveByOrder(Order $order): ?PaymentAttempt
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.order = :order')
            ->andWhere('a.status = :status')
            ->andWhere('a.expiresAt IS NULL OR a.expiresAt > :now')
            ->setParameter('order', $order)
            ->setParameter('status', PaymentAttemptStatus::Pending)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByProviderPaymentId(string $providerPaymentId): ?PaymentAttempt
    {
        return $this->findOneBy(['providerPaymentId' => $providerPaymentId]);
    }

    public function findByExternalReference(string $externalReference): ?PaymentAttempt
    {
        return $this->findOneBy(['externalReference' => $externalReference]);
    }

    public function save(PaymentAttempt $attempt, bool $flush = true): void
    {
        $em = $this->getEntityManager();
        $em->persist($attempt);
        if ($flush) {
            $em->flush();
        }
    }
}
