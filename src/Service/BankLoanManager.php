<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\User;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Actions propres aux prets: recaler le capital, cloturer, supprimer.
 */
final class BankLoanManager
{
    public function __construct(
        private readonly BankLoanCalculator $calculator,
        private readonly BankLoanScheduleGenerator $scheduleGenerator,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankLoanStatementBook $statementBook,
        private readonly BankAccountManager $accountManager,
    ) {
    }

    /**
     * Enregistre le capital restant du constate sur un releve. Les echeances realisees apres la
     * date du constat continueront d'etre deduites; celles d'avant sont deja comprises dans le montant.
     */
    public function recalibrate(User $user, BankAccount $loan, float $capital, \DateTimeInterface $date): void
    {
        $this->assertLoan($loan);
        if ($capital < 0) {
            throw new \InvalidArgumentException('Le capital restant dû ne peut pas être négatif.');
        }
        $date = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        if ($date > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('La date du relevé ne peut pas être dans le futur.');
        }

        $previous = $this->calculator->describe($loan)['remaining'];
        $loan->setLoanReferenceCapital($capital)->setLoanReferenceDate($date);
        $this->statementBook->recordReference($user, $loan);
        $this->auditLogger->record($user, 'bank.loan.recalibrate', 'bank_account', $loan->getPublicId(), [
            'previous' => $previous,
            'capital' => round($capital, 2),
            'date' => $date->format('Y-m-d'),
        ]);
        $this->scheduleGenerator->synchronizeLoan($user, $loan);
    }

    /**
     * Cloture un pret: il est archive, ses echeances prevues sont retirees, ses echeances realisees
     * restent. Le capital restant au jour de la cloture est fige pour memoire.
     */
    public function close(User $user, BankAccount $loan): void
    {
        $this->assertLoan($loan);
        $row = $this->calculator->describe($loan);
        if ($row['remaining'] !== null) {
            $loan->setLoanReferenceCapital($row['remaining'])->setLoanReferenceDate(new \DateTimeImmutable('today'));
        }
        foreach ($row['planned'] as $planned) {
            $this->transactionManager->discardPlanned($planned);
        }
        $loan->archive();
        $this->auditLogger->record($user, 'bank.loan.close', 'bank_account', $loan->getPublicId(), [
            'remaining' => $row['remaining'],
            'realized_installments' => $row['realized_count'],
        ]);
    }

    /**
     * Ce que la suppression d'un pret effacera, pour l'annoncer avant confirmation.
     *
     * @return array{installments: int, realized: int, realized_total: float, by_account: array<string, float>}
     */
    public function deletionImpact(BankAccount $loan): array
    {
        $impact = ['installments' => 0, 'realized' => 0, 'realized_total' => 0.0, 'by_account' => []];
        foreach ($this->transactionRepository->findEverythingForLoan($loan) as $installment) {
            ++$impact['installments'];
            if ($installment->isReal() && !$installment->isArchived()) {
                ++$impact['realized'];
                $impact['realized_total'] += $installment->getAbsoluteAmount();
                $accountId = (string) $installment->getAccount()?->getPublicId();
                $impact['by_account'][$accountId] = round(($impact['by_account'][$accountId] ?? 0.0) + $installment->getAbsoluteAmount(), 2);
            }
        }
        $impact['realized_total'] = round($impact['realized_total'], 2);

        return $impact;
    }

    /**
     * Supprime definitivement un pret et toutes ses echeances, realisees comprises: le solde du
     * compte debite remonte du total des echeances realisees. Le journal d'audit est conserve.
     */
    public function delete(User $user, BankAccount $loan): void
    {
        $this->assertLoan($loan);
        if ($this->transactionRepository->countForAccount($loan) > 0 || $this->ruleRepository->findFilteredForUser($user, ['account' => $loan]) !== []) {
            throw new \InvalidArgumentException('Ce prêt porte directement des opérations ou des récurrences : déplacez-les sur un autre compte avant de le supprimer.');
        }

        $impact = $this->deletionImpact($loan);
        if ($loan->getId() !== null) {
            // Reports d'echeances en fin de pret: retires avec le pret (cles etrangeres non appliquees par SQLite).
            $this->entityManager->getConnection()->executeStatement('DELETE FROM bank_loan_postponement WHERE loan_id = ?', [$loan->getId()]);
        }
        $installments = $this->transactionRepository->findEverythingForLoan($loan);
        $ids = array_values(array_filter(array_map(static fn ($installment): ?int => $installment->getId(), $installments)));
        if ($ids !== []) {
            // Les cles etrangeres ne sont pas appliquees par SQLite ici: tout est retire explicitement.
            $connection = $this->entityManager->getConnection();
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $connection->executeStatement('DELETE FROM bank_transaction_split WHERE transaction_id IN (' . $placeholders . ')', $ids);
            $connection->executeStatement('DELETE FROM bank_attachment WHERE transaction_id IN (' . $placeholders . ')', $ids);
            $connection->executeStatement('UPDATE course_receipt_payment SET bank_transaction_id = NULL WHERE bank_transaction_id IN (' . $placeholders . ')', $ids);
            $connection->executeStatement('UPDATE bank_transaction SET mirror_transaction_id = NULL WHERE mirror_transaction_id IN (' . $placeholders . ')', $ids);
        }
        foreach ($installments as $installment) {
            $this->entityManager->remove($installment);
        }

        $this->auditLogger->record($user, 'bank.loan.delete', 'bank_account', $loan->getPublicId(), [
            'installments' => $impact['installments'],
            'realized' => $impact['realized'],
            'realized_total' => $impact['realized_total'],
            'by_account' => $impact['by_account'],
        ]);
        $this->entityManager->remove($loan);
    }

    private function assertLoan(BankAccount $loan): void
    {
        if (!$loan->isLoan()) {
            throw new \InvalidArgumentException('Ce compte n\'est pas un prêt.');
        }
    }

    /**
     * Ajoute un constat de capital a l'historique du pret. Un constat plus recent que le constat de
     * reference devient la nouvelle reference (c'est un recalage); un constat plus ancien enrichit
     * seulement l'historique, pour la courbe du capital et l'estimation du taux.
     *
     * @return bool vrai si le constat est devenu la reference du pret
     */
    public function addStatement(User $user, BankAccount $loan, float $capital, \DateTimeInterface $date): bool
    {
        $this->assertLoan($loan);
        if ($capital < 0) {
            throw new \InvalidArgumentException('Le capital restant dû ne peut pas être négatif.');
        }
        $date = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        if ($date > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('La date du relevé ne peut pas être dans le futur.');
        }
        $reference = $loan->getLoanReferenceDate();
        if ($reference === null || $date >= $reference) {
            $this->recalibrate($user, $loan, $capital, $date);

            return true;
        }
        $this->statementBook->record($user, $loan, $date, $capital);
        $this->auditLogger->record($user, 'bank.loan.statement', 'bank_account', $loan->getPublicId(), ['capital' => round($capital, 2), 'date' => $date->format('Y-m-d')]);

        return false;
    }

    /**
     * Enregistre en une fois le taux, l'assurance et la date de fin de plusieurs prets, puis resynchronise
     * leurs echeanciers. Une valeur vide efface le reglage correspondant.
     *
     * @param iterable<BankAccount>                                                   $loans
     * @param array<string, array{rate?: mixed, insurance?: mixed, end_date?: mixed}> $values identifiant public du pret => valeurs saisies
     *
     * @return int nombre de prets modifies
     */
    public function updateTerms(User $user, iterable $loans, array $values): int
    {
        $changed = 0;
        foreach ($loans as $loan) {
            $row = $values[$loan->getPublicId()] ?? null;
            if (!is_array($row) || !$loan->isLoan()) {
                continue;
            }
            $number = static function (mixed $value): ?float {
                $value = str_replace([' ', ','], ['', '.'], trim((string) $value));

                return $value !== '' && is_numeric($value) ? (float) $value : null;
            };
            $rate = $number($row['rate'] ?? '');
            $insurance = $number($row['insurance'] ?? '');
            $endDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($row['end_date'] ?? '')) ?: null;
            if ($rate !== null && ($rate < 0 || $rate > 30)) {
                throw new \InvalidArgumentException('Un taux annuel se situe entre 0 et 30 %.');
            }
            if ($insurance !== null && $insurance < 0) {
                throw new \InvalidArgumentException('L\'assurance ne peut pas être négative.');
            }
            if ($rate === null && $loan->hasLoanDeferral() && !$loan->isLoanDeferralInterestPaid()) {
                // Meme regle que le formulaire du pret: sans taux, les interets ajoutes au capital pendant le differe
                // disparaitraient, et le capital restant du baisserait d'autant.
                throw new \InvalidArgumentException(sprintf('« %s » : les intérêts non payés pendant le différé s\'ajoutent au capital, le taux annuel ne peut pas être vidé (0 pour un prêt sans intérêts).', $this->accountManager->displayName($loan)));
            }
            $before = [$loan->getLoanAnnualRate(), $loan->getLoanInsuranceMonthly(), $loan->getLoanEndDate()?->format('Y-m-d')];
            $loan->setLoanAnnualRate($rate)->setLoanInsuranceMonthly($insurance)->setLoanEndDate($endDate);
            if ($before !== [$loan->getLoanAnnualRate(), $loan->getLoanInsuranceMonthly(), $loan->getLoanEndDate()?->format('Y-m-d')]) {
                $this->scheduleGenerator->synchronizeLoan($user, $loan);
                $this->auditLogger->record($user, 'bank.loan.terms', 'bank_account', $loan->getPublicId());
                ++$changed;
            }
        }

        return $changed;
    }
}
