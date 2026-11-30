<?php

namespace App\Repository;

use App\Entity\BankLoanStatement;
use App\Entity\BankAccount;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankLoanStatement>
 */
class BankLoanStatementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankLoanStatement::class);
    }

    /** @return list<BankLoanStatement> constats d'un pret, du plus ancien au plus recent */
    public function findForLoan(BankAccount $loan): array
    {
        return $this->findBy(['account' => $loan], ['statementDate' => 'ASC', 'id' => 'ASC']);
    }

    /** @return array<int, list<BankLoanStatement>> identifiant de pret => constats, du plus ancien au plus recent */
    public function findByLoan(User $user): array
    {
        $grouped = [];
        foreach ($this->findBy(['user' => $user], ['statementDate' => 'ASC', 'id' => 'ASC']) as $statement) {
            $grouped[(int) $statement->getAccount()?->getId()][] = $statement;
        }

        return $grouped;
    }

    public function findOneForLoanAt(BankAccount $loan, \DateTimeInterface $date): ?BankLoanStatement
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.account = :loan')->andWhere('s.statementDate = :date')
            ->setParameter('loan', $loan)->setParameter('date', $date->format('Y-m-d'))
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }
}
