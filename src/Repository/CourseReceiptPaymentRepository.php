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

    /** Paiement de ticket (non archive) qui porte cette operation de la Banque. */
    public function findOneForTransaction(User $user, BankTransaction $transaction): ?CourseReceiptPayment
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.receipt', 'r')
            ->andWhere('p.user = :user')
            ->andWhere('p.bankTransaction = :transaction')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('transaction', $transaction)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Paiements de tickets (non archives) que porte cette operation: plusieurs quand des tickets se la
     * partagent (deux commandes reglees en une seule fois).
     *
     * @return CourseReceiptPayment[]
     */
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

    /**
     * Identifiants des operations deja portees par un ticket, pour ne pas les proposer a un autre.
     *
     * @return int[]
     */
    public function findLinkedTransactionIds(User $user, ?CourseReceipt $except = null): array
    {
        $builder = $this->createQueryBuilder('p')
            ->select('IDENTITY(p.bankTransaction) AS id')
            ->innerJoin('p.receipt', 'r')
            ->andWhere('p.user = :user')
            ->andWhere('p.bankTransaction IS NOT NULL')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user);
        if ($except !== null && $except->getId() !== null) {
            $builder->andWhere('r != :except')->setParameter('except', $except);
        }

        return array_map(static fn (array $row): int => (int) $row['id'], $builder->getQuery()->getArrayResult());
    }

    /**
     * Tickets portes par des operations, pour montrer le lien depuis la Banque.
     *
     * @param int[] $transactionIds
     * @return array<int, CourseReceipt> ticket par identifiant d'operation
     */
    public function receiptsByTransactionIds(User $user, array $transactionIds): array
    {
        if ($transactionIds === []) {
            return [];
        }
        $payments = $this->createQueryBuilder('p')
            ->innerJoin('p.receipt', 'r')->addSelect('r')
            ->andWhere('p.user = :user')
            ->andWhere('IDENTITY(p.bankTransaction) IN (:ids)')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('ids', $transactionIds)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($payments as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && $transaction->getId() !== null && $payment->getReceipt() !== null) {
                $map[$transaction->getId()] = $payment->getReceipt();
            }
        }

        return $map;
    }
}
