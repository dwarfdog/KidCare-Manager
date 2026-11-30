<?php

namespace App\Repository;

use App\Entity\MonthlyPaymentAdjustment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\MonthlyPayment;
use App\Entity\User;

/** @extends ServiceEntityRepository<MonthlyPaymentAdjustment> */
class MonthlyPaymentAdjustmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MonthlyPaymentAdjustment::class);
    }

    /** @return MonthlyPaymentAdjustment[] toutes les lignes d'une nounou, de la plus ancienne a la plus recente */
    public function findForNanny(User $user, string $nannySnapshotKey): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->andWhere('a.nannySnapshotKey = :key')
            ->setParameter('user', $user)
            ->setParameter('key', $nannySnapshotKey)
            ->orderBy('a.originMonth', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return MonthlyPaymentAdjustment[] reliquats recus par un mois */
    public function findForTarget(MonthlyPayment $payment): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.targetPayment = :payment')
            ->setParameter('payment', $payment)
            ->orderBy('a.originMonth', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return MonthlyPaymentAdjustment[] reliquats en attente d'un mois qui puisse les recevoir */
    public function findPending(User $user, ?string $nannySnapshotKey = null): array
    {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->andWhere('a.targetPayment IS NULL')
            ->setParameter('user', $user)
            ->orderBy('a.originMonth', 'ASC')
            ->addOrderBy('a.id', 'ASC');
        if ($nannySnapshotKey !== null) {
            $qb->andWhere('a.nannySnapshotKey = :key')->setParameter('key', $nannySnapshotKey);
        }

        return $qb->getQuery()->getResult();
    }

    public function findOneForUser(User $user, string $publicId): ?MonthlyPaymentAdjustment
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
