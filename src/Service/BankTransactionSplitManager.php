<?php

namespace App\Service;

use App\Entity\BankTransaction;
use App\Entity\BankTransactionSplit;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionSplitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ventilation d'une operation en plusieurs lignes de categories differentes.
 * Les analyses lisent les lignes a la place de l'operation; leur somme est toujours egale a son montant.
 */
final class BankTransactionSplitManager
{
    public function __construct(
        private readonly BankTransactionSplitRepository $splits,
        private readonly BankCategoryRepository $categories,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $audit,
    ) {
    }

    /**
     * Remplace la ventilation de l'operation.
     *
     * @param array<int, mixed> $rows lignes saisies: label, amount (positif), category (identifiant public)
     *
     * @return list<BankTransactionSplit>
     */
    public function replace(User $user, BankTransaction $transaction, array $rows): array
    {
        $this->assertEditable($transaction);

        $normalized = [];
        $sum = 0.0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $amount = abs((float) str_replace(',', '.', (string) ($row['amount'] ?? 0)));
            if ($amount < 0.005) {
                continue;
            }
            // Chaque ligne porte le signe de l'operation: une depense se ventile en depenses.
            $amount = $transaction->getAmount() < 0 ? -$amount : $amount;

            $category = $this->categories->findOneForUserByPublicId($user, (string) ($row['category'] ?? ''));
            if ($category === null || $category->isArchived()) {
                throw new \InvalidArgumentException('Chaque ligne doit avoir une catégorie valide.');
            }
            $label = trim((string) ($row['label'] ?? ''));
            $normalized[] = [
                'amount' => $amount,
                'label' => $label !== '' ? $label : $this->encryption->decrypt($transaction->getEncryptedLabel()),
                'category' => $category,
            ];
            $sum += $amount;
        }

        if (count($normalized) < 2) {
            throw new \InvalidArgumentException('Une ventilation doit contenir au moins deux lignes.');
        }
        if ((int) round($sum * 100) !== (int) round($transaction->getAmount() * 100)) {
            throw new \InvalidArgumentException(sprintf(
                'La somme des lignes (%s €) doit être égale au montant de l\'opération (%s €).',
                number_format(abs($sum), 2, ',', ' '),
                number_format($transaction->getAbsoluteAmount(), 2, ',', ' '),
            ));
        }

        foreach ($this->splits->findForTransaction($transaction) as $previous) {
            $this->entityManager->remove($previous);
        }

        $created = [];
        foreach ($normalized as $row) {
            $split = (new BankTransactionSplit())
                ->setUser($user)
                ->setTransaction($transaction)
                ->setCategory($row['category'])
                ->setAmount($row['amount'])
                ->setEncryptedLabel($this->encryption->encrypt($row['label']) ?? '');
            $this->entityManager->persist($split);
            $created[] = $split;
        }
        $this->audit->record($user, 'bank.transaction.split', 'bank_transaction', $transaction->getPublicId(), ['lines' => count($created)]);

        return $created;
    }

    public function clear(User $user, BankTransaction $transaction): void
    {
        $this->assertEditable($transaction);
        foreach ($this->splits->findForTransaction($transaction) as $split) {
            $this->entityManager->remove($split);
        }
        $this->audit->record($user, 'bank.transaction.unsplit', 'bank_transaction', $transaction->getPublicId());
    }

    public function label(BankTransactionSplit $split): string
    {
        return $this->encryption->decrypt($split->getEncryptedLabel());
    }

    private function assertEditable(BankTransaction $transaction): void
    {
        if ($transaction->isArchived()) {
            throw new \DomainException('Une opération archivée ne peut plus être ventilée.');
        }
    }
}
