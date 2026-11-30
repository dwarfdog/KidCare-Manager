<?php

namespace App\Repository;

use App\Entity\BankHouseholdMember;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankHouseholdMember>
 */
class BankHouseholdMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankHouseholdMember::class);
    }

    /** @return list<BankHouseholdMember> personnes actives, dans l'ordre de creation */
    public function findActiveForUser(User $user): array
    {
        return $this->findBy(['user' => $user, 'archivedAt' => null], ['id' => 'ASC']);
    }

    public function findOneForUser(User $user, string $publicId): ?BankHouseholdMember
    {
        return $publicId === '' ? null : $this->findOneBy(['user' => $user, 'publicId' => $publicId, 'archivedAt' => null]);
    }
}
