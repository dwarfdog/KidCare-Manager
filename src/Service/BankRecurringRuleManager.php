<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creation, modification et desactivation des recurrences, avec leurs occurrences.
 */
final class BankRecurringRuleManager
{
    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly BankRecurringTransactionGenerator $generator,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
    ) {
    }

    /**
     * Cree une recurrence et genere tout de suite ses occurrences.
     *
     * @param array<string, mixed> $data       donnees du formulaire
     * @param bool                 $catchUp    creer aussi les occurrences passees quand le debut est anterieur a aujourd'hui
     *
     * @return array{rule: BankRecurringRule, created: int}
     */
    public function create(User $user, array $data, bool $catchUp): array
    {
        $rule = (new BankRecurringRule())->setUser($user);
        $this->apply($rule, $data);
        $this->entityManager->persist($rule);
        $this->entityManager->flush();

        $created = $this->generator->generateForRule($user, $rule, null, $catchUp ? $rule->getStartDate() : null, []);
        $this->auditLogger->record($user, 'bank.recurring.create', 'bank_recurring_rule', $rule->getPublicId(), ['created' => $created, 'catch_up' => $catchUp]);
        $this->entityManager->flush();

        return ['rule' => $rule, 'created' => $created];
    }

    /**
     * Modifie une recurrence. Les occurrences prevues non modifiees manuellement sont remplacees par celles de la
     * nouvelle regle; celles modifiees manuellement sont conservees; le passe n'est jamais modifie.
     *
     * @param array<string, mixed> $data
     *
     * @return array{replaced: int, kept: int, created: int}
     */
    public function update(User $user, BankRecurringRule $rule, array $data): array
    {
        $this->apply($rule, $data);

        $kept = 0;
        foreach ($this->transactionRepository->findPlannedForRule($rule) as $planned) {
            if ($planned->isManuallyEdited()) {
                ++$kept;
            }
        }
        $replaced = $this->transactionManager->discardPlannedForRule($user, $rule, true);
        $this->entityManager->flush();

        $created = $this->generator->generateForRule($user, $rule);
        $this->auditLogger->record($user, 'bank.recurring.update', 'bank_recurring_rule', $rule->getPublicId(), ['replaced' => $replaced, 'kept' => $kept, 'created' => $created]);
        $this->entityManager->flush();

        return ['replaced' => $replaced, 'kept' => $kept, 'created' => $created];
    }

    /** Desactive une recurrence et retire ses occurrences prevues. Le passe est conserve. */
    public function deactivate(User $user, BankRecurringRule $rule): int
    {
        $rule->setActive(false);
        $removed = $this->transactionManager->discardPlannedForRule($user, $rule);
        $this->auditLogger->record($user, 'bank.recurring.deactivate', 'bank_recurring_rule', $rule->getPublicId(), ['removed' => $removed]);

        return $removed;
    }

    /** Desactive toutes les recurrences actives portees par un compte (archivage du compte). */
    public function deactivateForAccount(User $user, BankAccount $account): int
    {
        $count = 0;
        foreach ($this->ruleRepository->findFilteredForUser($user, ['account' => $account, 'active' => true]) as $rule) {
            $this->deactivate($user, $rule);
            ++$count;
        }

        return $count;
    }

    public function label(BankRecurringRule $rule): string
    {
        return $this->encryption->decrypt($rule->getEncryptedLabel());
    }

    /** @param array<string, mixed> $data */
    private function apply(BankRecurringRule $rule, array $data): void
    {
        $account = $data['account'] ?? null;
        if (!$account instanceof BankAccount || $account->isLoan()) {
            throw new \InvalidArgumentException('Une récurrence ne peut pas être portée par un compte de prêt.');
        }

        $isExpense = ($data['type'] ?? BankTransaction::TYPE_EXPENSE) === BankTransaction::TYPE_EXPENSE;
        $amount = $isExpense ? -abs((float) $data['amount']) : abs((float) $data['amount']);
        $frequency = (string) $data['frequency'];

        $rule
            ->setAccount($account)
            ->setCategory($data['category'] ?? null)
            ->setEncryptedLabel($this->encryption->encrypt(trim((string) $data['label'])) ?? '')
            ->setSignedAmount($amount)
            ->setFrequency($frequency)
            ->setMember($data['member'] ?? null)
            ->setTransferAccount($isExpense ? ($data['transferAccount'] ?? null) : null)
            ->setStartDate($data['startDate'])
            ->setEndDate($data['endDate'] ?? null)
            ->setSalaryReference((bool) ($data['isSalaryReference'] ?? false) && $amount >= 0)
            ->setPeriodAttachment($amount >= 0 ? (string) ($data['periodAttachment'] ?? BankRecurringRule::ATTACHMENT_CURRENT) : BankRecurringRule::ATTACHMENT_CURRENT);
    }
}
