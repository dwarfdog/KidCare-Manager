<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankBalanceCheck;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankBalanceCheckRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Controle du solde: compare le solde affiche par la banque a une date au solde calcule par l'application.
 *
 * Quand les deux soldes sont egaux, toutes les operations realisees du compte jusqu'a cette date peuvent
 * etre verifiees d'un coup. Sinon, rien n'est verifie et l'ecart est explique autant que possible.
 */
final class BankBalanceCheckService
{
    public function __construct(
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankBalanceCheckRepository $checkRepository,
        private readonly BankTransactionManager $transactionManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Solde calcule d'un compte a une date: solde initial plus operations realisees jusqu'a cette date incluse. */
    public function balanceAt(BankAccount $account, \DateTimeInterface $date): float
    {
        return round($account->getInitialBalance() + $this->transactionRepository->sumRealForAccountUntil($account, $date), 2);
    }

    /**
     * Compare les soldes sans rien enregistrer.
     *
     * @return array{date: \DateTimeImmutable, bank: float, computed: float, gap: float, matched: bool, unverified: list<BankTransaction>, unverified_total: float, suspects: list<BankTransaction>}
     */
    public function compare(BankAccount $account, \DateTimeInterface $date, float $bankBalance): array
    {
        $date = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $computed = $this->balanceAt($account, $date);
        $gap = round($bankBalance - $computed, 2);
        $unverified = $this->transactionRepository->findUnverifiedForAccountUntil($account, $date);
        // Une operation non verifiee dont le montant vaut l'oppose de l'ecart l'explique a elle seule:
        // elle est dans l'application mais pas (encore) a la banque.
        $suspects = abs($gap) < 0.005 ? [] : array_values(array_filter(
            $unverified,
            static fn (BankTransaction $transaction): bool => abs($transaction->getAmount() + $gap) < 0.005,
        ));

        return [
            'date' => $date,
            'bank' => round($bankBalance, 2),
            'computed' => $computed,
            'gap' => $gap,
            'matched' => abs($gap) < 0.005,
            'unverified' => $unverified,
            'unverified_total' => round(array_sum(array_map(static fn (BankTransaction $transaction): float => $transaction->getAmount(), $unverified)), 2),
            'suspects' => $suspects,
        ];
    }

    /**
     * Enregistre le controle. Si les soldes sont egaux et que $verify est vrai, verifie toutes les
     * operations realisees du compte jusqu'a la date.
     *
     * @return array{check: BankBalanceCheck, comparison: array<string, mixed>, verified: int}
     */
    public function record(User $user, BankAccount $account, \DateTimeInterface $date, float $bankBalance, bool $verify): array
    {
        if ($account->isLoan()) {
            throw new \InvalidArgumentException('Un prêt n\'a pas de solde à contrôler : utilisez « Recaler » sur sa fiche.');
        }
        if (\DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('La date du contrôle ne peut pas être dans le futur.');
        }
        $comparison = $this->compare($account, $date, $bankBalance);
        $verified = 0;
        if ($verify && $comparison['matched']) {
            $verified = $this->transactionManager->verifyMany($user, $comparison['unverified']);
        }
        $check = (new BankBalanceCheck())
            ->setUser($user)
            ->setAccount($account)
            ->setCheckDate($comparison['date'])
            ->setBalances($comparison['bank'], $comparison['computed'])
            ->setVerifiedCount($verified);
        $this->entityManager->persist($check);

        return ['check' => $check, 'comparison' => $comparison, 'verified' => $verified];
    }

    /** @return list<BankBalanceCheck> */
    public function history(User $user, int $limit = 20): array
    {
        return $this->checkRepository->findRecentForUser($user, $limit);
    }
}
