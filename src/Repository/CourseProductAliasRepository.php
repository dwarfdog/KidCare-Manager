<?php

namespace App\Repository;

use App\Entity\CourseProductAlias;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\Course\CourseTextKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseProductAlias> */
class CourseProductAliasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly CourseTextKey $keys)
    {
        parent::__construct($registry, CourseProductAlias::class);
    }

    public function findOneForUserStoreAndLabel(User $user, CourseStore $store, string $normalizedLabel): ?CourseProductAlias
    {
        return $this->findOneBy(['user' => $user, 'store' => $store, 'textKey' => $this->keys->of((int) $user->getId(), CourseTextKey::PRODUCT_ALIAS, $normalizedLabel)]);
    }
}
