<?php

namespace App\Repository;

use App\Entity\BankSyncCredential;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankSyncCredential>
 */
class BankSyncCredentialRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankSyncCredential::class);
    }

    public function findForUser(User $user): ?BankSyncCredential
    {
        return $this->findOneBy(['user' => $user]);
    }
}
