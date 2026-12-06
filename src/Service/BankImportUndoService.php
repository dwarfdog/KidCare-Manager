<?php

namespace App\Service;

use App\Entity\BankImportBatch;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;

/**
 * Annulation d'un import: les operations restees telles qu'importees sont archivees; celles que
 * l'utilisateur a modifiees ou ventilees sont conservees. Les operations rapprochees avec une
 * operation deja connue ne sont pas touchees: elles existaient avant l'import.
 */
final class BankImportUndoService
{
    public function __construct(
        private readonly BankTransactionRepository $transactions,
        private readonly BankTransactionSplitRepository $splits,
        private readonly BankAuditLogger $audit,
    ) {
    }

    /** Empreinte de l'etat d'une operation, enregistree a l'import pour detecter une modification ulterieure. */
    public function fingerprint(BankTransaction $transaction): string
    {
        return hash('sha256', implode('|', [
            $transaction->getDate()->format('Y-m-d'),
            $transaction->getEncryptedLabel(),
            number_format($transaction->getAmount(), 2, '.', ''),
            $transaction->getCategory()?->getPublicId() ?? '',
            $transaction->getStatus(),
            $transaction->getAccount()?->getPublicId() ?? '',
        ]));
    }

    /** @return array{archived: int, protected: int} */
    public function undo(User $user, BankImportBatch $batch): array
    {
        $archived = 0;
        $protected = 0;
        foreach ($this->transactions->findForImportBatch($user, $batch) as $transaction) {
            if ($transaction->isArchived()) {
                continue;
            }
            $untouched = $transaction->getImportedStateHash() !== null
                && hash_equals($transaction->getImportedStateHash(), $this->fingerprint($transaction))
                && !$this->splits->hasSplits($transaction);
            if ($untouched) {
                $transaction->archive();
                ++$archived;
            } else {
                ++$protected;
            }
        }

        $batch->markUndone();
        $this->audit->record($user, 'bank.import.undo', 'bank_import_batch', $batch->getPublicId(), ['archived' => $archived, 'protected' => $protected]);

        return ['archived' => $archived, 'protected' => $protected];
    }
}
