<?php

namespace App\Service;

use App\Entity\MonthlyPaymentInstallment;
use App\Twig\KidCareExtension;
use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\MonthlyPayment;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use Doctrine\ORM\EntityManagerInterface;

final class KidCareBankBridge
{
    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly BankReferenceCategories $referenceCategories,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankTransactionSplitRepository $splits,
    ) {
    }

    /**
     * Categorie de l'operation d'un versement: celle choisie, sinon celle prise d'office pour les versements de garde.
     *
     * @throws \InvalidArgumentException si la categorie choisie est archivee ou n'est pas une categorie de depense, ou si aucune n'est active a defaut de choix
     */
    public function expenseCategory(User $user, ?BankCategory $chosen): BankCategory
    {
        if ($chosen?->isArchived()) {
            throw new \InvalidArgumentException(sprintf('La catégorie « %s » de la Banque est archivée. Rien n\'a été enregistré : choisissez une catégorie en service.', $chosen->getName()));
        }

        if ($chosen !== null && $chosen->getType() !== BankCategory::TYPE_EXPENSE) {
            throw new \InvalidArgumentException(sprintf('La catégorie « %s » de la Banque n\'est pas une catégorie de dépense. Rien n\'a été enregistré : choisissez une catégorie de dépense.', $chosen->getName()));
        }

        return $chosen ?? $this->referenceCategories->retain($user, BankReferenceCategories::NANNY);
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
        $category = $this->expenseCategory($user, $category);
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
            ->setMonthlyPayment($payment)
            ->setMember($account->getDefaultMember());
        $this->entityManager->persist($transaction);
        $installment->setBankTransaction($transaction);
        $this->auditLogger->record($user, 'bank.kidcare.create_payment_transaction', 'bank_transaction', $transaction->getPublicId(), [
            'payment' => $payment->getPublicId(),
            'installment' => $installment->getPublicId(),
            'amount' => $installment->getAmount(),
        ]);

        return $transaction;
    }

    /**
     * Operations de la Banque portees par un versement: la sienne et, si elle est devenue un virement interne,
     * l'operation miroir.
     *
     * @return list<BankTransaction>
     */
    public function installmentTransactions(MonthlyPaymentInstallment $installment): array
    {
        $transaction = $installment->getBankTransaction();
        if ($transaction === null) {
            return [];
        }
        $mirror = $transaction->getMirrorTransaction();

        return $mirror === null ? [$transaction] : [$transaction, $mirror];
    }

    /**
     * Supprime l'operation de banque d'un versement retire, son miroir s'il s'agit d'un virement interne, et leurs
     * ventilations (SQLite n'applique pas ON DELETE CASCADE).
     */
    public function deleteInstallmentTransaction(User $user, MonthlyPaymentInstallment $installment): bool
    {
        $transaction = $installment->getBankTransaction();
        if ($transaction === null || $transaction->getUser() !== $user) {
            return false;
        }
        $transactions = $this->installmentTransactions($installment);
        $installment->setBankTransaction(null);
        foreach ($transactions as $removed) {
            foreach ($this->splits->findForTransaction($removed) as $split) {
                $this->entityManager->remove($split);
            }
            $this->entityManager->remove($removed);
            $this->auditLogger->record($user, 'bank.kidcare.delete_payment_transaction', 'bank_transaction', $removed->getPublicId(), [
                'payment' => $installment->getPayment()?->getPublicId(),
                'installment' => $installment->getPublicId(),
            ]);
        }

        return true;
    }
}
