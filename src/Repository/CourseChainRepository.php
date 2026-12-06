<?php

namespace App\Repository;

use App\Entity\CourseChain;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CourseChain>
 */
class CourseChainRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseChain::class);
    }

    /** @return array<string, CourseChain> enseignes de l'utilisateur, par cle */
    public function mapForUser(User $user): array
    {
        $map = [];
        foreach ($this->findBy(['user' => $user], ['name' => 'ASC']) as $chain) {
            $map[$chain->getChainKey()] = $chain;
        }

        return $map;
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseChain
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
