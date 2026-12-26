<?php

namespace App\Service;

use App\Entity\BankCategory;
use App\Entity\User;
use App\Repository\BankCategoryRepository;

/**
 * Categories de la Banque prises d'office pour un usage donne (virements internes, versements de garde), referencees
 * par leur identifiant sur le compte utilisateur: un renommage est sans effet. Sans reference enregistree, l'unique
 * categorie active portant le nom fourni a la creation du compte est utilisee, puis enregistree par retain(). Categorie
 * archivee, absente ou en double: get() rend null, aucune substitution automatique.
 */
final class BankReferenceCategories
{
    public const TRANSFER = 'transfer';
    public const NANNY = 'nanny';
    public const ROLES = [self::TRANSFER, self::NANNY];

    /** Usage: nom fourni a la creation du compte, type des categories proposees, designation dans les phrases. */
    private const SETTINGS = [
        self::TRANSFER => ['name' => 'Virement interne', 'type' => BankCategory::TYPE_TRANSFER, 'usage' => 'pour les virements internes'],
        self::NANNY => ['name' => 'Nounou', 'type' => BankCategory::TYPE_EXPENSE, 'usage' => 'pour les versements de garde'],
    ];

    public function __construct(
        private readonly BankCategoryRepository $categories,
        private readonly BankNaturalSorter $sorter = new BankNaturalSorter(),
    ) {
    }

    /** Categorie active de cet usage, ou null. */
    public function get(User $user, string $role): ?BankCategory
    {
        $category = $this->stored($user, $role);

        return $category === null || $category->isArchived() ? null : $category;
    }

    /** Motif de l'absence de categorie, sous forme de proposition a inserer dans une phrase. */
    public function reason(User $user, string $role): string
    {
        ['name' => $name, 'usage' => $usage] = self::SETTINGS[$role];
        $category = $this->stored($user, $role);
        if ($category !== null && $category->isArchived()) {
            return sprintf('la catégorie « %s » de la Banque, prise %s, est archivée', $category->getName(), $usage);
        }
        if (count($this->categories->findActiveNamed($user, $name)) > 1) {
            return sprintf('plusieurs catégories de la Banque portent le nom « %s » et aucune n\'est choisie %s', $name, $usage);
        }

        return sprintf('aucune catégorie de la Banque n\'est choisie %s', $usage);
    }

    /**
     * Donnees du formulaire de choix; null si une categorie active est definie.
     *
     * @return array{role: string, reason: string, type: string, choices: list<BankCategory>}|null
     */
    public function question(User $user, string $role): ?array
    {
        return $this->get($user, $role) !== null ? null : [
            'role' => $role,
            'reason' => $this->reason($user, $role),
            'type' => self::SETTINGS[$role]['type'],
            'choices' => $this->choices($user, $role),
        ];
    }

    /** @return list<BankCategory> categories actives du type attendu pour cet usage, dans l'ordre des listes de la Banque (BankChoiceProvider) */
    public function choices(User $user, string $role): array
    {
        return $this->sorter->sort(
            array_filter($this->categories->findActiveForUser($user), static fn (BankCategory $category): bool => $category->getType() === self::SETTINGS[$role]['type']),
            static fn (BankCategory $category): string => $category->getName(),
        );
    }

    /** Categorie proposee par choices() pour cet identifiant public, ou null. */
    public function choice(User $user, string $role, string $publicId): ?BankCategory
    {
        foreach ($this->choices($user, $role) as $category) {
            if ($category->getPublicId() === $publicId) {
                return $category;
            }
        }

        return null;
    }

    /** Inscrit la reference sur le compte utilisateur. L'enregistrement (flush) revient a l'appelant. */
    public function choose(User $user, string $role, BankCategory $category): void
    {
        match ($role) {
            self::TRANSFER => $user->setTransferBankCategory($category),
            self::NANNY => $user->setNannyBankCategory($category),
        };
    }

    /**
     * Rend get() et inscrit la reference si elle est vide. L'enregistrement (flush) revient a l'appelant.
     *
     * @throws \InvalidArgumentException sans categorie active: le message donne le motif et l'ecran du choix
     */
    public function retain(User $user, string $role): BankCategory
    {
        $category = $this->get($user, $role);
        if ($category === null) {
            $reason = $this->reason($user, $role);
            throw new \InvalidArgumentException(mb_strtoupper(mb_substr($reason, 0, 1)) . mb_substr($reason, 1) . '. Rien n\'a été enregistré : choisissez d\'abord la catégorie à prendre (Banque, « Catégories »).');
        }
        if ($this->reference($user, $role) === null) {
            $this->choose($user, $role, $category);
        }

        return $category;
    }

    private function reference(User $user, string $role): ?BankCategory
    {
        return match ($role) {
            self::TRANSFER => $user->getTransferBankCategory(),
            self::NANNY => $user->getNannyBankCategory(),
        };
    }

    private function stored(User $user, string $role): ?BankCategory
    {
        $category = $this->reference($user, $role);
        if ($category !== null) {
            return $category;
        }
        // Aucune reference enregistree: recherche par nom, valable seulement si une categorie unique correspond.
        $named = $this->categories->findActiveNamed($user, self::SETTINGS[$role]['name']);

        return count($named) === 1 ? $named[0] : null;
    }
}
