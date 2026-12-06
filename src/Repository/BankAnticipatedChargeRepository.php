<?php

namespace App\Repository;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankAnticipatedCharge> */
class BankAnticipatedChargeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankAnticipatedCharge::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?BankAnticipatedCharge
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    /** @return list<BankAnticipatedCharge> */
    public function findActiveForUser(User $user): array
    {
        return $this->findBy(['user' => $user, 'isActive' => true], ['id' => 'ASC']);
    }

    /** @return list<BankAnticipatedCharge> */
    public function findStoppedForUser(User $user): array
    {
        return $this->findBy(['user' => $user, 'isActive' => false], ['stoppedAt' => 'DESC']);
    }

    /** @return list<BankAnticipatedCharge> */
    public function findActiveForAccount(User $user, BankAccount $account): array
    {
        return $this->findBy(['user' => $user, 'account' => $account, 'isActive' => true]);
    }
}
