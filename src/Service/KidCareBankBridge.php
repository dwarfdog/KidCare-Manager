<?php

namespace App\Service;

use App\Entity\MonthlyPaymentInstallment;
use App\Twig\KidCareExtension;
use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\MonthlyPayment;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

final class KidCareBankBridge
{
    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
    ) {
    }

    /**
     * Reporte un versement dans la banque: une depense du montant verse, a la date du versement.
     * Une date a venir donne une operation prevue, qui passera en reelle a sa date.
     */
    public function createExpenseForInstallment(User $user, MonthlyPaymentInstallment $installment, BankAccount $account, ?BankCategory $category, ?string $label = null): BankTransaction
    {
        $payment = $installment->getPayment();
        if ($payment === null) {
            throw new \LogicException('Versement sans mois de rattachement.');
        }
        if ($installment->getBankTransaction() !== null) {
            throw new \LogicException('Ce versement est déjà reporté dans la banque.');
        }
        if ($account->isLoan() || $account->isArchived()) {
            throw new \InvalidArgumentException('Le report doit se faire sur un compte actif qui n\'est pas un prêt.');
        }
        if ($installment->getAmount() <= 0) {
            throw new \InvalidArgumentException('Seul un versement positif peut être reporté dans la banque.');
        }
        $category ??= $this->categoryRepository->findOneByName($user, 'Nounou');
        $label ??= sprintf('Garde - %s - %s', $payment->getNannyDisplayName(), KidCareExtension::monthLabel($payment->getMonth()));
        $date = $installment->getPaidOn();
        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setAccount($account)
            ->setCategory($category)
            ->setDate(\DateTime::createFromInterface($date))
            ->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
            ->setSignedAmount($installment->getAmount(), BankTransaction::TYPE_EXPENSE)
            ->setStatus(\DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today') ? BankTransaction::STATUS_PLANNED : BankTransaction::STATUS_REAL)
            ->setSource(BankTransaction::SOURCE_KIDCARE)
            ->setMonthlyPayment($payment);
        $this->entityManager->persist($transaction);
        $installment->setBankTransaction($transaction);
        $this->auditLogger->record($user, 'bank.kidcare.create_payment_transaction', 'bank_transaction', $transaction->getPublicId(), [
            'payment' => $payment->getPublicId(),
            'installment' => $installment->getPublicId(),
            'amount' => $installment->getAmount(),
        ]);

        return $transaction;
    }

    /** Supprime l'operation de banque d'un versement que l'on retire. */
    public function deleteInstallmentTransaction(User $user, MonthlyPaymentInstallment $installment): bool
    {
        $transaction = $installment->getBankTransaction();
        if ($transaction === null || $transaction->getUser() !== $user) {
            return false;
        }
        $publicId = $transaction->getPublicId();
        $installment->setBankTransaction(null);
        $this->entityManager->remove($transaction);
        $this->auditLogger->record($user, 'bank.kidcare.delete_payment_transaction', 'bank_transaction', $publicId, [
            'payment' => $installment->getPayment()?->getPublicId(),
            'installment' => $installment->getPublicId(),
        ]);

        return true;
    }
}
