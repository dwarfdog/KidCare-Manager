<?php

namespace App\Repository;

use App\Entity\CourseSubcategory;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CourseSubcategory>
 */
class CourseSubcategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseSubcategory::class);
    }

    /** @return CourseSubcategory[] sous-categories actives, par famille puis par rang */
    public function findActiveForUser(User $user): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.user = :user')
            ->andWhere('s.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('s.category', 'ASC')
            ->addOrderBy('s.position', 'ASC')
            ->addOrderBy('s.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseSubcategory
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
