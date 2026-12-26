<?php

namespace App\Service\Course;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankChoiceProvider;

/**
 * Categorie de la Banque prise par defaut par les Courses, referencee par son identifiant (course_settings): un
 * renommage est sans effet. Sans reference enregistree, l'unique categorie active nommee « Alimentation » est utilisee,
 * puis enregistree par retain(). Categorie archivee ou absente: get() rend null, aucune substitution automatique.
 */
final class CourseBankFallback
{
    private const FIRST = 'Alimentation';

    public function __construct(
        private readonly CourseSettingsRepository $settings,
        private readonly CourseCategoryRepository $families,
        private readonly BankCategoryRepository $bankCategories,
        private readonly BankChoiceProvider $choices,
    ) {
    }

    /** Categorie par defaut active, ou null. */
    public function get(User $user): ?BankCategory
    {
        $category = $this->stored($user);

        return $category === null || $category->isArchived() ? null : $category;
    }

    /** Motif de l'absence de categorie par defaut, sous forme de proposition a inserer dans une phrase. */
    public function reason(User $user): string
    {
        $category = $this->stored($user);

        return $category !== null && $category->isArchived()
            ? sprintf('la catégorie « %s » de la Banque, prise par défaut par les Courses, est archivée', $category->getName())
            : 'aucune catégorie de la Banque n\'est choisie par défaut pour les Courses';
    }

    /**
     * Donnees du formulaire de choix de la categorie par defaut; null si une categorie active est definie.
     *
     * @return array{reason: string, families: list<CourseCategory>}|null families: familles rattachees a la categorie archivee
     */
    public function question(User $user): ?array
    {
        if ($this->get($user) !== null) {
            return null;
        }
        $archived = $this->stored($user);

        return [
            'reason' => $this->reason($user),
            'families' => $archived === null ? [] : array_values(array_filter($this->families->findActiveForUser($user), static fn (CourseCategory $family): bool => $family->getParentCategory() === $archived)),
        ];
    }

    /**
     * Definit la categorie par defaut et, avec $withFamilies, y rattache les familles de la categorie archivee.
     * L'enregistrement (flush) revient a l'appelant.
     *
     * @return int nombre de familles rattachees
     */
    public function choose(User $user, BankCategory $category, bool $withFamilies): int
    {
        $families = $withFamilies ? $this->question($user)['families'] ?? [] : [];
        foreach ($families as $family) {
            $family->setParentCategory($category);
        }
        $this->settings->forUser($user)->setFallbackBankCategory($category);

        return count($families);
    }

    /** Categorie de depense active du compte pour cet identifiant public, ou null. */
    public function choice(User $user, ?string $publicId): ?BankCategory
    {
        $category = $publicId !== null && $publicId !== '' ? $this->bankCategories->findOneForUserByPublicId($user, $publicId) : null;

        return $category !== null && !$category->isArchived() && $category->getType() === BankCategory::TYPE_EXPENSE ? $category : null;
    }

    /** @return list<BankCategory> categories de depense actives, dans l'ordre des listes de la Banque (App\Service\BankChoiceProvider) */
    public function choices(User $user): array
    {
        return array_values($this->choices->expenseCategories($user)[BankChoiceProvider::CATEGORY_GROUPS[BankCategory::TYPE_EXPENSE]] ?? []);
    }

    /**
     * Rend get() et inscrit la reference dans les reglages si elle est vide. L'enregistrement (flush) revient a
     * l'appelant.
     */
    public function retain(User $user): ?BankCategory
    {
        $category = $this->get($user);
        if ($category !== null) {
            $settings = $this->settings->forUser($user);
            if ($settings->getFallbackBankCategory() === null) {
                $settings->setFallbackBankCategory($category);
            }
        }

        return $category;
    }

    private function stored(User $user): ?BankCategory
    {
        $category = $this->settings->findOneBy(['user' => $user])?->getFallbackBankCategory();
        if ($category !== null) {
            return $category;
        }
        // Aucune reference enregistree: recherche par nom, valable seulement si une categorie unique correspond.
        $named = $this->bankCategories->findActiveNamed($user, self::FIRST);

        return count($named) === 1 ? $named[0] : null;
    }
}
