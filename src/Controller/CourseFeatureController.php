<?php

namespace App\Controller;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseImportProfile;
use App\Form\CourseCategoryType;
use App\Form\CourseImportProfileType;
use App\Repository\CourseAttachmentRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseImportProfileRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankChoiceProvider;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseBankFallback;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Fonctionnalites secondaires du module Courses: categories, profils d'import CSV/XLSX et telechargement des pieces
 * jointes de tickets. Les tickets, magasins et produits ont chacun leur controleur: CourseReceiptController,
 * CourseStoreController, CourseProductController.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseFeatureController extends AbstractController
{
    /**
     * Reponses a « refaire la répartition des tickets confirmés ? », quand la categorie de la Banque d'une famille
     * change.
     */
    private const SPLITS_REDO = \App\Service\Course\CourseReceiptReviewService::SPLIT_REDO;
    private const SPLITS_KEEP = \App\Service\Course\CourseReceiptReviewService::SPLIT_KEEP;

    #[Route('/categories', name: 'categories', methods: ['GET'])]
    public function categories(CourseCategoryRepository $categoryRepository, \App\Repository\CourseSubcategoryRepository $subcategoryRepository, \App\Service\Course\CourseCatalog $catalog, CourseBankFallback $bankFallback, CourseCategorySeeder $seeder): Response
    {
        $subcategories = [];
        foreach ($subcategoryRepository->findActiveForUser($this->getUser()) as $sub) {
            $subcategories[$sub->getCategory()?->getId()][] = $sub;
        }
        // Ce qui est range dans chaque famille: ses types de produit et, a part, les articles qui n'ont pas de type.
        // Une sous-categorie n'a qu'un nombre, les deux ensemble.
        $catalogue = $catalog->build($this->getUser());
        $counts = [];
        foreach ($catalogue['families'] as $family) {
            $counts[$family['category']->getId()] = ['types' => 0, 'untyped' => 0, 'subs' => array_map(static fn (array $sub): int => $sub['count'], $family['subs'])];
        }
        foreach ($catalogue['entries'] as $entry) {
            if ($entry['family'] !== null) {
                ++$counts[$catalogue['families'][$entry['family']]['category']->getId()][$entry['named'] ? 'types' : 'untyped'];
            }
        }

        return $this->render('courses/categories.html.twig', [
            'categories' => $categoryRepository->findActiveForUser($this->getUser()),
            'subcategories' => $subcategories,
            'counts' => $counts,
            'bankQuestion' => $bankFallback->question($this->getUser()),
            'bankCategories' => $bankFallback->choices($this->getUser()),
            'pendingFamilies' => $seeder->pending($this->getUser()),
        ]);
    }

    /**
     * Definit la categorie de la Banque prise par defaut; le rattachement des familles est optionnel (champ
     * « families »).
     */
    #[Route('/bank-default', name: 'bank_default', methods: ['POST'])]
    public function bankDefault(Request $request, CourseBankFallback $bankFallback, CourseCategoryRepository $categoryRepository, CourseProductCategoryFollower $follower, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_bank_default', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $category = $bankFallback->choice($this->getUser(), $request->request->getString('bankCategory'));
        if ($category === null) {
            $this->addFlash('error', 'Choisissez une catégorie de dépense en service dans la Banque. Rien n\'a été changé.');
        } elseif ($bankFallback->question($this->getUser()) === null) {
            $this->addFlash('info', 'La catégorie par défaut est déjà choisie. Rien n\'a été changé.');
        } else {
            $count = $bankFallback->choose($this->getUser(), $category, $request->request->getBoolean('families'));
            $entityManager->flush();
            $this->addFlash('success', sprintf('La catégorie « %s » de la Banque est maintenant prise par défaut%s.', $category->getName(), $count > 0 ? FrenchCount::format(' ; %d famille(s) y {est|sont} rattachée(s)', $count) : ''));
            if ($count > 0) {
                $this->sayKeptSplits($category, $categoryRepository, $follower);
            }
        }

        return $this->redirectToRoute('app_courses_categories');
    }

    /**
     * Rattache une famille fournie a la categorie de la Banque choisie, et l'ajoute au compte si elle en est absente.
     */
    #[Route('/bank-family', name: 'bank_family', methods: ['POST'])]
    public function bankFamily(Request $request, CourseBankFallback $bankFallback, CourseCategorySeeder $seeder, CourseCategoryRepository $categoryRepository, CourseProductCategoryFollower $follower, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_bank_family', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $family = $request->request->getString('family');
        $category = $bankFallback->choice($this->getUser(), $request->request->getString('bankCategory'));
        if ($category === null) {
            $this->addFlash('error', 'Choisissez une catégorie de dépense en service dans la Banque. Rien n\'a été changé.');
        } elseif (!$seeder->attach($this->getUser(), $family, $category)) {
            $this->addFlash('info', 'Cette famille est déjà rattachée. Rien n\'a été changé.');
        } else {
            $entityManager->flush();
            $this->addFlash('success', sprintf('La famille « %s » est maintenant rattachée à « %s » de la Banque.', $family, $category->getName()));
            $this->sayKeptSplits($category, $categoryRepository, $follower);
        }

        return $this->redirectToRoute('app_courses_categories');
    }

    #[Route('/categories/new', name: 'category_new', methods: ['GET', 'POST'])]
    public function categoryNew(Request $request, BankChoiceProvider $bankChoices, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(CourseCategoryType::class, (new CourseCategory())->setColor('#ea580c')->setIcon('shopping-basket'), [
            'bank_category_choices' => $bankChoices->expenseCategories($this->getUser()),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $category = $form->getData();
            $category->setUser($this->getUser());
            $entityManager->persist($category);
            $entityManager->flush();
            $this->addFlash('success', 'La famille a été créée.');

            return $this->redirectToRoute('app_courses_categories');
        }

        return $this->render('courses/category_form.html.twig', ['title' => 'Nouvelle famille', 'form' => $form]);
    }

    #[Route('/categories/{publicId}/edit', name: 'category_edit', methods: ['GET', 'POST'])]
    public function categoryEdit(string $publicId, Request $request, CourseCategoryRepository $categoryRepository, BankChoiceProvider $bankChoices, CourseProductCategoryFollower $follower, EntityManagerInterface $entityManager): Response
    {
        $category = $this->categoryOr404($publicId, $categoryRepository);
        $before = $category->getParentCategory();
        // La categorie actuelle reste proposee, meme archivee: elle n'est jamais remplacee sans un choix.
        $form = $this->createForm(CourseCategoryType::class, $category, ['bank_category_choices' => $bankChoices->expenseCategories($this->getUser(), $before)]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $changed = $category->getParentCategory() !== $before;
            $concerned = $changed ? $follower->familyReceipts($this->getUser(), $category) : null;
            $answer = $request->request->getString('splits');
            if ($concerned !== null && $concerned['redo'] !== [] && !in_array($answer, [self::SPLITS_REDO, self::SPLITS_KEEP], true)) {
                // Rien n'est enregistre tant que la question n'a pas de reponse: la saisie reste dans le formulaire.
                $entityManager->refresh($category);

                return $this->render('courses/category_form.html.twig', ['title' => 'Modifier la famille', 'form' => $form, 'category' => $category, 'question' => $concerned, 'gap' => null]);
            }
            $entityManager->flush();
            $this->addFlash('success', 'La famille a été modifiée.');
            if ($concerned !== null && $answer === self::SPLITS_REDO) {
                $this->redoSplits($category, $follower, $entityManager);
            }
            if ($changed) {
                $this->sayKeptSplits($category->getParentCategory(), $categoryRepository, $follower, $category);
            }

            return $this->redirectToRoute('app_courses_categories');
        }

        return $this->render('courses/category_form.html.twig', [
            'title' => 'Modifier la famille',
            'form' => $form,
            'category' => $category,
            'question' => null,
            'gap' => $form->isSubmitted() ? null : $follower->familyReceipts($this->getUser(), $category),
        ]);
    }

    /** Refait dans la Banque, a la demande, la repartition des tickets d'une famille dont le rattachement a change. */
    #[Route('/categories/{publicId}/redo-splits', name: 'category_redo_splits', methods: ['POST'])]
    public function categoryRedoSplits(string $publicId, Request $request, CourseCategoryRepository $categoryRepository, CourseProductCategoryFollower $follower, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_category_redo_splits_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $this->redoSplits($this->categoryOr404($publicId, $categoryRepository), $follower, $entityManager);

        return $this->redirectToRoute('app_courses_category_edit', ['publicId' => $publicId]);
    }

    private function redoSplits(CourseCategory $category, CourseProductCategoryFollower $follower, EntityManagerInterface $entityManager): void
    {
        $count = $follower->redoFamily($this->getUser(), $category);
        $entityManager->flush();
        $this->addFlash($count > 0 ? 'success' : 'info', $count > 0
            ? FrenchCount::format('La répartition par catégorie de %d ticket(s) confirmé(s) a été refaite dans la Banque.', $count)
            : 'Aucune répartition n\'était à refaire dans la Banque.');
        foreach ($follower->notices() as $notice) {
            $this->addFlash('warning', $notice);
        }
    }

    /**
     * Annonce les tickets confirmes qui gardent dans la Banque leur repartition d'avant un nouveau rattachement.
     *
     * @param CourseCategory|null $only cette famille seulement; null: toutes celles rattachees a $bank
     */
    private function sayKeptSplits(?BankCategory $bank, CourseCategoryRepository $categoryRepository, CourseProductCategoryFollower $follower, ?CourseCategory $only = null): void
    {
        foreach ($only !== null ? [$only] : $categoryRepository->findActiveForUser($this->getUser()) as $family) {
            if ($family->getParentCategory() !== $bank) {
                continue;
            }
            $concerned = $follower->familyReceipts($this->getUser(), $family);
            $count = count($concerned['redo']) + count($concerned['byHand']) + count($concerned['verified']);
            if ($count > 0) {
                $this->addFlash('info', FrenchCount::format('Famille « %s » : %d ticket(s) confirmé(s) {garde|gardent} dans la Banque {sa|leur} répartition d\'avant ce changement. La page de cette famille et celle de chaque ticket le disent.', $family->getName(), $count));
            }
        }
    }

    #[Route('/categories/{publicId}/archive', name: 'category_archive', methods: ['POST'])]
    public function categoryArchive(string $publicId, Request $request, CourseCategoryRepository $categoryRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_category_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $this->categoryOr404($publicId, $categoryRepository)->archive();
        $entityManager->flush();
        $this->addFlash('warning', 'La famille a été archivée.');

        return $this->redirectToRoute('app_courses_categories');
    }

    #[Route('/import-profiles', name: 'import_profiles', methods: ['GET'])]
    public function importProfiles(CourseImportProfileRepository $profileRepository): Response
    {
        return $this->render('courses/import_profiles.html.twig', [
            'profiles' => $profileRepository->findAllForUser($this->getUser()),
        ]);
    }

    #[Route('/import-profiles/new', name: 'import_profile_new', methods: ['GET', 'POST'])]
    public function importProfileNew(Request $request, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(CourseImportProfileType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $mapping = array_filter([
                'label' => $data['mappingLabel'] ?? '',
                'quantity' => $data['mappingQuantity'] ?? '',
                'unit' => $data['mappingUnit'] ?? '',
                'unitPrice' => $data['mappingUnitPrice'] ?? '',
                'total' => $data['mappingTotal'] ?? '',
            ], static fn (string $v) => $v !== '');

            $profile = (new CourseImportProfile())
                ->setUser($this->getUser())
                ->setName((string) $data['name'])
                ->setMapping($mapping);

            $entityManager->persist($profile);
            $entityManager->flush();
            $this->addFlash('success', 'Le profil d\'import a été créé.');

            return $this->redirectToRoute('app_courses_import_profiles');
        }

        return $this->render('courses/import_profile_form.html.twig', ['form' => $form]);
    }

    #[Route('/import-profiles/{publicId}/delete', name: 'import_profile_delete', methods: ['POST'])]
    public function importProfileDelete(string $publicId, Request $request, CourseImportProfileRepository $profileRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_import_profile_delete_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $profile = $profileRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($profile === null) {
            throw $this->createNotFoundException();
        }

        $entityManager->remove($profile);
        $entityManager->flush();
        $this->addFlash('warning', 'Le profil d\'import a été supprimé.');

        return $this->redirectToRoute('app_courses_import_profiles');
    }

    #[Route('/receipts/{receiptPublicId}/attachments/{publicId}/download', name: 'attachment_download', methods: ['GET'])]
    public function attachmentDownload(string $receiptPublicId, string $publicId, CourseAttachmentRepository $attachmentRepository, CourseReceiptRepository $receiptRepository, CourseAttachmentManager $attachmentManager): Response
    {
        $receipt = $receiptRepository->findOneForUserByPublicId($this->getUser(), $receiptPublicId);
        $attachment = $attachmentRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($receipt === null || $attachment === null || $attachment->getReceipt() !== $receipt || $attachment->isArchived()) {
            throw $this->createNotFoundException();
        }

        try {
            $content = $attachmentManager->content($attachment);
        } catch (\RuntimeException) {
            $this->addFlash('error', 'Le fichier original de ce ticket est introuvable ou illisible sur le serveur : il ne peut pas être téléchargé.');

            return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
        }
        $filename = $attachmentManager->originalName($attachment);
        $response = new Response($content);
        $response->headers->set('Content-Type', $attachment->getMimeType());
        $response->headers->set('Content-Length', (string) $attachment->getSizeBytes());
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $filename !== '' ? $filename : 'ticket',
            $this->asciiFilenameFallback($filename !== '' ? $filename : 'ticket'),
        ));

        return $response;
    }

    private function categoryOr404(string $publicId, CourseCategoryRepository $repository): CourseCategory
    {
        $category = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$category instanceof CourseCategory) {
            throw $this->createNotFoundException();
        }

        return $category;
    }

    private function asciiFilenameFallback(string $filename): string
    {
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);
        $fallback = trim((string) $fallback, '._-');

        return $fallback !== '' ? $fallback : 'telechargement';
    }
}
