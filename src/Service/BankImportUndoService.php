<?php

namespace App\Service;

use App\Entity\BankImportBatch;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAttachmentRepository;
use App\Repository\BankAuditLogRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseReceiptPaymentRepository;

/**
 * Annulation d'un import: les operations identiques a leur etat d'import sont archivees; celles modifiees ou ventilees
 * depuis, attribuees a une autre personne ou converties en virement interne, et celles liees a un ticket de courses,
 * une piece jointe ou une charge anticipee, sont conservees, comme celles verifiees manuellement apres l'import (la
 * verification posee par l'import lui-meme ne protege pas). L'operation miroir d'un virement n'est pas modifiee. Les
 * operations rapprochees avec une operation existante ne sont pas concernees.
 *
 * La ligne d'une operation archivee par l'annulation peut etre importee de nouveau (BankIncomingService). Celle d'une
 * operation conservee, ou archivee a la main, reste deja integree.
 */
final class BankImportUndoService
{
    public function __construct(
        private readonly BankTransactionRepository $transactions,
        private readonly BankTransactionSplitRepository $splits,
        private readonly BankAuditLogger $audit,
        private readonly CourseReceiptPaymentRepository $receiptPayments,
        private readonly BankAttachmentRepository $attachments,
        private readonly BankAuditLogRepository $auditLogs,
    ) {
    }

    /**
     * Vrai pour une operation archivee par l'annulation de son import.
     *
     * Un archivage manuel laisse une entree au journal (BankTransactionManager::archive). Celui d'un virement interne
     * archive aussi l'autre operation, sans entree pour elle; l'annulation n'archive jamais un virement.
     */
    public function isArchivedByUndo(BankTransaction $transaction): bool
    {
        return $transaction->isArchived()
            && $transaction->getImportBatch()?->isUndone() === true
            && !$transaction->isTransfer()
            && $transaction->getMirrorTransaction() === null
            && $this->auditLogs->count(['action' => 'bank.transaction.archive', 'entityType' => 'bank_transaction', 'entityPublicId' => $transaction->getPublicId()]) === 0;
    }

    /**
     * Libere la ligne d'une operation archivee par l'annulation, pour l'operation qui la remplace. L'ecriture est
     * immediate: Doctrine enregistre les creations avant les modifications, et une ligne n'a qu'une operation en base.
     */
    public function release(BankTransaction $transaction): void
    {
        $this->transactions->createQueryBuilder('t')
            ->update()->set('t.importHash', 'NULL')->where('t.id = :id')->setParameter('id', $transaction->getId())
            ->getQuery()->execute();
        $transaction->setImportHash(null);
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
            $transaction->getMember()?->getPublicId() ?? '',
        ]));
    }

    /** Vrai pour une verification posterieure a l'import: celle de l'import porte l'instant de creation du lot. */
    private function isVerifiedByHand(BankTransaction $transaction, BankImportBatch $batch): bool
    {
        $verifiedAt = $transaction->getVerifiedAt();

        return $verifiedAt !== null && $verifiedAt->format('Y-m-d H:i:s') !== $batch->getCreatedAt()->format('Y-m-d H:i:s');
    }

    /** @return array{archived: int, protected: int} protected: operations conservees */
    public function undo(User $user, BankImportBatch $batch): array
    {
        $archived = 0;
        $protected = 0;
        // Un ticket, une piece jointe, une charge anticipee ou un virement interne ne modifient pas l'empreinte: ces
        // liens se verifient a part.
        $carried = $this->receiptPayments->carriedAmounts($user);
        $attached = $this->attachments->countsByTransaction($user);
        foreach ($this->transactions->findForImportBatch($user, $batch) as $transaction) {
            if ($transaction->isArchived()) {
                continue;
            }
            $untouched = $transaction->getImportedStateHash() !== null
                && hash_equals($transaction->getImportedStateHash(), $this->fingerprint($transaction))
                && !isset($carried[(int) $transaction->getId()])
                && !isset($attached[(int) $transaction->getId()])
                && $transaction->getAnticipatedCharge() === null
                && !$transaction->isTransfer()
                && $transaction->getMirrorTransaction() === null
                && !$this->isVerifiedByHand($transaction, $batch)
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
