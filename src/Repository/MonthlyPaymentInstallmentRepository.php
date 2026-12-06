<?php

namespace App\Repository;

use App\Entity\MonthlyPaymentInstallment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\MonthlyPayment;
use App\Entity\User;

/** @extends ServiceEntityRepository<MonthlyPaymentInstallment> */
class MonthlyPaymentInstallmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MonthlyPaymentInstallment::class);
    }

    /** @return MonthlyPaymentInstallment[] du plus ancien au plus recent */
    public function findForPayment(MonthlyPayment $payment): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.payment = :payment')
            ->setParameter('payment', $payment)
            ->orderBy('i.paidOn', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function sumForPayment(MonthlyPayment $payment): float
    {
        return round((float) $this->createQueryBuilder('i')
            ->select('COALESCE(SUM(i.amount), 0)')
            ->andWhere('i.payment = :payment')
            ->setParameter('payment', $payment)
            ->getQuery()
            ->getSingleScalarResult(), 2);
    }

    public function findOneForUser(User $user, string $publicId): ?MonthlyPaymentInstallment
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
