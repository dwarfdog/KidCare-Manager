<?php

namespace App\Repository;

use App\Entity\CourseOfflineConflict;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseOfflineConflict> */
class CourseOfflineConflictRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseOfflineConflict::class);
    }

    /** @return list<CourseOfflineConflict> conflits ouverts, le plus ancien d'abord */
    public function findOpenForUser(User $user): array
    {
        return array_values($this->findBy(['user' => $user, 'resolvedAt' => null], ['madeAt' => 'ASC', 'id' => 'ASC']));
    }

    public function countOpenForUser(User $user): int
    {
        return $this->count(['user' => $user, 'resolvedAt' => null]);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseOfflineConflict
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    /** @return list<CourseOfflineConflict> les conflits ouverts nes d'une meme action */
    public function findOpenOfAction(User $user, string $actionId): array
    {
        return array_values($this->findBy(['user' => $user, 'actionId' => $actionId, 'resolvedAt' => null], ['id' => 'ASC']));
    }
}
