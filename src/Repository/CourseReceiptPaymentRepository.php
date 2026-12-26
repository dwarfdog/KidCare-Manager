<?php

namespace App\Repository;

use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use App\Service\FrenchNumber;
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
     * Ce que ces tickets ont regle hors Banque: la somme de leurs paiements qu'aucune operation en service de la
     * Banque ne porte (especes, titres-restaurant, bons d'achat, partie declaree « hors Banque », ou operation
     * archivee depuis: elle ne compte plus dans la Banque).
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
            ->leftJoin('p.bankTransaction', 't')
            ->andWhere('p.bankTransaction IS NULL OR t.archivedAt IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('receipts', $receipts)
            ->getQuery()
            ->getSingleScalarResult(), 2);
    }

    /**
     * Refus d'un changement d'une operation qui paie des tickets, avec ces tickets et la marche a suivre; null si elle
     * n'en paie aucun.
     */
    public function refusal(User $user, BankTransaction $transaction, string $what): ?string
    {
        $receipts = [];
        foreach ($this->findForTransaction($user, $transaction) as $payment) {
            $receipts[] = sprintf('le ticket du %s (%s payés par cette opération)', $payment->getReceipt()?->getPurchaseDate()?->format('d/m/Y') ?? 'jour inconnu', FrenchNumber::money($payment->getAmount()));
        }

        return $receipts === [] ? null : sprintf(
            'L\'opération du %s (%s) %s : elle paie %s. Détachez d\'abord %s de cette opération (Courses, « Tickets », « Corriger ce ticket »).',
            $transaction->getDate()->format('d/m/Y'),
            FrenchNumber::money($transaction->getAbsoluteAmount()),
            $what,
            implode(' et ', $receipts),
            count($receipts) > 1 ? 'ces tickets' : 'ce ticket',
        );
    }

    /**
     * Refus de baisser le montant d'une operation sous celui des tickets qu'elle paie, avec ces tickets et la marche a
     * suivre; null si le nouveau montant les couvre, ou s'il ne baisse pas.
     */
    public function loweringRefusal(User $user, BankTransaction $transaction, float $amount): ?string
    {
        if ($amount > $transaction->getAbsoluteAmount() - 0.005) {
            return null;
        }
        $payments = $this->findForTransaction($user, $transaction);
        $carried = self::sum($payments);
        if ($payments === [] || $amount > $carried - 0.005) {
            return null;
        }
        $euros = static fn (float $value): string => FrenchNumber::money($value);
        $receipts = array_map(static fn (CourseReceiptPayment $payment): string => sprintf('le ticket du %s (%s payés par cette opération)', $payment->getReceipt()?->getPurchaseDate()?->format('d/m/Y') ?? 'jour inconnu', $euros($payment->getAmount())), $payments);
        $many = count(array_unique(array_map(static fn (CourseReceiptPayment $payment): ?int => $payment->getReceipt()?->getId(), $payments))) > 1;

        return sprintf(
            'Le montant de l\'opération du %s ne peut pas passer de %s à %s : elle paie %s%s. Corrigez ou détachez d\'abord %s (Courses, « Tickets », « Corriger ce ticket »).',
            $transaction->getDate()->format('d/m/Y'),
            $euros($transaction->getAbsoluteAmount()),
            $euros($amount),
            implode(' et ', $receipts),
            count($payments) > 1 ? sprintf(', soit %s en tout', $euros($carried)) : '',
            $many ? 'ces tickets' : 'ce ticket',
        );
    }

    /** Total des paiements de tickets (non archives) rattaches a cette operation. */
    public function carriedBy(User $user, BankTransaction $transaction): float
    {
        return self::sum($this->findForTransaction($user, $transaction));
    }

    /** @param CourseReceiptPayment[] $payments */
    private static function sum(array $payments): float
    {
        return round(array_sum(array_map(static fn (CourseReceiptPayment $payment): float => $payment->getAmount(), $payments)), 2);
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
}
