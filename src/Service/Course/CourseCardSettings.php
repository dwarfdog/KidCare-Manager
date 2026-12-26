<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSubcategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Les reglages d'une fiche du catalogue (type de produit, ou article sans type): son nom, sa famille et sa
 * sous-categorie, son unite de comparaison des prix. Traitement commun a la fiche en ligne
 * (CourseCardController::settings) et au rejeu des actions faites sans reseau.
 */
final class CourseCardSettings
{
    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseProductManager $productManager,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Applique les champs presents: name, category (+ subcategory), subcategory seule, compareUnit (+ compareLabel).
     * Une erreur de saisie ne change rien.
     *
     * @param array<string, mixed> $fields
     *
     * @return array{found: bool, error: ?string, key: ?string} key: la fiche a montrer ensuite (elle change quand
     *                                                        les articles rejoignent un autre type)
     */
    public function apply(User $user, string $key, array $fields): array
    {
        $entry = $this->catalog->entry($user, $key);
        if ($entry === null) {
            return ['found' => false, 'error' => null, 'key' => null];
        }
        $text = static fn (string $name): string => is_scalar($fields[$name] ?? null) ? trim((string) $fields[$name]) : '';
        /** @var list<CourseProduct> $members */
        $members = array_map(static fn (array $article): CourseProduct => $article['product'], $entry['articles']);
        /** @var CourseProductGroup|null $group */
        $group = $entry['group'];

        $name = CourseProductOrganizer::cleanName($text('name'));
        $renamed = $name !== '' && $name !== $entry['name'];
        $existing = $renamed ? $this->organizer->typeNamed($user, $name) : null;
        $joined = $existing !== null && $existing !== $group;

        // Les saisies sont verifiees avant de toucher a quoi que ce soit.
        $category = null;
        $sub = null;
        if (!$joined && array_key_exists('category', $fields)) {
            $category = $text('category') !== '' ? $this->categories->findOneForUserByPublicId($user, $text('category')) : null;
            $sub = $text('subcategory') !== '' ? $this->subcategories->findOneForUserByPublicId($user, $text('subcategory')) : null;
            if ($category === null) {
                return ['found' => true, 'error' => 'Choisissez une famille.', 'key' => $key];
            }
        }
        if (array_key_exists('compareUnit', $fields) && !in_array($text('compareUnit'), CourseProductGroup::COMPARE_UNITS, true)) {
            return ['found' => true, 'error' => 'Choisissez comment comparer les prix : au kilo, au litre ou à l\'unité.', 'key' => $key];
        }

        if ($renamed) {
            // Tous les articles rejoignent le type demande: s'il existe deja, les deux fiches n'en font plus qu'une
            // (et les articles prennent la famille du type rejoint).
            $previous = $group;
            foreach ($members as $product) {
                $group = $this->organizer->assign($user, $product, $name);
            }
            if ($previous !== null && $group !== null && $previous !== $group) {
                // Les lignes de liste et les prix du jour de l'ancien type suivent le nouveau, sa photo et
                // son unite de comparaison aussi.
                $this->productManager->replaceGroup($previous, $group);
                // Un simple changement de nom garde « Ne plus proposer »; un type deja en service garde son propre
                // reglage.
                if (!$joined) {
                    $group->setRebuyHiddenAt($previous->getRebuyHiddenAt());
                }
            } elseif ($previous !== null && $group === $previous) {
                // Meme nom a une majuscule ou un accent pres: c'est l'ecriture du type qui est corrigee.
                $this->organizer->rename($group, $name);
            }
        }
        // La famille choisie sur cette fiche ne s'impose pas au type que ses articles viennent de rejoindre.
        if (!$joined && array_key_exists('category', $fields)) {
            // Classement saisi manuellement: exclu des traitements automatiques de Claude.
            $this->organizer->classify($members, $category, $sub !== null && !$sub->isArchived() ? $sub : null, true);
        } elseif (!$joined && array_key_exists('subcategory', $fields)) {
            $sub = $text('subcategory') !== '' ? $this->subcategories->findOneForUserByPublicId($user, $text('subcategory')) : null;
            foreach ($members as $product) {
                $product->setSubcategory($sub !== null && $sub->getCategory() === $product->getCategory() ? $sub : null);
            }
        }
        if (array_key_exists('compareUnit', $fields)) {
            if ($group !== null) {
                $group->setCompare($text('compareUnit'), $text('compareLabel'))->setCompareByUser(true);
            } else {
                // Un article sans type garde son propre reglage, de la meme facon.
                foreach ($members as $product) {
                    $product->setCompareUnit($text('compareUnit'), $text('compareLabel'));
                }
            }
        }
        $this->entityManager->flush();

        return ['found' => true, 'error' => null, 'key' => $group !== null ? 'g' . $group->getPublicId() : $key];
    }
}
