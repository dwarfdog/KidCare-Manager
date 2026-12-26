<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;

/**
 * Transforme des depenses ou des entrees "d'epargne" deja saisies en virements internes vers un livret:
 * l'argent mis de cote cesse de compter comme une depense, et le livret a un solde.
 */
final class BankSavingsConverter
{
    public function __construct(
        private readonly BankTransferManager $transferManager,
        private readonly BankAuditLogger $auditLogger,
    ) {
    }

    /**
     * @param iterable<BankTransaction> $transactions
     * @param bool                      $keepBalance  vrai si le solde initial du livret tient deja compte de ces mouvements:
     *                                                il est alors corrige pour que le solde actuel du livret ne change pas
     * @param bool                      $updateRules  vrai pour que les recurrences concernees versent sur le livret
     *
     * @return array{converted: int, skipped: int, net: float, rules: int, reasons: list<string>} reasons: motifs des operations ignorees
     */
    public function convert(User $user, iterable $transactions, BankAccount $savings, bool $keepBalance, bool $updateRules): array
    {
        if ($savings->isLoan() || $savings->isArchived()) {
            throw new \InvalidArgumentException('Choisissez un compte actif qui ne soit pas un prêt.');
        }
        $converted = 0;
        $skipped = 0;
        $net = 0.0;
        $rules = [];
        $reasons = [];
        foreach ($transactions as $transaction) {
            try {
                $mirror = $this->transferManager->convertToTransfer($user, $transaction, $savings);
            } catch (\InvalidArgumentException $exception) {
                ++$skipped;
                $reasons[$exception->getMessage()] = true;
                continue;
            }
            ++$converted;
            if ($mirror->isReal()) {
                $net += $mirror->getAmount();
            }
            $rule = $transaction->getRecurringRule();
            if ($updateRules && $rule !== null && $rule->getAmount() < 0 && $rule->getTransferAccount() === null) {
                $rule->setTransferAccount($savings);
                $rules[$rule->getPublicId()] = true;
            }
        }
        $net = round($net, 2);
        if ($keepBalance && abs($net) >= 0.005) {
            $savings->setInitialBalance(round($savings->getInitialBalance() - $net, 2));
        }
        if ($converted > 0) {
            $this->auditLogger->record($user, 'bank.savings.convert', 'bank_account', $savings->getPublicId(), [
                'converted' => $converted,
                'net' => $net,
                'keep_balance' => $keepBalance,
                'rules' => count($rules),
            ]);
        }

        return ['converted' => $converted, 'skipped' => $skipped, 'net' => $net, 'rules' => count($rules), 'reasons' => array_keys($reasons)];
    }
}
