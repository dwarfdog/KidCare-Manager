<?php

namespace App\Repository;

use App\Entity\CourseProductGroup;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseProductGroup> */
class CourseProductGroupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseProductGroup::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseProductGroup
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    /** @return CourseProductGroup[] */
    public function findActiveForUser(User $user): array
    {
        return $this->createQueryBuilder('g')
            ->andWhere('g.user = :user')
            ->andWhere('g.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('g.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
