<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankLoanPostponementRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\CourseReceiptPaymentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tient a jour les echeances des prets: depenses portees par le compte debite, rattachees au pret.
 *
 * - Les echeances des trois prochains mois existent comme operations prevues.
 * - Une echeance prevue non modifiee manuellement suit le pret (mensualite, jour, compte, categorie);
 *   une echeance modifiee manuellement est conservee telle quelle.
 * - Une echeance est identifiee par son mois: la deplacer ou l'archiver ne la fait pas recreer.
 * - Un pret solde, incomplet ou cloture n'a plus d'echeance prevue.
 * - Un pret qui commence plus tard n'a pas d'echeance avant sa premiere echeance; pendant un differe partiel, le
 *   prelevement du differe est une echeance « (différé) »; un differe total n'en a pas.
 * - Un mois dont l'echeance est reportee en fin de pret n'a pas d'echeance.
 */
final class BankLoanScheduleGenerator
{
    public const HORIZON = '+3 months';

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankLoanCalculator $calculator,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankEncryptionService $encryption,
        private readonly BankAccountManager $accountManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly CourseReceiptPaymentRepository $receiptPayments,
        private readonly ?BankLoanPostponementRepository $postponementRepository = null,
    ) {
    }

    /** @return array{created: int, updated: int, removed: int} */
    public function synchronizeForUser(User $user): array
    {
        $installments = $this->transactionRepository->findInstallmentsByLoan($user);
        $occurrences = $this->transactionRepository->occurrenceDatesByLoan($user);
        $postponements = $this->postponementRepository?->findByLoan($user) ?? [];
        $summary = ['created' => 0, 'updated' => 0, 'removed' => 0];

        foreach ($this->accountRepository->findActiveForUser($user) as $loan) {
            if (!$loan->isLoan()) {
                continue;
            }
            $result = $this->synchronizeLoan($user, $loan, $installments[$loan->getId()] ?? [], $occurrences[$loan->getId()] ?? [], $postponements[$loan->getId()] ?? []);
            foreach ($result as $key => $value) {
                $summary[$key] += $value;
            }
        }

        return $summary;
    }

    /**
     * @param list<BankTransaction>|null $installments    echeances non archivees, de la plus ancienne a la plus recente
     * @param list<string>|null          $occurrenceDates dates d'occurrence connues, archives comprises
     * @param list<\App\Entity\BankLoanPostponement>|null $postponements echeances reportees en fin de pret
     *
     * @return array{created: int, updated: int, removed: int}
     */
    public function synchronizeLoan(User $user, BankAccount $loan, ?array $installments = null, ?array $occurrenceDates = null, ?array $postponements = null): array
    {
        $summary = ['created' => 0, 'updated' => 0, 'removed' => 0];
        if ($loan->getId() === null) {
            return $summary;
        }

        $today = new \DateTimeImmutable('today');
        $installments ??= array_values($this->transactionRepository->findInstallmentsForLoan($loan));
        $occurrenceDates ??= $this->transactionRepository->occurrenceDatesForLoan($loan);
        $postponements ??= $this->postponementRepository?->findForLoan($loan) ?? [];
        $postponedMonths = [];
        foreach ($postponements as $postponement) {
            $postponedMonths[$postponement->getMonth()] = true;
        }
        $label = $this->installmentLabel($loan);

        // Une echeance prevue dont la date est atteinte est une echeance payee: elle doit compter
        // dans le capital restant avant tout calcul.
        if (!$loan->isArchived()) {
            foreach ($installments as $installment) {
                if ($installment->getStatus() === BankTransaction::STATUS_PLANNED && \DateTimeImmutable::createFromInterface($installment->getDate())->setTime(0, 0) <= $today) {
                    $installment->setStatus(BankTransaction::STATUS_REAL);
                }
            }
        }

        $row = $this->calculator->describe($loan, $installments, $occurrenceDates, $today, $postponements);
        if ($loan->isArchived() || !$loan->isLoan() || $row['status'] !== BankLoanCalculator::STATUS_ACTIVE) {
            foreach ($row['planned'] as $planned) {
                $this->transactionManager->discardPlanned($planned);
                ++$summary['removed'];
            }

            return $summary;
        }

        // 1. Rattrapage: echeances tombees depuis la derniere connue (application non ouverte entre-temps).
        $missed = $this->missedDates($loan, $occurrenceDates, $today, $postponedMonths);
        if ($missed !== []) {
            foreach ($missed as $debit) {
                $installments[] = $this->createInstallment($user, $loan, $debit['date'], $debit['amount'], BankTransaction::STATUS_REAL, $this->labelFor($label, $debit['kind']));
                $occurrenceDates[] = $debit['date']->format('Y-m-d');
                ++$summary['created'];
            }
            usort($installments, static fn (BankTransaction $left, BankTransaction $right): int => [$left->getDate()->format('Y-m-d'), (int) $left->getId()] <=> [$right->getDate()->format('Y-m-d'), (int) $right->getId()]);
            $row = $this->calculator->describe($loan, $installments, $occurrenceDates, $today, $postponements);
            if ($row['status'] !== BankLoanCalculator::STATUS_ACTIVE) {
                foreach ($row['planned'] as $planned) {
                    $this->transactionManager->discardPlanned($planned);
                    ++$summary['removed'];
                }

                return $summary;
            }
        }

        // 2. Echeances prevues jusqu'a l'horizon.
        $horizon = $today->modify(self::HORIZON);
        $kept = [];
        foreach ($row['schedule'] as $item) {
            $transaction = $item['transaction'];
            if ($transaction === null) {
                if ($item['date'] > $horizon) {
                    break;
                }
                // Differe total (rien a prelever) ou mois deja traite: pas d'operation.
                if ($item['occupied'] || $item['payment'] <= 0.005) {
                    continue;
                }
                $this->createInstallment($user, $loan, $item['date'], $item['payment'], BankTransaction::STATUS_PLANNED, $this->labelFor($label, $item['kind']));
                ++$summary['created'];
                continue;
            }

            $kept[spl_object_id($transaction)] = true;
            if (!$transaction->isManuallyEdited() && $this->alignInstallment($transaction, $loan, $item, $this->labelFor($label, $item['kind']))) {
                ++$summary['updated'];
            }
        }

        // 3. Previsions sans objet: au-dela du remboursement ou de la date de fin.
        foreach ($row['planned'] as $planned) {
            if (!isset($kept[spl_object_id($planned)])) {
                $this->transactionManager->discardPlanned($planned);
                ++$summary['removed'];
            }
        }

        return $summary;
    }

    public function installmentLabel(BankAccount $loan): string
    {
        $name = $this->accountManager->displayName($loan);

        return 'Échéance prêt' . ($name !== '' ? ' ' . $name : '');
    }

    /** Libelle d'un prelevement de differe: celui des echeances, suivi de « (différé) ». */
    public function labelFor(string $label, string $kind): string
    {
        return $kind === BankLoanCalculator::KIND_DEFERRAL ? $label . ' (différé)' : $label;
    }

    /**
     * Prelevements passes qui n'ont jamais ete generes: echeances de capital et prelevements de differe.
     *
     * @param list<string>        $occurrenceDates
     * @param array<string, bool> $postponedMonths mois (Y-m) dont l'echeance est reportee en fin de pret
     *
     * @return list<array{date: \DateTimeImmutable, amount: float, kind: string}>
     */
    private function missedDates(BankAccount $loan, array $occurrenceDates, \DateTimeImmutable $today, array $postponedMonths = []): array
    {
        $occupied = $postponedMonths;
        $lastPast = null;
        foreach ($occurrenceDates as $dateString) {
            $occupied[substr($dateString, 0, 7)] = true;
            $date = new \DateTimeImmutable($dateString);
            if ($date <= $today && ($lastPast === null || $date > $lastPast)) {
                $lastPast = $date;
            }
        }

        $floor = $loan->getLoanReferenceDate();
        if ($lastPast !== null && ($floor === null || $lastPast > $floor)) {
            $floor = $lastPast;
        }
        if ($floor === null) {
            return [];
        }
        $endDate = $loan->getLoanEndDate() !== null ? \DateTimeImmutable::createFromInterface($loan->getLoanEndDate())->setTime(0, 0) : null;

        $missed = [];
        $month = $floor->modify('first day of this month');
        for ($guard = 0; $guard < 240 && $month <= $today; ++$guard, $month = $month->modify('+1 month')) {
            $date = BankLoanCalculator::paymentDate($month, (int) $loan->getLoanPaymentDay());
            if ($date <= $floor || $date > $today || isset($occupied[$month->format('Y-m')]) || ($endDate !== null && $date > $endDate)) {
                continue;
            }
            $debit = BankLoanCalculator::expectedDebit($loan, $date);
            if ($debit === null || $debit['amount'] <= 0.005) {
                continue;
            }
            $missed[] = ['date' => $date] + $debit;
        }

        return $missed;
    }

    private function createInstallment(User $user, BankAccount $loan, \DateTimeImmutable $date, float $amount, string $status, string $label): BankTransaction
    {
        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setAccount($loan->getLoanDebitAccount())
            ->setDate($date)
            ->setOccurrenceDate($date)
            ->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
            ->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE)
            ->setStatus($status)
            ->setSource(BankTransaction::SOURCE_LOAN)
            ->setLoanAccount($loan)
            ->setCategory($loan->getLoanCategory())
            ->setMember($loan->getOwnerMember() ?? $loan->getLoanDebitAccount()?->getDefaultMember());

        $this->entityManager->persist($transaction);
        $this->auditLogger->record($user, 'bank.loan.generate_installment', 'bank_transaction', $transaction->getPublicId(), [
            'loan' => $loan->getPublicId(),
            'date' => $date->format('Y-m-d'),
            'amount' => round($amount, 2),
        ]);

        return $transaction;
    }

    /**
     * Aligne une echeance prevue non retouchee sur le pret.
     *
     * @param array{date: \DateTimeImmutable, occurrence: \DateTimeImmutable, payment: float} $item
     */
    private function alignInstallment(BankTransaction $transaction, BankAccount $loan, array $item, string $label): bool
    {
        $changed = false;
        if ($transaction->getDate()->format('Y-m-d') !== $item['date']->format('Y-m-d')) {
            $transaction->setDate($item['date']);
            $changed = true;
        }
        if ($transaction->getOccurrenceDate()?->format('Y-m-d') !== $item['occurrence']->format('Y-m-d')) {
            $transaction->setOccurrenceDate($item['occurrence']);
            $changed = true;
        }
        // Une echeance qui paie des tickets ne descend pas sous leur montant: elle garde alors le sien.
        $user = $loan->getUser();
        if (abs($transaction->getAbsoluteAmount() - $item['payment']) > 0.005 && ($user === null || $this->receiptPayments->loweringRefusal($user, $transaction, $item['payment']) === null)) {
            $transaction->setSignedAmount($item['payment'], BankTransaction::TYPE_EXPENSE);
            $changed = true;
        }
        if ($transaction->getAccount() !== $loan->getLoanDebitAccount()) {
            $transaction->setAccount($loan->getLoanDebitAccount());
            $changed = true;
        }
        if ($transaction->getCategory() !== $loan->getLoanCategory()) {
            $transaction->setCategory($loan->getLoanCategory());
            $changed = true;
        }
        if ($this->encryption->decrypt($transaction->getEncryptedLabel()) !== $label) {
            $transaction->setEncryptedLabel($this->encryption->encrypt($label) ?? '');
            $changed = true;
        }

        return $changed;
    }
}
