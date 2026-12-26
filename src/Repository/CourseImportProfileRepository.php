<?php

namespace App\Repository;

use App\Entity\CourseImportProfile;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseImportProfile> */
class CourseImportProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseImportProfile::class);
    }

    /** @return CourseImportProfile[] */
    public function findAllForUser(User $user): array
    {
        // Le nom est chiffre: le tri se fait ici.
        $profiles = $this->findBy(['user' => $user]);
        usort($profiles, static fn (CourseImportProfile $a, CourseImportProfile $b): int => \App\Service\Course\CourseOrder::compare($a->getName(), $b->getName()));

        return $profiles;
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseImportProfile
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
