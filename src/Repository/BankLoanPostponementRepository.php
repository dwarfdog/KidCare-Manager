<?php

namespace App\Repository;

use App\Entity\BankAccount;
use App\Entity\BankLoanPostponement;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankLoanPostponement>
 */
class BankLoanPostponementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankLoanPostponement::class);
    }

    /** @return list<BankLoanPostponement> reports d'un pret, du plus ancien au plus recent */
    public function findForLoan(BankAccount $loan): array
    {
        if ($loan->getId() === null) {
            return [];
        }

        return array_values($this->createQueryBuilder('p')
            ->andWhere('p.loan = :loan')
            ->setParameter('loan', $loan)
            ->orderBy('p.month', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Reports de tous les prets de l'utilisateur, par pret.
     *
     * @return array<int, list<BankLoanPostponement>> identifiant du pret => reports, du plus ancien au plus recent
     */
    public function findByLoan(User $user): array
    {
        $byLoan = [];
        foreach ($this->createQueryBuilder('p')->andWhere('p.user = :user')->setParameter('user', $user)->orderBy('p.month', 'ASC')->getQuery()->getResult() as $postponement) {
            $byLoan[(int) $postponement->getLoan()?->getId()][] = $postponement;
        }

        return $byLoan;
    }

    public function findOneForLoan(BankAccount $loan, string $publicId): ?BankLoanPostponement
    {
        return $this->findOneBy(['loan' => $loan, 'publicId' => $publicId]);
    }
}
