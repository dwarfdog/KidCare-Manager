<?php

namespace App\Repository;

use App\Entity\CourseBudget;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseBudget> */
class CourseBudgetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseBudget::class);
    }

    /** L'objectif en vigueur pour une periode: le dernier enregistre a cette periode ou avant. */
    public function findInForce(User $user, string $periodKey): ?CourseBudget
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.user = :user')
            ->andWhere('b.periodKey <= :key')
            ->setParameter('user', $user)
            ->setParameter('key', $periodKey)
            ->orderBy('b.periodKey', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
