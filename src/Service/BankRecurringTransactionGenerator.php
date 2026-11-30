<?php

namespace App\Service;

use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Cree les operations des recurrences.
 *
 * Une occurrence est identifiee par sa date theorique (BankTransaction::occurrenceDate), archives
 * comprises: deplacer ou archiver une occurrence ne la fait donc jamais recreer. La generation
 * reprend apres la derniere occurrence passee connue, pas a partir d'aujourd'hui: rien n'est perdu
 * si l'application n'est pas ouverte pendant longtemps.
 */
final class BankRecurringTransactionGenerator
{
    public const HORIZON = '+3 months';

    public function __construct(
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankEncryptionService $encryption,
        private readonly BankRecurringSchedule $schedule,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankTransferManager $transferManager,
    ) {
    }

    public function generateForUser(User $user, ?\DateTimeInterface $horizon = null): int
    {
        $known = $this->transactionRepository->occurrenceDatesByRule($user);
        $created = 0;
        foreach ($this->ruleRepository->findActiveForUser($user) as $rule) {
            $created += $this->generateForRule($user, $rule, $horizon, null, $known[$rule->getId()] ?? []);
        }

        return $created;
    }

    /**
     * @param \DateTimeInterface|null $catchUpFrom date a partir de laquelle rattraper les occurrences passees
     *                                             (creation d'une recurrence dont le debut est passe)
     * @param list<string>|null        $knownDates  dates d'occurrence deja connues de la regle, archives comprises
     */
    public function generateForRule(User $user, BankRecurringRule $rule, ?\DateTimeInterface $horizon = null, ?\DateTimeInterface $catchUpFrom = null, ?array $knownDates = null): int
    {
        if (!$rule->isActive() || $rule->getAccount() === null || $rule->getAccount()->isArchived()) {
            return 0;
        }

        $today = new \DateTimeImmutable('today');
        $horizon = $horizon !== null ? \DateTimeImmutable::createFromInterface($horizon)->setTime(0, 0) : $today->modify(self::HORIZON);
        $knownDates ??= $rule->getId() !== null ? $this->transactionRepository->occurrenceDatesForRule($rule) : [];

        $slots = [];
        $lastPast = null;
        foreach ($knownDates as $dateString) {
            $date = new \DateTimeImmutable($dateString);
            $slots[$this->schedule->slotKey($rule, $date)] = true;
            if ($date <= $today && ($lastPast === null || $date > $lastPast)) {
                $lastPast = $date;
            }
        }

        if ($catchUpFrom !== null) {
            $from = \DateTimeImmutable::createFromInterface($catchUpFrom)->setTime(0, 0);
        } else {
            $from = $lastPast !== null ? $lastPast->modify('+1 day') : $today;
        }

        $label = $this->encryption->decrypt($rule->getEncryptedLabel());
        $created = 0;
        foreach ($this->schedule->between($rule, $from, $horizon) as $date) {
            $slot = $this->schedule->slotKey($rule, $date);
            if (isset($slots[$slot])) {
                continue;
            }
            $slots[$slot] = true;

            $transaction = (new BankTransaction())
                ->setUser($user)
                ->setAccount($rule->getAccount())
                ->setCategory($rule->getCategory())
                ->setDate($date)
                ->setOccurrenceDate($date)
                ->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
                ->setSignedAmount($rule->getAmount())
                ->setStatus($date <= $today ? BankTransaction::STATUS_REAL : BankTransaction::STATUS_PLANNED)
                ->setSource(BankTransaction::SOURCE_RECURRING)
                ->setRecurringRule($rule)
                ->setMember($rule->getMember() ?? $rule->getAccount()->getDefaultMember());
            if ($rule->getAmount() > 0) {
                $transaction->setNature($rule->getCategory()?->resolveIncomeNature() ?? BankTransaction::NATURE_INCOME);
            }
            if ($rule->getTransferAccount() !== null) {
                $this->transferManager->pairGenerated($transaction, $rule->getTransferAccount());
            }

            $this->entityManager->persist($transaction);
            $this->auditLogger->record($user, 'bank.recurring.generate_transaction', 'bank_transaction', $transaction->getPublicId(), [
                'rule' => $rule->getPublicId(),
                'date' => $date->format('Y-m-d'),
            ]);
            ++$created;
        }

        return $created;
    }
}
