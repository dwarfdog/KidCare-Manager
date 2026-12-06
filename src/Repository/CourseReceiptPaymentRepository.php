<?php

namespace App\Repository;

use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseReceiptPayment> */
class CourseReceiptPaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseReceiptPayment::class);
    }

    /**
     * Paiements de tickets (non archives) que porte cette operation: plusieurs quand des tickets se la
     * partagent (deux commandes reglees en une seule fois).
     *
     * @return CourseReceiptPayment[]
     */
    /**
     * Ce que ces tickets ont regle hors Banque: la somme de leurs paiements qu'aucune operation de la Banque
     * ne porte (especes, titres-restaurant, bons d'achat, ou partie declaree « hors Banque »).
     *
     * @param CourseReceipt[] $receipts
     */
    public function sumOutsideBank(User $user, array $receipts): float
    {
        if ($receipts === []) {
            return 0.0;
        }

        return round((float) $this->createQueryBuilder('p')
            ->select('COALESCE(SUM(p.amount), 0)')
            ->andWhere('p.user = :user')
            ->andWhere('p.receipt IN (:receipts)')
            ->andWhere('p.bankTransaction IS NULL')
            ->setParameter('user', $user)
            ->setParameter('receipts', $receipts)
            ->getQuery()
            ->getSingleScalarResult(), 2);
    }

    public function findForTransaction(User $user, BankTransaction $transaction, ?CourseReceipt $except = null): array
    {
        if ($transaction->getId() === null) {
            return [];
        }
        $builder = $this->createQueryBuilder('p')
            ->innerJoin('p.receipt', 'r')->addSelect('r')
            ->andWhere('p.user = :user')
            ->andWhere('p.bankTransaction = :transaction')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('transaction', $transaction)
            ->orderBy('p.id', 'ASC');
        if ($except !== null && $except->getId() !== null) {
            $builder->andWhere('r != :except')->setParameter('except', $except);
        }

        return $builder->getQuery()->getResult();
    }

    /**
     * Montant deja porte par d'autres tickets sur chaque operation.
     *
     * @return array<int, float> montant par identifiant d'operation
     */
    public function carriedAmounts(User $user, ?CourseReceipt $except = null): array
    {
        $builder = $this->createQueryBuilder('p')
            ->select('IDENTITY(p.bankTransaction) AS id', 'SUM(p.amount) AS carried')
            ->innerJoin('p.receipt', 'r')
            ->andWhere('p.user = :user')
            ->andWhere('p.bankTransaction IS NOT NULL')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->groupBy('p.bankTransaction');
        if ($except !== null && $except->getId() !== null) {
            $builder->andWhere('r != :except')->setParameter('except', $except);
        }
        $carried = [];
        foreach ($builder->getQuery()->getArrayResult() as $row) {
            $carried[(int) $row['id']] = round((float) $row['carried'], 2);
        }

        return $carried;
    }
}
