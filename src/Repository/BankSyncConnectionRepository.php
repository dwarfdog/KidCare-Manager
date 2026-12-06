<?php

namespace App\Repository;

use App\Entity\BankSyncConnection;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankSyncConnection>
 */
class BankSyncConnectionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankSyncConnection::class);
    }

    /** @return list<BankSyncConnection> */
    public function findForUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['id' => 'ASC']);
    }

    public function findOneForUser(User $user, string $publicId): ?BankSyncConnection
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    public function findOneByState(User $user, string $state): ?BankSyncConnection
    {
        return $state === '' ? null : $this->findOneBy(['user' => $user, 'state' => $state]);
    }
}
