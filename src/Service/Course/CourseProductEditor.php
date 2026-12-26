<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Form\CourseProductType;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSubcategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Le formulaire d'un article du catalogue et ce qu'il enregistre. Traitement commun a l'ecran en ligne
 * (CourseProductController) et au rejeu des actions faites sans reseau (Offline\CourseOfflineReplay): memes champs,
 * memes regles de saisie, memes suites (type de produit, famille reportee sur les tickets).
 */
final class CourseProductEditor
{
    public function __construct(
        private readonly FormFactoryInterface $forms,
        private readonly CourseProductManager $productManager,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseArticles $articles,
        private readonly CourseProductCategoryFollower $follower,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Formulaire d'un nouvel article.
     *
     * @param array<string, mixed> $initial    valeurs deja posees (unite, code-barres lu, type)
     * @param bool                 $withFamily faux quand l'article est cree dans un type (sa famille est celle du type)
     * @param array<string, mixed> $options    options de formulaire en plus (rejeu: sans jeton de page)
     */
    public function newForm(User $user, array $initial, bool $withFamily, array $options = []): FormInterface
    {
        return $this->forms->create(CourseProductType::class, $initial + ['defaultUnit' => CourseProduct::UNIT_PIECE], $options + [
            'category_choices' => $this->categoryChoices($user),
            'subcategory_choices' => $this->subcategories->findActiveForUser($user),
            'with_family' => $withFamily,
        ]);
    }

    /**
     * Formulaire d'un article existant, rempli de ce qu'il porte.
     *
     * @param array<string, mixed> $options    options de formulaire en plus (rejeu: sans jeton de page)
     * @param ?bool                $withFamily faux: sans les champs famille et sous-categorie (rejeu d'une action qui
     *                                         ne les touche pas: l'article garde les siennes); null: selon l'article
     */
    public function editForm(User $user, CourseProduct $product, array $options = [], ?bool $withFamily = null): FormInterface
    {
        $content = CourseProductManager::contentFields($product);
        $withFamily = ($withFamily ?? true) && !$this->hasType($product);

        return $this->forms->create(CourseProductType::class, [
            'name' => $this->productManager->name($product),
            'usualName' => $this->organizer->usualName($product),
            'brand' => $this->organizer->brand($product),
            'precision' => $this->articles->precision($product),
            'defaultUnit' => $product->getDefaultUnit(),
            'unitCount' => $content['count'],
            'unitQuantity' => $content['each'],
            'contentUnit' => $content['unit'],
            'deposit' => $product->getDepositAmount(),
            'barcode' => $product->getBarcode(),
            'germanName' => $this->productManager->germanName($product),
        ] + ($withFamily ? ['category' => $product->getCategory(), 'subcategory' => $product->getSubcategory()] : []), $options + [
            'category_choices' => $this->categoryChoices($user),
            'subcategory_choices' => $this->subcategories->findActiveForUser($user),
            // Avec un type de produit, la famille est celle du type: elle se regle sur sa fiche, pas ici.
            'with_family' => $withFamily,
            'known_barcode' => $product->getBarcode(),
            'current_unit' => $product->getDefaultUnit(),
        ]);
    }

    /** Vrai quand l'article a un type de produit en service. */
    public function hasType(CourseProduct $product): bool
    {
        return $product->getGroup() !== null && !$product->getGroup()->isArchived();
    }

    /** Cree l'article d'un formulaire valide. Rien n'est enregistre ici: a l'appelant de faire le flush. */
    public function create(User $user, FormInterface $form): CourseProduct
    {
        $product = $this->productManager->save($user, new CourseProduct(), $form->getData());
        $this->productManager->applyBrand($product, (string) ($form->get('brand')->getData() ?? ''));
        // Famille d'un produit cree a la main: marquee comme saisie manuelle.
        $product->setCategoryByUser($product->getCategory() !== null);
        // En rejoignant un type qui a deja des articles, il en prend la famille et la sous-categorie.
        $this->organizer->assign($user, $product, (string) ($form->get('usualName')->getData() ?? ''));

        return $product;
    }

    /**
     * Enregistre un formulaire valide sur un article existant, et fait ce qui en decoule.
     *
     * @param ?CourseCategory $previousCategory famille de l'article avant le formulaire
     * @param bool            $hadType          l'article avait un type de produit avant le formulaire
     * @param bool            $redoVerified     refaire aussi la repartition des operations verifiees (confirmation explicite; faux au rejeu des actions sans reseau)
     *
     * @return array{lines: int, receipts: int, kept: int, verified: int, failed: int, reason: ?string} ce qui a suivi sur les tickets confirmes
     */
    public function update(User $user, CourseProduct $product, FormInterface $form, ?CourseCategory $previousCategory, bool $hadType, bool $redoVerified = false): array
    {
        // La sous-categorie d'avant le formulaire, telle qu'elle est en base (rien pour un article neuf).
        $previousSub = $this->entityManager->getUnitOfWork()->getOriginalEntityData($product)['subcategory'] ?? null;
        $this->productManager->save($user, $product, $form->getData());
        $this->productManager->applyBrand($product, (string) ($form->get('brand')->getData() ?? ''));
        $chosen = !$hadType && $product->getCategory() !== $previousCategory;
        if (!$hadType && !$chosen && $product->getCategory() !== null && $product->getSubcategory() !== null && $product->getSubcategory() !== $previousSub) {
            // Une sous-categorie modifiee seule est aussi une saisie manuelle: exclue des traitements automatiques.
            $product->setCategoryByUser(true);
        }
        if ($chosen) {
            // Famille saisie manuellement: exclue de la recherche automatique.
            $product->setCategoryByUser(true);
        }
        // S'il rejoint un type qui a deja des articles, il en prend la famille et la sous-categorie.
        $this->organizer->assign($user, $product, (string) ($form->get('usualName')->getData() ?? ''));
        $this->entityManager->flush();
        $this->organizer->organize($user);
        // La famille choisie ici pour un article sans type est reportee sur ses tickets confirmes et sur leurs
        // operations. Une famille heritee d'un type ne reecrit pas les tickets passes.
        $followed = $chosen && $product->getGroup() === null
            ? $this->follower->followProductCategories($user, [['product' => $product, 'from' => $previousCategory]], $redoVerified)
            : ['lines' => 0, 'receipts' => 0, 'kept' => 0, 'verified' => 0, 'failed' => 0, 'reason' => null];
        $this->entityManager->flush();

        return $followed;
    }

    /**
     * Tickets confirmes et operations verifiees qu'un formulaire valide ferait suivre, avant de l'enregistrer (meme
     * condition que update(): une famille choisie pour un article sans type).
     *
     * @return array{receipts: int, verified: list<\App\Entity\CourseReceipt>, operations: int}
     */
    public function verifiedReceipts(User $user, CourseProduct $product, FormInterface $form, bool $hadType): array
    {
        $category = $form->has('category') ? $form->get('category')->getData() : null;
        if ($hadType || !$category instanceof CourseCategory || trim((string) ($form->get('usualName')->getData() ?? '')) !== '') {
            return ['receipts' => 0, 'verified' => [], 'operations' => 0];
        }

        return $this->follower->verifiedReceipts($user, [['product' => $product, 'from' => $product->getCategory(), 'to' => $category]]);
    }

    /** @return array<string, CourseCategory> familles en service, par nom */
    private function categoryChoices(User $user): array
    {
        $choices = [];
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $choices[$category->getName()] = $category;
        }

        return $choices;
    }
}
