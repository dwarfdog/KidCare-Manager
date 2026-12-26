<?php

namespace App\Repository;

use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Service\Course\CourseOrder;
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

    /**
     * @return CourseSubcategory[] sous-categories actives, famille par famille, dans l'ordre commun
     *                             (App\Service\Course\CourseOrder): de A a Z, « Divers » et « Autres » en dernier
     */
    public function findActiveForUser(User $user): array
    {
        $subcategories = $this->createQueryBuilder('s')
            ->addSelect('c')
            ->innerJoin('s.category', 'c')
            ->andWhere('s.user = :user')
            ->andWhere('s.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
        usort($subcategories, static fn (CourseSubcategory $a, CourseSubcategory $b): int => CourseOrder::compare((string) $a->getCategory()?->getName(), (string) $b->getCategory()?->getName())
            ?: ($a->getCategory()?->getId() <=> $b->getCategory()?->getId())
            ?: CourseOrder::compare($a->getName(), $b->getName()));

        return $subcategories;
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseSubcategory
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
