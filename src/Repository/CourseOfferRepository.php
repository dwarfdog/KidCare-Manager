<?php

namespace App\Repository;

use App\Entity\CourseOffer;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseOffer> */
class CourseOfferRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseOffer::class);
    }

    /** @return CourseOffer[] offres non archivees, les plus recentes d'abord */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :user')
            ->andWhere('o.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('o.endsOn', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return CourseOffer[] offres valables ce jour-la */
    public function findActiveOn(User $user, \DateTimeInterface $day): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :user')
            ->andWhere('o.archivedAt IS NULL')
            ->andWhere('o.startsOn <= :day')
            ->andWhere('o.endsOn >= :day')
            ->setParameter('user', $user)
            ->setParameter('day', $day->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseOffer
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
