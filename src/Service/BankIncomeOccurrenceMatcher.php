<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;

/**
 * Occurrence d'un revenu recurrent qu'une entree reelle peut remplacer, quel que soit son montant:
 * un salaire verse plus tot ou d'un autre montant ne cree pas de doublon, ni a l'import ni a la saisie.
 *
 * Remplacable: occurrence d'une recurrence d'entree (pas un virement), sur le meme compte, ni archivee, ni ventilee, ni
 * deja confirmee par la banque (ni importee, ni verifiee). Prevue: jusqu'a 10 jours d'ecart; deja passee en reelle
 * (automatiquement a sa date, ou manuellement): jusqu'a 4 jours, comme le rapprochement a l'import.
 */
final class BankIncomeOccurrenceMatcher
{
    public const PLANNED_WINDOW_DAYS = 10;
    public const REAL_WINDOW_DAYS = 4;

    public function __construct(
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankTransactionSplitRepository $splitRepository,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    public function isReplaceable(BankTransaction $transaction): bool
    {
        $rule = $transaction->getRecurringRule();

        return $rule !== null && $rule->isIncome() && !$rule->isTransfer() && $transaction->getLoanAccount() === null
            && $transaction->getAmount() > 0 && !$transaction->isArchived() && $transaction->getImportHash() === null && !$transaction->isVerified()
            && in_array($transaction->getStatus(), [BankTransaction::STATUS_PLANNED, BankTransaction::STATUS_REAL], true)
            && $this->splitRepository->findForTransaction($transaction) === [];
    }

    /**
     * Vrai quand une entree de ce compte, a cette date, peut remplacer l'occurrence. Une entree prevue ne remplace
     * qu'une occurrence encore prevue (c'est un deplacement).
     */
    public function fits(BankTransaction $occurrence, BankAccount $account, \DateTimeInterface $date, bool $plannedEntry): bool
    {
        if (!$this->isReplaceable($occurrence) || $occurrence->getAccount()?->getId() !== $account->getId()) {
            return false;
        }
        if ($plannedEntry && $occurrence->getStatus() !== BankTransaction::STATUS_PLANNED) {
            return false;
        }

        return self::gap($occurrence, $date) <= ($occurrence->isReal() ? self::REAL_WINDOW_DAYS : self::PLANNED_WINDOW_DAYS);
    }

    /**
     * L'occurrence remplacable la plus proche en date parmi $transactions.
     *
     * @param iterable<BankTransaction> $transactions
     * @param array<int, bool>          $taken        operations deja retenues (spl_object_id)
     */
    public function closest(iterable $transactions, BankAccount $account, \DateTimeInterface $date, bool $plannedEntry = false, array $taken = []): ?BankTransaction
    {
        $best = null;
        $bestGap = null;
        foreach ($transactions as $transaction) {
            if (isset($taken[spl_object_id($transaction)]) || !$this->fits($transaction, $account, $date, $plannedEntry)) {
                continue;
            }
            $gap = self::gap($transaction, $date);
            if ($bestGap === null || $gap < $bestGap) {
                $best = $transaction;
                $bestGap = $gap;
            }
        }

        return $best;
    }

    /**
     * Occurrences remplacables proches d'aujourd'hui, pour le formulaire de saisie (la case de remplacement de
     * l'occurrence).
     *
     * @return list<array{id: string, account: string, date: string, status: string, label: string, amount: float}>
     */
    public function formCandidates(User $user, \DateTimeImmutable $today): array
    {
        $candidates = [];
        foreach ($this->transactionRepository->findRecurringIncomeBetween($user, $today->modify('-45 days'), $today->modify('+120 days')) as $transaction) {
            if (!$this->isReplaceable($transaction) || $transaction->getAccount() === null || $transaction->getAccount()->isArchived()) {
                continue;
            }
            $candidates[] = [
                'id' => $transaction->getPublicId(),
                'account' => $transaction->getAccount()->getPublicId(),
                'date' => $transaction->getDate()->format('Y-m-d'),
                'status' => $transaction->getStatus(),
                'label' => $this->encryption->decrypt($transaction->getEncryptedLabel()),
                'amount' => $transaction->getAmount(),
            ];
        }

        return $candidates;
    }

    private static function gap(BankTransaction $transaction, \DateTimeInterface $date): int
    {
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);

        return abs((int) $day->diff(\DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0))->format('%r%a'));
    }
}
