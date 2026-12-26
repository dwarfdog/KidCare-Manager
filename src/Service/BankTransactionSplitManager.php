<?php

namespace App\Service;

use App\Entity\BankCategory;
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
     * Refuse une ligne dont la categorie ne convient pas au sens de l'operation (regle de BankChoiceProvider). Une
     * categorie deja portee par la ventilation enregistree est acceptee.
     *
     * @param array<int, mixed> $rows lignes saisies: category (identifiant public)
     */
    public function assertDirection(User $user, BankTransaction $transaction, array $rows): void
    {
        $kept = $this->currentCategories($transaction);
        foreach ($rows as $row) {
            $category = is_array($row) ? $this->categories->findOneForUserByPublicId($user, RequestText::of($row['category'] ?? null)) : null;
            if ($category === null || in_array($category, $kept, true)) {
                continue;
            }
            $refusal = BankChoiceProvider::categoryRefusal($category, $transaction->getType(), $transaction->getNature());
            if ($refusal !== null) {
                throw new \InvalidArgumentException($refusal);
            }
        }
    }

    /** @return list<BankCategory> categories portees par la ventilation enregistree */
    private function currentCategories(BankTransaction $transaction): array
    {
        return array_values(array_filter(array_map(static fn (BankTransactionSplit $split): ?BankCategory => $split->getCategory(), $this->splits->findForTransaction($transaction))));
    }

    /**
     * Remplace la ventilation de l'operation. Une categorie archivee n'est acceptee que si la ventilation la porte
     * deja.
     *
     * @param array<int, mixed> $rows lignes saisies: label, amount (positif), category (identifiant public)
     *
     * @return list<BankTransactionSplit>
     */
    public function replace(User $user, BankTransaction $transaction, array $rows): array
    {
        $this->assertEditable($transaction);

        $kept = $this->currentCategories($transaction);
        $normalized = [];
        $sum = 0.0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $typed = $row['amount'] ?? null;
            $amount = FrenchNumber::typed($typed) ?? 0.0;
            if (is_string($typed) && $amount < 0) {
                throw new \InvalidArgumentException(sprintf('Un montant négatif (« %s ») n\'est pas accepté : chaque ligne prend le sens de l\'opération.', mb_substr(trim($typed), 0, 40)));
            }
            $amount = abs($amount);
            if ($amount < 0.005) {
                continue;
            }
            // Chaque ligne porte le signe de l'operation: une depense se ventile en depenses.
            $amount = $transaction->getAmount() < 0 ? -$amount : $amount;

            $category = $this->categories->findOneForUserByPublicId($user, RequestText::of($row['category'] ?? null));
            if ($category === null || ($category->isArchived() && !in_array($category, $kept, true))) {
                throw new \InvalidArgumentException('Chaque ligne doit avoir une catégorie valide.');
            }
            $label = trim(RequestText::of($row['label'] ?? null));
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
                'La somme des lignes (%s) doit être égale au montant de l\'opération (%s).',
                FrenchNumber::money(abs($sum)),
                FrenchNumber::money($transaction->getAbsoluteAmount()),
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
