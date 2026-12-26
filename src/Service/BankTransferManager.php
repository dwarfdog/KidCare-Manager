<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\UlidGenerator;
use Doctrine\ORM\EntityManagerInterface;

final class BankTransferManager
{
    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly CourseReceiptPaymentRepository $receiptPayments,
    ) {
    }

    public function create(User $user, BankAccount $source, BankAccount $target, float $amount, \DateTimeInterface $date, string $label, ?BankCategory $category = null, string $status = BankTransaction::STATUS_REAL): array
    {
        $this->assertValid($source, $target, $date, $status);

        $group = UlidGenerator::generate();
        $encryptedLabel = $this->encryption->encrypt($label) ?? '';

        $out = (new BankTransaction())
            ->setUser($user)
            ->setAccount($source)
            ->setCategory($category)
            ->setDate($date)
            ->setEncryptedLabel($encryptedLabel)
            ->setSignedAmount($amount, BankTransaction::TYPE_TRANSFER_OUT)
            ->setStatus($status)
            ->setSource(BankTransaction::SOURCE_TRANSFER)
            ->setTransferGroup($group);

        $in = (new BankTransaction())
            ->setUser($user)
            ->setAccount($target)
            ->setCategory($category)
            ->setDate($date)
            ->setEncryptedLabel($encryptedLabel)
            ->setSignedAmount($amount, BankTransaction::TYPE_TRANSFER_IN)
            ->setStatus($status)
            ->setSource(BankTransaction::SOURCE_TRANSFER)
            ->setTransferGroup($group);

        $out->setMirrorTransaction($in);
        $in->setMirrorTransaction($out);

        $this->entityManager->persist($out);
        $this->entityManager->persist($in);
        $this->auditLogger->record($user, 'bank.transfer.create', 'bank_transfer', $group, [
            'amount' => $amount,
            'source' => $source->getPublicId(),
            'target' => $target->getPublicId(),
        ]);

        return [$out, $in];
    }

    public function updatePair(User $user, BankTransaction $anchor, BankAccount $source, BankAccount $target, float $amount, \DateTimeInterface $date, string $label, ?BankCategory $category = null, string $status = BankTransaction::STATUS_REAL): array
    {
        $this->assertValid($source, $target, $date, $status);

        $mirror = $anchor->getMirrorTransaction();
        if (!$mirror instanceof BankTransaction) {
            throw new \InvalidArgumentException('Ce virement interne n\'a pas d\'opération miroir.');
        }

        $out = $anchor->getType() === BankTransaction::TYPE_TRANSFER_OUT ? $anchor : $mirror;
        $in = $anchor->getType() === BankTransaction::TYPE_TRANSFER_IN ? $anchor : $mirror;
        if ($out->isVerified() || $in->isVerified()) {
            $unchanged = $out->getAccount()?->getPublicId() === $source->getPublicId()
                && $in->getAccount()?->getPublicId() === $target->getPublicId()
                && abs($out->getAbsoluteAmount() - abs($amount)) < 0.005
                && $out->getDate()->format('Y-m-d') === $date->format('Y-m-d')
                && $out->getStatus() === $status;
            if (!$unchanged) {
                throw new \InvalidArgumentException('Ce virement est vérifié : retirez d\'abord la vérification pour changer ses comptes, sa date, son montant ou son statut.');
            }
        }
        $group = $out->getTransferGroup() ?? $in->getTransferGroup() ?? UlidGenerator::generate();
        $encryptedLabel = $this->encryption->encrypt($label) ?? '';

        $out
            ->setUser($user)
            ->setAccount($source)
            ->setCategory($category)
            ->setDate($date)
            ->setEncryptedLabel($encryptedLabel)
            ->setSignedAmount($amount, BankTransaction::TYPE_TRANSFER_OUT)
            ->setStatus($status)
            ->setSource(BankTransaction::SOURCE_TRANSFER)
            ->setTransferGroup($group)
            ->setMirrorTransaction($in);

        $in
            ->setUser($user)
            ->setAccount($target)
            ->setCategory($category)
            ->setDate($date)
            ->setEncryptedLabel($encryptedLabel)
            ->setSignedAmount($amount, BankTransaction::TYPE_TRANSFER_IN)
            ->setStatus($status)
            ->setSource(BankTransaction::SOURCE_TRANSFER)
            ->setTransferGroup($group)
            ->setMirrorTransaction($out);

        if ($status === BankTransaction::STATUS_PLANNED) {
            $out->markUnverified();
            $in->markUnverified();
        }

        $this->auditLogger->record($user, 'bank.transfer.update', 'bank_transfer', $group, [
            'amount' => $amount,
            'source' => $source->getPublicId(),
            'target' => $target->getPublicId(),
            'status' => $status,
        ]);

        return [$out, $in];
    }

    private function assertValid(BankAccount $source, BankAccount $target, \DateTimeInterface $date, string $status): void
    {
        if ($source->getPublicId() === $target->getPublicId()) {
            throw new \InvalidArgumentException('Les comptes source et destination doivent être différents.');
        }
        if ($source->isLoan() || $target->isLoan()) {
            throw new \InvalidArgumentException('Un virement ne peut pas partir d\'un prêt ni y arriver : un prêt se rembourse par ses échéances.');
        }
        if ($status !== BankTransaction::STATUS_PLANNED && \DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('Un virement daté dans le futur ne peut pas être « réel » : choisissez le statut « prévu ».');
        }
    }

    /**
     * Transforme une operation generee par une recurrence "virement" en virement interne: l'operation
     * devient la jambe sortante (elle garde son lien avec la recurrence) et recoit une jambe entrante.
     */
    public function pairGenerated(BankTransaction $transaction, BankAccount $target): BankTransaction
    {
        return $this->pair($transaction, $target);
    }

    /**
     * Convertit une depense ou une entree existante en virement interne avec un autre compte: une depense
     * devient un virement vers ce compte, une entree un virement depuis ce compte. Le montant, la date et
     * l'etat de verification sont conserves. Refuse tant qu'un ticket de courses est rattache a l'operation.
     *
     * @throws \InvalidArgumentException avec le motif du refus, et les tickets a detacher le cas echeant
     */
    public function convertToTransfer(User $user, BankTransaction $transaction, BankAccount $other): BankTransaction
    {
        if ($transaction->isTransfer() || $transaction->getMirrorTransaction() !== null) {
            throw new \InvalidArgumentException('Cette opération est déjà un virement interne.');
        }
        if ($transaction->getLoanAccount() !== null) {
            throw new \InvalidArgumentException('Une échéance de prêt ne peut pas devenir un virement.');
        }
        if ($other->isLoan() || $other->isArchived() || $other->getPublicId() === $transaction->getAccount()?->getPublicId()) {
            throw new \InvalidArgumentException('Choisissez un autre compte, actif et qui ne soit pas un prêt.');
        }
        $refusal = $this->receiptPayments->refusal($user, $transaction, 'ne peut pas devenir un virement interne');
        if ($refusal !== null) {
            throw new \InvalidArgumentException($refusal);
        }
        $mirror = $this->pair($transaction, $other);
        $this->auditLogger->record($user, 'bank.transaction.convert_to_transfer', 'bank_transaction', $transaction->getPublicId(), [
            'other' => $other->getPublicId(),
        ]);

        return $mirror;
    }

    private function pair(BankTransaction $transaction, BankAccount $other): BankTransaction
    {
        $outgoing = $transaction->getAmount() < 0;
        $group = UlidGenerator::generate();
        $amount = $transaction->getAbsoluteAmount();
        $transaction
            ->setSignedAmount($amount, $outgoing ? BankTransaction::TYPE_TRANSFER_OUT : BankTransaction::TYPE_TRANSFER_IN)
            ->setNature(null)
            ->setTransferGroup($group);
        $mirror = (new BankTransaction())
            ->setUser($transaction->getUser())
            ->setAccount($other)
            ->setCategory($transaction->getCategory())
            ->setDate($transaction->getDate())
            ->setEncryptedLabel($transaction->getEncryptedLabel())
            ->setSignedAmount($amount, $outgoing ? BankTransaction::TYPE_TRANSFER_IN : BankTransaction::TYPE_TRANSFER_OUT)
            ->setStatus($transaction->getStatus())
            ->setSource(BankTransaction::SOURCE_TRANSFER)
            ->setTransferGroup($group)
            ->setMember($transaction->getMember())
            ->setMirrorTransaction($transaction);
        if ($transaction->isVerified()) {
            $mirror->markVerified($transaction->getVerifiedAt());
        }
        $transaction->setMirrorTransaction($mirror);
        $this->entityManager->persist($mirror);

        return $mirror;
    }
}
