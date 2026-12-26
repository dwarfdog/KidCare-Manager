<?php

namespace App\Repository;

use App\Entity\CourseLabelReading;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseLabelReading> */
class CourseLabelReadingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseLabelReading::class);
    }

    /** @return list<CourseLabelReading> la plus ancienne photo d'abord */
    public function findForUser(User $user): array
    {
        return array_values($this->findBy(['user' => $user], ['takenAt' => 'ASC', 'id' => 'ASC']));
    }

    public function countForUser(User $user): int
    {
        return $this->count(['user' => $user]);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseLabelReading
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
