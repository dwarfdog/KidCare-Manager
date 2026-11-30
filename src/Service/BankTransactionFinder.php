<?php

namespace App\Service;

use App\Entity\BankTransaction;
use App\Entity\User;
use App\Model\BankTransactionListCriteria;
use App\Model\BankTransactionPage;
use App\Repository\BankTransactionRepository;

/**
 * Page de la liste "Operations", avec ses totaux.
 *
 * Sans recherche, tout se fait en base. Avec une recherche, les libelles etant chiffres, les operations
 * qui passent les autres filtres sont dechiffrees et triees en memoire.
 */
final class BankTransactionFinder
{
    public function __construct(
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /** @return array{page: BankTransactionPage, totals: array{income: float, expense: float, net: float}} */
    public function find(User $user, BankTransactionListCriteria $criteria): array
    {
        if ($criteria->search === null) {
            return [
                'page' => $this->transactionRepository->findPageForUser($user, $criteria),
                'totals' => $this->transactionRepository->totalsForUser($user, $criteria),
            ];
        }

        $matches = array_values(array_filter(
            $this->transactionRepository->findAllForUser($user, $criteria),
            fn (BankTransaction $transaction): bool => $this->matches($transaction, $criteria->search),
        ));
        $income = 0.0;
        $expense = 0.0;
        foreach ($matches as $transaction) {
            if ($transaction->isTransfer()) {
                continue;
            }
            if ($transaction->getAmount() > 0) {
                $income += $transaction->getAmount();
            } else {
                $expense -= $transaction->getAmount();
            }
        }
        $total = count($matches);
        $pages = max(1, (int) ceil($total / $criteria->perPage));
        $page = min($criteria->page, $pages);

        return [
            'page' => new BankTransactionPage(array_slice($matches, ($page - 1) * $criteria->perPage, $criteria->perPage), $total, $page, $pages, $criteria->perPage),
            'totals' => ['income' => round($income, 2), 'expense' => round($expense, 2), 'net' => round($income - $expense, 2)],
        ];
    }

    /** Vrai si le libelle contient le texte cherche (sans tenir compte des accents ni de la casse) ou si le montant lui est egal. */
    public function matches(BankTransaction $transaction, string $search): bool
    {
        $needle = self::normalize($search);
        if ($needle === '') {
            return true;
        }
        if (str_contains(self::normalize($this->encryption->decrypt($transaction->getEncryptedLabel())), $needle)) {
            return true;
        }
        $numeric = str_replace([' ', "\u{00A0}", "\u{202F}", '€', ','], ['', '', '', '', '.'], trim($search));

        return is_numeric($numeric) && abs(abs($transaction->getAmount()) - abs((float) $numeric)) < 0.005;
    }

    /** Forme de comparaison d'un libelle: minuscules, sans accents, espaces reduits. */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe']);

        return (string) preg_replace('/\s+/', ' ', $text);
    }
}
