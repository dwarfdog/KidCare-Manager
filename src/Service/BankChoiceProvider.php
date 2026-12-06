<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankAnticipatedChargeRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankHouseholdMemberRepository;
use App\Repository\BankRecurringRuleRepository;
use App\Entity\BankHouseholdMember;
use App\Entity\BankRecurringRule;

/**
 * Source unique des listes de choix du module Bank (comptes, categories).
 *
 * Les listes sont triees par nom dans l'ordre alphabetique naturel. Les categories sont groupees
 * par type; les comptes de pret ne sont jamais proposes pour porter une operation.
 */
final class BankChoiceProvider
{
    public const CATEGORY_GROUPS = [
        BankCategory::TYPE_EXPENSE => 'Dépenses',
        BankCategory::TYPE_INCOME => 'Revenus',
        BankCategory::TYPE_NEUTRAL => 'Neutres',
        BankCategory::TYPE_TRANSFER => 'Virements',
    ];

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankAccountManager $accountManager,
        private readonly BankNaturalSorter $sorter,
        private readonly BankHouseholdMemberRepository $memberRepository,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankEncryptionService $encryption,
        private readonly BankAnticipatedChargeRepository $anticipatedRepository,
    ) {
    }

    /** @return list<BankAccount> comptes actifs, tries par nom */
    public function sortedAccounts(User $user, bool $withLoans = false): array
    {
        $accounts = array_filter(
            $this->accountRepository->findActiveForUser($user),
            static fn (BankAccount $account): bool => $withLoans || !$account->isLoan(),
        );

        return $this->sorter->sort($accounts, fn (BankAccount $account): string => $this->accountManager->displayName($account));
    }

    /**
     * Comptes pouvant porter une operation, une recurrence, un virement ou un import.
     *
     * @return array<string, BankAccount> libelle => compte
     */
    public function accounts(User $user, ?BankAccount $alwaysInclude = null): array
    {
        $accounts = $this->sortedAccounts($user);
        if ($alwaysInclude !== null && !$alwaysInclude->isLoan() && !in_array($alwaysInclude, $accounts, true)) {
            $accounts[] = $alwaysInclude;
        }

        return $this->labelled($accounts);
    }

    /** @return array<string, BankAccount> comptes courants pouvant etre debites par un pret */
    public function debitAccounts(User $user, ?BankAccount $exclude = null): array
    {
        $accounts = array_filter(
            $this->sortedAccounts($user),
            static fn (BankAccount $account): bool => $account->getType() === BankAccount::TYPE_CURRENT && $account !== $exclude,
        );

        return $this->labelled($accounts);
    }

    /** @return array<string, BankAccount> comptes pouvant porter un objectif d'epargne */
    public function goalAccounts(User $user, ?BankAccount $currentlyLinked = null): array
    {
        return $this->accounts($user, $currentlyLinked);
    }

    /** @return list<BankCategory> categories actives, triees par nom */
    public function sortedCategories(User $user): array
    {
        return $this->sorter->sort($this->categoryRepository->findActiveForUser($user), static fn (BankCategory $category): string => $category->getName());
    }

    /**
     * Categories groupees par type, dans l'ordre Depenses, Revenus, Neutres, Virements.
     *
     * @param list<string>|null $types types proposes (null: tous)
     *
     * @return array<string, array<string, BankCategory>> groupe => (libelle => categorie)
     */
    public function categories(User $user, ?array $types = null, ?BankCategory $alwaysInclude = null): array
    {
        $categories = $this->sortedCategories($user);
        if ($alwaysInclude !== null && !in_array($alwaysInclude, $categories, true)) {
            $categories[] = $alwaysInclude;
        }

        $groups = [];
        foreach (self::CATEGORY_GROUPS as $type => $groupLabel) {
            foreach ($categories as $category) {
                // La categorie deja portee par l'element modifie reste proposee, meme hors des types attendus.
                $allowed = $types === null || in_array($type, $types, true) || $category === $alwaysInclude;
                if ($category->getType() !== $type || !$allowed) {
                    continue;
                }
                $label = $category->getName() . ($category->isArchived() ? ' (archivée)' : '');
                $base = $label;
                for ($suffix = 2; isset($groups[$groupLabel][$label]); ++$suffix) {
                    $label = $base . ' (' . $suffix . ')';
                }
                $groups[$groupLabel][$label] = $category;
            }
        }

        return $groups;
    }

    /** @return array<string, array<string, BankCategory>> categories de depense seulement (echeances de pret, budgets) */
    public function expenseCategories(User $user, ?BankCategory $alwaysInclude = null): array
    {
        return $this->categories($user, [BankCategory::TYPE_EXPENSE], $alwaysInclude);
    }

    /**
     * Categories groupees par type pour les filtres ecrits a la main dans les gabarits.
     *
     * @return array<string, list<BankCategory>> groupe => categories
     */
    public function groupedCategories(User $user): array
    {
        return array_map(static fn (array $group): array => array_values($group), $this->categories($user));
    }

    /**
     * @param iterable<BankAccount> $accounts
     *
     * @return array<string, BankAccount>
     */
    private function labelled(iterable $accounts): array
    {
        $choices = [];
        foreach ($accounts as $account) {
            $label = $this->accountManager->displayName($account);
            if ($label === '') {
                $label = 'Compte ' . substr($account->getPublicId(), -6);
            }
            if ($account->isArchived()) {
                $label .= ' (archivé)';
            }
            $base = $label;
            for ($suffix = 2; isset($choices[$label]); ++$suffix) {
                $label = $base . ' (' . $suffix . ')';
            }
            $choices[$label] = $account;
        }

        return $choices;
    }

    /** Jeton du choix "le foyer" dans les listes ou une valeur vide veut dire "automatique". */
    public const HOUSEHOLD = '-';

    /** @return array<string, BankHouseholdMember> nom => personne du foyer */
    public function members(User $user): array
    {
        $choices = [];
        foreach ($this->memberRepository->findActiveForUser($user) as $member) {
            $choices[$member->getName()] = $member;
        }

        return $choices;
    }

    /** @return array<string, string> libelle => jeton ("-" pour le foyer, sinon identifiant public) */
    public function memberTokens(User $user): array
    {
        $choices = ['Le foyer' => self::HOUSEHOLD];
        foreach ($this->memberRepository->findActiveForUser($user) as $member) {
            $choices[$member->getName()] = $member->getPublicId();
        }

        return $choices;
    }

    /** Traduit un jeton de formulaire en personne; null pour le foyer. */
    public function memberFromToken(User $user, ?string $token): ?BankHouseholdMember
    {
        return $token === null || $token === '' || $token === self::HOUSEHOLD ? null : $this->memberRepository->findOneForUser($user, $token);
    }

    /**
     * Charges anticipees actives (et celle deja rattachee, meme arretee), triees par libelle.
     *
     * @return array<string, BankAnticipatedCharge> libelle => charge
     */
    public function anticipatedCharges(User $user, ?BankAnticipatedCharge $alwaysInclude = null): array
    {
        $charges = $this->anticipatedRepository->findActiveForUser($user);
        if ($alwaysInclude !== null && !in_array($alwaysInclude, $charges, true)) {
            $charges[] = $alwaysInclude;
        }
        $charges = $this->sorter->sort($charges, fn (BankAnticipatedCharge $charge): string => $this->encryption->decrypt($charge->getEncryptedLabel()));
        $choices = [];
        foreach ($charges as $charge) {
            $label = sprintf('%s (%s €%s)', $this->encryption->decrypt($charge->getEncryptedLabel()), number_format($charge->getAmount(), 2, ',', ' '), $charge->isActive() ? '' : ', arrêtée');
            while (isset($choices[$label])) {
                $label .= ' ·';
            }
            $choices[$label] = $charge;
        }

        return $choices;
    }

    /** @return array<string, BankRecurringRule> libelle => recurrence active */
    public function recurringRules(User $user, ?BankRecurringRule $alwaysInclude = null): array
    {
        $rules = $this->ruleRepository->findActiveForUser($user);
        if ($alwaysInclude !== null && !in_array($alwaysInclude, $rules, true)) {
            $rules[] = $alwaysInclude;
        }
        $rules = $this->sorter->sort($rules, fn (BankRecurringRule $rule): string => $this->encryption->decrypt($rule->getEncryptedLabel()));
        $choices = [];
        foreach ($rules as $rule) {
            $label = sprintf('%s (%s €)', $this->encryption->decrypt($rule->getEncryptedLabel()), number_format(abs($rule->getAmount()), 2, ',', ' '));
            while (isset($choices[$label])) {
                $label .= ' ·';
            }
            $choices[$label] = $rule;
        }

        return $choices;
    }
}
