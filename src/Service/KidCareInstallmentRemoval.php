<?php

namespace App\Service;

use App\Entity\BankAttachment;
use App\Entity\BankTransaction;
use App\Entity\CourseReceiptPayment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Repository\BankAttachmentRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\Course\CourseBankBridge;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Retrait d'un versement de garde avec ses operations de la Banque (la sienne et, pour un virement interne, son
 * miroir): leurs pieces jointes sont supprimees, les tickets de courses qu'elles reglent sont conserves et detaches.
 * Une operation verifiee interdit le retrait. Un miroir, une operation reconnue dans un releve, une piece jointe ou un
 * ticket exige la confirmation rendue par confirmation().
 */
final class KidCareInstallmentRemoval
{
    public function __construct(
        private readonly KidCareBankBridge $bridge,
        private readonly KidCarePaymentLedger $ledger,
        private readonly CourseBankBridge $courseBridge,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankAttachmentRepository $attachments,
        private readonly CourseReceiptPaymentRepository $receiptPayments,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<BankTransaction> operations supprimees avec le versement */
    public function transactions(MonthlyPaymentInstallment $installment): array
    {
        return $this->bridge->installmentTransactions($installment);
    }

    /** Vrai si l'operation ou son miroir est verifie: le retrait est refuse. */
    public function isLocked(MonthlyPaymentInstallment $installment): bool
    {
        $transaction = $installment->getBankTransaction();

        return $transaction !== null && $this->transactionManager->isLocked($transaction);
    }

    /** @return list<BankAttachment> pieces jointes des operations, archivees comprises */
    public function attachments(User $user, MonthlyPaymentInstallment $installment): array
    {
        $transactions = $this->transactions($installment);

        return $transactions === [] ? [] : $this->attachments->findBy(['user' => $user, 'transaction' => $transactions], ['id' => 'ASC']);
    }

    /** @return list<CourseReceiptPayment> paiements de tickets portes par les operations, tickets archives compris */
    public function receiptPayments(User $user, MonthlyPaymentInstallment $installment): array
    {
        $transactions = $this->transactions($installment);

        return $transactions === [] ? [] : $this->receiptPayments->findBy(['user' => $user, 'bankTransaction' => $transactions], ['id' => 'ASC']);
    }

    /**
     * Valeur a renvoyer pour confirmer le retrait, propre a l'etat affiche; null sans miroir, operation reconnue dans
     * un releve, piece jointe ni ticket.
     */
    public function confirmation(User $user, MonthlyPaymentInstallment $installment): ?string
    {
        $linked = array_map(
            static fn (BankAttachment|CourseReceiptPayment $item): string => $item->getPublicId(),
            [...$this->attachments($user, $installment), ...$this->receiptPayments($user, $installment)],
        );
        foreach ($this->transactions($installment) as $rank => $transaction) {
            if ($rank > 0 || $transaction->getImportHash() !== null) {
                $linked[] = $transaction->getPublicId() . $transaction->getImportHash();
            }
        }

        return $linked === [] ? null : hash('sha256', implode('|', $linked));
    }

    /**
     * Retire le versement et tout ce qui l'accompagne. A appeler dans une transaction.
     *
     * @throws \DomainException si le mois est solde, ou si une operation est verifiee
     */
    public function remove(User $user, MonthlyPaymentInstallment $installment): void
    {
        if ($this->isLocked($installment)) {
            throw new \DomainException('Ce versement ne peut pas être retiré : son opération dans la Banque est vérifiée.');
        }
        foreach ($this->receiptPayments($user, $installment) as $payment) {
            // La repartition de l'operation n'est pas retablie: elle est supprimee avec elle.
            $this->courseBridge->detach($user, $payment, true);
        }
        foreach ($this->attachments($user, $installment) as $attachment) {
            $this->entityManager->remove($attachment);
        }
        $this->bridge->deleteInstallmentTransaction($user, $installment);
        $this->ledger->removeInstallment($user, $installment);
    }
}
