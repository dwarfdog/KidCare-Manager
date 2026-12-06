<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Form\CourseProductType;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\Ai\CourseProductResearchLauncher;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseProductCategoryFollower;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Produits tels que les tickets les ont crees: vue detaillee, propositions de fusion, recherche par Claude,
 * classement dans les familles, creation, modification, fusion et archivage. Le catalogue par nom usuel
 * (« Mes courses », fiche d'un produit) est dans CourseShopController et CourseCardController.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseProductController extends AbstractCourseController
{
    /** Vue detaillee: un produit par ligne, tel que les tickets l'ont cree. */
    #[Route('/products/detail', name: 'products_detail', methods: ['GET'])]
    public function productsDetail(Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseReceiptLineRepository $lineRepository, CourseProductOrganizer $organizer): Response
    {
        $all = $this->sortedProducts($productRepository);
        // Recherche et categorie se font ici, pas dans le navigateur: la page n'affiche qu'une tranche de produits (affichage seulement, memes donnees).
        $query = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('cat', ''));
        $fold = static function (string $text): string {
            $text = function_exists('transliterator_transliterate') ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text) : mb_strtolower($text);

            return $text;
        };
        $categories = [];
        foreach ($all as $product) {
            $categories[$product->getCategory() !== null ? $product->getCategory()->getName() : 'Sans catégorie'] = true;
        }
        $categories = array_keys($categories);
        sort($categories);
        $needle = $fold($query);
        $products = array_values(array_filter($all, function (CourseProduct $product) use ($needle, $category, $fold, $productManager, $organizer): bool {
            $categoryName = $product->getCategory() !== null ? $product->getCategory()->getName() : 'Sans catégorie';
            if ($category !== '' && $categoryName !== $category) {
                return false;
            }

            return $needle === '' || str_contains($fold($productManager->name($product) . ' ' . $organizer->usualName($product) . ' ' . $organizer->brand($product)), $needle);
        }));
        $perPage = 50;
        $matching = count($products);
        $pages = max(1, (int) ceil($matching / $perPage));
        $page = min($pages, max(1, (int) $request->query->get('page', 1)));

        return $this->render('courses/products_detail.html.twig', [
            'products' => array_slice($products, ($page - 1) * $perPage, $perPage),
            'productCount' => count($all),
            'matching' => $matching,
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
            'q' => $query,
            'cat' => $category,
            'categories' => $categories,
            'unclassifiedCount' => count(array_filter($all, static fn (CourseProduct $product): bool => $product->isUnclassified())),
            'productManager' => $productManager,
            'organizer' => $organizer,
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    /** Rapprochements proposes: deux fiches qui semblent etre le meme article, a accepter ou a refuser. */
    #[Route('/products/suggestions', name: 'product_suggestions', methods: ['GET'])]
    public function productSuggestions(CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductManager $productManager, CourseProductOrganizer $organizer, CourseReceiptLineRepository $lineRepository): Response
    {
        return $this->render('courses/product_suggestions.html.twig', [
            'suggestions' => $suggestionRepository->findPendingForUser($this->getUser()),
            'productManager' => $productManager,
            'organizer' => $organizer,
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    #[Route('/products/suggestions/{publicId}/{decision}', name: 'product_suggestion_decide', requirements: ['decision' => 'accept|refuse'], methods: ['POST'])]
    public function productSuggestionDecide(string $publicId, string $decision, Request $request, CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductOrganizer $organizer, EntityManagerInterface $entityManager): Response
    {
        $suggestion = $suggestionRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($suggestion === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('courses_suggestion_' . $suggestion->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        if ($decision === 'accept') {
            if ($organizer->accept($this->getUser(), $suggestion)) {
                $this->addFlash('success', 'Les deux fiches sont réunies : les achats de la première sont repris par la seconde.');
            } else {
                $this->addFlash('info', 'Cette proposition n\'avait plus d\'objet : une des deux fiches a été archivée ou réunie entre-temps. Rien n\'a été changé.');
            }
        } else {
            $organizer->refuse($suggestion);
            $this->addFlash('info', 'Proposition refusée : ces deux fiches restent séparées et ne seront plus proposées.');
        }
        $entityManager->flush();

        return $this->redirectToRoute('app_courses_product_suggestions');
    }

    /** Lance a part la recherche par Claude de tous les produits jamais recherches. */
    #[Route('/products/research', name: 'products_research', methods: ['POST'])]
    public function productsResearch(Request $request, CourseProductResearcher $researcher, CourseProductResearchLauncher $launcher): Response
    {
        if (!$this->isCsrfTokenValid('courses_products_research', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        if (!$researcher->isConfigured()) {
            $this->addFlash('error', 'La clé de l\'API Claude n\'est pas posée : la recherche est éteinte.');
        } elseif ($launcher->launchAll($this->getUser())) {
            $this->addFlash('info', 'Recherche lancée : les produits reçoivent leur nom usuel au fur et à mesure. Rechargez cette page dans quelques minutes.');
        } else {
            $this->addFlash('error', 'La recherche n\'a pas pu être lancée à part sur cette machine. Lancez la commande app:courses:research-products.');
        }

        return $this->redirectToRoute('app_courses_products');
    }

    /** Recherche tout de suite un produit avec Claude (la page attend le resultat). */
    #[Route('/products/{publicId}/research', name: 'product_research', methods: ['POST'])]
    public function productResearch(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductResearcher $researcher): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if (!$this->isCsrfTokenValid('courses_product_research_' . $product->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        if (!$researcher->isConfigured()) {
            $this->addFlash('error', 'La clé de l\'API Claude n\'est pas posée : la recherche est éteinte.');
        } else {
            $summary = $researcher->research($this->getUser(), [$product]);
            foreach ($researcher->errors() as $error) {
                $this->addFlash('error', $error);
            }
            if ($summary['named'] > 0) {
                $this->addFlash('success', sprintf('Produit recherché. Coût estimé : %s $.', number_format($summary['cost'], 2, ',', ' ')));
            } elseif ($summary['products'] > 0) {
                $this->addFlash('warning', 'Claude n\'a pas su dire avec assez d\'assurance ce qu\'est ce produit : rien n\'a été changé. Donnez-lui un nom usuel vous-même.');
            }
        }

        return $this->redirectToRoute($product->isArchived() ? 'app_courses_products' : 'app_courses_product_edit', $product->isArchived() ? [] : ['publicId' => $product->getPublicId()]);
    }

    /**
     * Classer d'un coup les produits ranges dans "Autres" (ou sans categorie). Les tickets confirmes
     * suivent, et la repartition de leurs operations dans la Banque est refaite.
     */
    #[Route('/products/classify', name: 'products_classify', methods: ['GET', 'POST'])]
    public function productsClassify(
        Request $request,
        CourseProductRepository $productRepository,
        CourseProductManager $productManager,
        CourseCategoryRepository $categoryRepository,
        CourseProductCategoryFollower $follower,
        CourseReceiptLineRepository $lineRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $pending = array_values(array_filter($this->sortedProducts($productRepository), static fn (CourseProduct $product): bool => $product->isUnclassified()));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_products_classify', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $chosen = (array) $request->request->all('category');
            $changes = [];
            foreach ($pending as $product) {
                $category = isset($chosen[$product->getPublicId()]) && $chosen[$product->getPublicId()] !== '' ? $categoryRepository->findOneForUserByPublicId($this->getUser(), (string) $chosen[$product->getPublicId()]) : null;
                if ($category !== null && $category !== $product->getCategory()) {
                    $changes[] = ['product' => $product, 'from' => $product->getCategory()];
                    // Une categorie choisie ici est celle de l'utilisateur: la recherche ne la remplacera pas.
                    $product->setCategory($category)->setCategoryByUser(true);
                }
            }
            $followed = $follower->followProductCategories($this->getUser(), $changes);
            $entityManager->flush();
            $this->addFlash($changes !== [] ? 'success' : 'info', $changes !== []
                ? sprintf('%d produit(s) classé(s). %d ligne(s) de ticket ont suivi ; la répartition des opérations de %d ticket(s) a été refaite dans la Banque.', count($changes), $followed['lines'], $followed['receipts'])
                : 'Aucune catégorie choisie : rien n\'a changé.');
            $this->warnUnfollowed($followed);

            return $this->redirectToRoute('app_courses_products_classify');
        }

        return $this->render('courses/products_classify.html.twig', [
            'products' => $pending,
            'productManager' => $productManager,
            'categories' => $categoryRepository->findActiveForUser($this->getUser()),
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    #[Route('/products/new', name: 'product_new', methods: ['GET', 'POST'])]
    public function productNew(Request $request, CourseProductManager $productManager, CourseCategoryRepository $categoryRepository, CourseProductOrganizer $organizer, BankEncryptionService $encryption, EntityManagerInterface $entityManager): Response
    {
        // « Créer la fiche du produit » depuis le lecteur de code-barres: le code lu est deja dans le formulaire.
        $initial = ['defaultUnit' => CourseProduct::UNIT_PIECE];
        $compareState = $productManager->comparisonState(null);
        $barcode = preg_replace('/\D+/', '', (string) $request->query->get('barcode', '')) ?? '';
        if (\App\Service\Course\CourseBarcodeLookup::valid($barcode)) {
            $initial['barcode'] = $barcode;
        }
        $form = $this->createForm(CourseProductType::class, $initial, [
            'category_choices' => $this->categoryChoices($categoryRepository),
            'compare_state' => $compareState,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $product = $productManager->save($this->getUser(), new CourseProduct(), $form->getData());
            $organizer->assign($this->getUser(), $product, (string) ($form->get('usualName')->getData() ?? ''));
            $productManager->applyComparison($product, (string) $form->get('compareUnit')->getData(), $compareState['shown']);
            $brand = trim((string) ($form->get('brand')->getData() ?? ''));
            $product->setEncryptedBrand($brand !== '' ? $encryption->encrypt($brand) : null);
            // Un produit cree a la main porte la categorie choisie par l'utilisateur.
            $product->setCategoryByUser($product->getCategory() !== null);
            $entityManager->flush();
            $this->addFlash('success', 'Le produit a été créé.');

            return $this->redirectToRoute('app_courses_products');
        }

        return $this->render('courses/product_form.html.twig', ['title' => 'Nouveau produit', 'form' => $form]);
    }

    #[Route('/products/{publicId}/edit', name: 'product_edit', methods: ['GET', 'POST'])]
    public function productEdit(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseCategoryRepository $categoryRepository, CourseProductCategoryFollower $follower, CourseProductOrganizer $organizer, CourseProductResearcher $researcher, BankEncryptionService $encryption, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        $previousCategory = $product->getCategory();
        $compareState = $productManager->comparisonState($product);
        $form = $this->createForm(CourseProductType::class, [
            'name' => $productManager->name($product),
            'usualName' => $organizer->usualName($product),
            'brand' => $organizer->brand($product),
            'category' => $product->getCategory(),
            'defaultUnit' => $product->getDefaultUnit(),
            'packageQuantity' => $product->getPackageQuantity(),
            'contentUnit' => $product->getContentUnit(),
            'barcode' => $product->getBarcode(),
            'germanName' => $productManager->germanName($product),
        ], [
            'category_choices' => $this->categoryChoices($categoryRepository),
            'known_barcode' => $product->getBarcode(),
            'compare_state' => $compareState,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $productManager->save($this->getUser(), $product, $form->getData());
            $organizer->assign($this->getUser(), $product, (string) ($form->get('usualName')->getData() ?? ''));
            // Le choix explicite de l'unite s'applique au nom usuel obtenu, apres le passage de l'unite de l'article.
            $productManager->applyComparison($product, (string) $form->get('compareUnit')->getData(), $compareState['shown']);
            $brand = trim((string) ($form->get('brand')->getData() ?? ''));
            $product->setEncryptedBrand($brand !== '' ? $encryption->encrypt($brand) : null);
            if ($product->getCategory() !== $previousCategory) {
                // Une categorie choisie ici est celle de l'utilisateur: la recherche ne la remplacera pas.
                $product->setCategoryByUser(true);
            }
            $entityManager->flush();
            $organizer->organize($this->getUser());
            // La nouvelle categorie est reportee sur les tickets confirmes et sur leurs operations.
            $followed = $follower->followProductCategories($this->getUser(), [['product' => $product, 'from' => $previousCategory]]);
            $entityManager->flush();
            $this->addFlash('success', 'Le produit a été modifié.' . ($followed['lines'] > 0 ? sprintf(' %d ligne(s) de ticket ont suivi sa nouvelle catégorie ; la répartition des opérations de %d ticket(s) a été refaite dans la Banque.', $followed['lines'], $followed['receipts']) : ''));
            $this->warnUnfollowed($followed);

            return $this->redirectToRoute('app_courses_products');
        }

        return $this->render('courses/product_form.html.twig', [
            'title' => 'Modifier le produit',
            'form' => $form,
            'product' => $product,
            'others' => array_values(array_filter($this->sortedProducts($productRepository), static fn (CourseProduct $other): bool => $other !== $product)),
            'productManager' => $productManager,
            'researchConfigured' => $researcher->isConfigured(),
        ]);
    }

    /** Fusionne ce produit dans un autre: ses achats, ses libelles de ticket et ses offres passent a l'autre. */
    #[Route('/products/{publicId}/merge', name: 'product_merge', methods: ['POST'])]
    public function productMerge(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if (!$this->isCsrfTokenValid('courses_product_merge_' . $product->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $target = $productRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('target'));
        if ($target === null || $target === $product || $target->isArchived()) {
            $this->addFlash('error', 'Choisissez le produit à garder.');

            return $this->redirectToRoute('app_courses_product_edit', ['publicId' => $product->getPublicId()]);
        }
        $moved = $productManager->merge($this->getUser(), $product, $target);
        $entityManager->flush();
        $this->addFlash('success', sprintf('« %s » est fusionné dans « %s » : %d achat(s) repris. Les prochains tickets portant ses libellés iront au produit gardé.', $productManager->name($product), $productManager->name($target), $moved));

        return $this->redirectToRoute('app_courses_analytics', ['product' => $target->getPublicId()]);
    }

    #[Route('/products/{publicId}/archive', name: 'product_archive', methods: ['POST'])]
    public function productArchive(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_product_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $productManager->archive($this->getUser(), $this->productOr404($publicId, $productRepository));
        $entityManager->flush();
        $this->addFlash('warning', 'Le produit a été archivé.');

        return $this->redirectToRoute('app_courses_products');
    }

    /**
     * Dit quand la Banque a refuse de refaire la repartition de certains tickets: ils sont laisses tels quels.
     *
     * @param array{failed: int, reason: ?string} $followed
     */
    private function warnUnfollowed(array $followed): void
    {
        if ($followed['failed'] > 0) {
            $this->addFlash('warning', sprintf('%d ticket(s) confirmé(s) n\'ont pas suivi : la Banque a refusé de refaire la répartition de leur opération (%s). Leurs lignes gardent leur catégorie d\'avant.', $followed['failed'], rtrim((string) $followed['reason'], '.')));
        }
    }

    private function productOr404(string $publicId, CourseProductRepository $repository): CourseProduct
    {
        $product = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$product instanceof CourseProduct) {
            throw $this->createNotFoundException();
        }

        return $product;
    }

    private function categoryChoices(CourseCategoryRepository $categoryRepository): array
    {
        $choices = [];
        foreach ($categoryRepository->findActiveForUser($this->getUser()) as $category) {
            $choices[$category->getName()] = $category;
        }

        return $choices;
    }
}
