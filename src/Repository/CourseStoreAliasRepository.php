<?php

namespace App\Repository;

use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Service\Course\CourseTextKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseStoreAlias> */
class CourseStoreAliasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly CourseTextKey $keys)
    {
        parent::__construct($registry, CourseStoreAlias::class);
    }

    public function findOneForUserByLabel(User $user, string $normalizedLabel): ?CourseStoreAlias
    {
        return $this->findOneBy(['user' => $user, 'textKey' => $this->keys->of((int) $user->getId(), CourseTextKey::STORE_ALIAS, $normalizedLabel)]);
    }
}
