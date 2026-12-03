<?php

namespace App\Repository;

use App\Entity\CourseCategory;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseCategory> */
class CourseCategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseCategory::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseCategory
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return CourseCategory[] */
    public function findActiveForUser(User $user): array
    {
        $categories = $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
        // Ordre alphabetique sans tenir compte des accents: "Épicerie" se range a E, pas apres Z.
        usort($categories, static fn (CourseCategory $a, CourseCategory $b): int => [\App\Service\Course\CourseChains::fold($a->getName()), $a->getId()] <=> [\App\Service\Course\CourseChains::fold($b->getName()), $b->getId()]);

        return $categories;
    }

    /** @return CourseCategory[] */
    public function findArchivedForUser(User $user): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archivedAt IS NOT NULL')
            ->setParameter('user', $user)
            ->orderBy('c.archivedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function countForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
