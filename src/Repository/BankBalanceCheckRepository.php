<?php

namespace App\Repository;

use App\Entity\BankBalanceCheck;
use App\Entity\BankAccount;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankBalanceCheck>
 */
class BankBalanceCheckRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankBalanceCheck::class);
    }

    /** @return list<BankBalanceCheck> controles les plus recents en premier */
    public function findRecentForUser(User $user, int $limit = 20): array
    {
        return $this->findBy(['user' => $user], ['checkDate' => 'DESC', 'id' => 'DESC'], $limit);
    }

    public function findLastForAccount(BankAccount $account): ?BankBalanceCheck
    {
        return $this->findOneBy(['account' => $account], ['checkDate' => 'DESC', 'id' => 'DESC']);
    }
}
