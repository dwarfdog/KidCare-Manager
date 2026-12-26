<?php

namespace App\Controller;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseProductMergeSuggestion;
use App\Form\CourseProductType;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\BankOperationsWrite;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseOrder;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\Ai\CourseProductResearchLauncher;
use App\Service\Course\CourseProductEditor;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CourseReturn;
use App\Service\Course\CourseSuggestionView;
use App\Service\Course\CourseUnits;
use App\Service\Course\CourseVariants;
use App\Service\Course\Offline\CourseReceivedActions;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Produits tels que les tickets les ont crees: vue detaillee, propositions de fusion, recherche par Claude,
 * classement dans les familles, creation, modification, fusion et suppression. Le catalogue par type de produit
 * (« Mes courses », fiche d'un produit) est dans CourseShopController et CourseCardController.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseProductController extends AbstractCourseController
{
    use FreesSession;

    /** Vue detaillee: un produit par ligne, tel que les tickets l'ont cree. */
    #[Route('/products/detail', name: 'products_detail', methods: ['GET'])]
    public function productsDetail(Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseReceiptLineRepository $lineRepository, CourseProductOrganizer $organizer, CourseArticles $articles, CourseCatalog $catalog, CourseVariants $variants): Response
    {
        $all = $this->sortedProducts($productRepository);
        // La page recoit toute la liste en donnees legeres (« index ») et la cherche, la trie et la decoupe elle-meme,
        // sans retour au serveur (assets/controllers/course_detail_controller.js). Le serveur ecrit la premiere tranche
        // demandee: elle s'affiche tout de suite, et la page reste lisible sans JavaScript (recherche alors au texte
        // exact).
        $query = trim((string) $request->query->get('q', ''));
        $category = trim((string) $request->query->get('cat', ''));
        $fold = static function (string $text): string {
            $text = function_exists('transliterator_transliterate') ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text) : mb_strtolower($text);

            return $text;
        };
        $categories = [];
        foreach ($all as $product) {
            $categories[$product->getCategory() !== null ? $product->getCategory()->getName() : 'Sans famille'] = true;
        }
        // Meme ordre des familles que partout: de A a Z, « Autres » en dernier (« Sans famille » tout a la fin).
        $categories = CourseOrder::sort(array_keys(array_diff_key($categories, ['Sans famille' => true])), static fn (string $name): string => $name);
        if ($all !== [] && count(array_filter($all, static fn (CourseProduct $product): bool => $product->getCategory() === null)) > 0) {
            $categories[] = 'Sans famille';
        }
        $purchases = $lineRepository->countConfirmedByProduct($this->getUser());
        $lineCounts = $lineRepository->countAllByProduct($this->getUser());
        $lastDates = $lineRepository->lastPurchaseByProduct($this->getUser());
        $texts = $catalog->searchIndex($this->getUser());
        $usual = [];
        foreach ($catalog->build($this->getUser())['entries'] as $entry) {
            $usual += array_column($entry['articles'], 'usual', 'id');
        }
        $rows = array_map(static function (CourseProduct $product) use ($productManager, $organizer, $articles, $purchases, $lineCounts, $lastDates, $texts, $usual): array {
            $last = $lastDates[$product->getId()] ?? null;

            return [
                'id' => $product->getPublicId(),
                'key' => CourseReturn::keyOf($product),
                'name' => $productManager->name($product),
                'type' => (string) $organizer->usualName($product),
                'marks' => implode(' · ', array_filter([$organizer->brand($product), $articles->precision($product)])),
                'family' => $product->getCategory() !== null ? $product->getCategory()->getName() : 'Sans famille',
                'unit' => CourseUnits::label($product->getDefaultUnit()),
                'pack' => $articles->pack($product),
                'barcode' => (string) $product->getBarcode(),
                'purchases' => $purchases[$product->getId()] ?? 0,
                'usual' => $usual[$product->getPublicId()] ?? false,
                'last' => $last !== null ? $last->format('Y-m-d') : '',
                'lines' => $lineCounts[$product->getId()] ?? 0,
                'extra' => $texts[$product->getPublicId()] ?? '',
            ];
        }, $all);
        // Les declinaisons d'un meme produit se suivent, sous un titre (« variant », le meme pour tout le groupe).
        $groups = array_merge(...array_values($variants->shown($this->getUser())));
        $headOf = [];
        foreach ($groups as $group) {
            $headOf += array_fill_keys($group['ids'], array_diff_key($group, ['ids' => true]));
        }
        $rows = array_map(static fn (array $row): array => $row + (isset($headOf[$row['id']]) ? ['variant' => $headOf[$row['id']]] : []), CourseVariants::together(array_values($rows), $groups));
        $needle = $fold($query);
        $shown = array_values(array_filter($rows, static fn (array $row): bool => ($category === '' || $row['family'] === $category)
            && ($needle === '' || str_contains($fold($row['name'] . ' ' . $row['type'] . ' ' . $row['marks'] . ' ' . $row['extra']), $needle))));
        $perPage = 50;
        $matching = count($shown);
        $pages = max(1, (int) ceil($matching / $perPage));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        return $this->render('courses/products_detail.html.twig', [
            'rows' => array_slice($shown, ($page - 1) * $perPage, $perPage),
            'index' => $rows,
            'productCount' => count($all),
            'matching' => $matching,
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
            'q' => $query,
            'cat' => $category,
            'categories' => $categories,
            'unclassifiedCount' => count(array_filter($all, static fn (CourseProduct $product): bool => $product->isUnclassified())),
        ]);
    }

    /**
     * Rapprochements proposes: deux fiches qui se ressemblent, une paire a la fois (« Paire 3 sur 32 »). Quatre
     * reponses: meme article (reunir), declinaison differente, format different, rien a voir; « Passer » montre la
     * paire suivante sans rien enregistrer (?paire=...): la paire passee revient apres les autres. Le contenu de chaque
     * fiche se corrige sur place.
     */
    #[Route('/products/suggestions', name: 'product_suggestions', methods: ['GET'])]
    public function productSuggestions(Request $request, CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductOrganizer $organizer, CourseSuggestionView $suggestionView): Response
    {
        $place = self::suggestionPlace($suggestionRepository->findPendingForUser($this->getUser()), (string) $request->query->get('paire', ''));
        $suggestion = $place['suggestion'];

        return $this->render('courses/product_suggestions.html.twig', $place + [
            'view' => $suggestion !== null ? $suggestionView->pairs($this->getUser(), [$suggestion])[$suggestion->getPublicId()] : null,
            'organizer' => $organizer,
        ]);
    }

    /**
     * Une seule paire, sans la page autour: rendue apres la correction d'un contenu, pour la remettre a jour sur place.
     */
    #[Route('/products/suggestions/{publicId}', name: 'product_suggestion_pair', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['GET'])]
    public function productSuggestionPair(string $publicId, Request $request, CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductOrganizer $organizer, CourseSuggestionView $suggestionView): Response
    {
        // Seulement une paire en attente de ce compte dont les deux fiches sont en service.
        $place = self::suggestionPlace($suggestionRepository->findPendingForUser($this->getUser()), $publicId);
        $suggestion = $place['suggestion'];
        if ($suggestion === null || $suggestion->getPublicId() !== $publicId) {
            throw $this->createNotFoundException();
        }
        $saved = (string) $request->query->get('saved', '');

        return $this->render('courses/_suggestion_pair.html.twig', $place + [
            'view' => $suggestionView->pairs($this->getUser(), [$suggestion])[$suggestion->getPublicId()],
            'saved' => in_array($saved, ['product', 'target'], true) ? $saved : '',
            'organizer' => $organizer,
        ]);
    }

    /**
     * Corrige le contenu du paquet d'une des deux fiches d'une paire (champ « side »: « product », la fiche reprise, ou
     * « target », la fiche gardee), sans quitter la page: la paire est rendue a nouveau, avec le prix recalcule. Les
     * cases montrent ce que la fiche sait: une case videe retire l'information, comme sur le formulaire du produit.
     */
    #[Route('/products/suggestions/{publicId}/content', name: 'product_suggestion_content', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    public function productSuggestionContent(string $publicId, Request $request, CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductManager $productManager, EntityManagerInterface $entityManager): Response
    {
        $suggestion = $suggestionRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($suggestion === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('courses_suggestion_' . $suggestion->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $fields = $request->request;
        $side = (string) $fields->get('side', '');
        if (!in_array($side, ['product', 'target'], true)) {
            throw $this->createNotFoundException();
        }
        $product = $side === 'target' ? $suggestion->getTarget() : $suggestion->getProduct();
        $error = null;
        if (!$suggestion->isPending() || $product === null || $product->isArchived()) {
            $error = 'Cette proposition n\'est plus en attente : le contenu n\'a pas été modifié.';
        }
        foreach (['unitCount' => 'Le nombre d\'unités', 'unitQuantity' => 'Le contenu d\'une unité'] as $field => $what) {
            $typed = trim((string) $fields->get($field, ''));
            if ($error === null && $typed !== '' && round(CourseNumbers::tryParse($typed) ?? 0.0, 3) <= 0) {
                $error = $what . ' doit être un nombre plus grand que zéro (« ' . $typed . ' » n\'en est pas un). Rien n\'a été changé.';
            }
        }
        // Sans script, la page revient sur la meme paire.
        $here = $this->generateUrl('app_courses_product_suggestions', ['paire' => $suggestion->getPublicId()]);
        if ($error !== null || $product === null) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['error' => $error], 422);
            }
            $this->addFlash('error', (string) $error);

            return $this->redirect($here);
        }
        $changed = $productManager->applyContent($product, (string) $fields->get('unitCount', ''), (string) $fields->get('unitQuantity', ''), (string) $fields->get('contentUnit', ''));
        $entityManager->flush();
        if ($request->isXmlHttpRequest()) {
            // La paire seule, relue dans une requete neuve: contenus, message et prix sont ceux d'apres
            // l'enregistrement.
            return $this->redirectToRoute('app_courses_product_suggestion_pair', ['publicId' => $suggestion->getPublicId(), 'saved' => $side], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash($changed ? 'success' : 'info', $changed ? 'Contenu enregistré. Le prix de la fiche est recalculé.' : 'Le contenu de cette fiche n\'a pas changé.');

        return $this->redirect($here);
    }

    #[Route('/products/suggestions/{publicId}/{decision}', name: 'product_suggestion_decide', requirements: ['decision' => 'accept|variant|format|refuse'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function productSuggestionDecide(string $publicId, string $decision, Request $request, CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductOrganizer $organizer, CourseSuggestionView $suggestionView, EntityManagerInterface $entityManager): Response
    {
        $suggestion = $suggestionRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($suggestion === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('courses_suggestion_' . $suggestion->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        // Apres une reponse, la page montre la paire qui suivait celle-ci (lue avant que celle-ci quitte la liste).
        $place = self::suggestionPlace($suggestionRepository->findPendingForUser($this->getUser()), $suggestion->getPublicId());
        $next = $place['suggestion'] === $suggestion ? $place['next'] : '';
        $onward = $this->generateUrl('app_courses_product_suggestions', array_filter(['paire' => $next]));
        if (!$suggestion->isPending()) {
            $this->addFlash('info', 'Cette proposition a déjà reçu une réponse. Rien n\'a été changé.');

            return $this->redirect($onward);
        }
        [$source, $target] = [$suggestion->getProduct(), $suggestion->getTarget()];
        if ($decision === 'accept') {
            // Deux contenus connus et differents: la reunion ne se fait que sur une confirmation explicite.
            $contents = $source !== null && $target !== null && !$source->isArchived() && !$target->isArchived() ? $suggestionView->contents($source, $target) : null;
            if ($contents !== null && $contents['confirm'] && !$request->request->getBoolean('confirm_contents')) {
                $this->addFlash('error', sprintf('Les deux fiches n\'ont pas le même contenu (« %s » et « %s ») : cochez la case de confirmation avant de les réunir. Rien n\'a été changé.', $contents['source'], $contents['target']));

                return $this->redirectToRoute('app_courses_product_suggestions', ['paire' => $suggestion->getPublicId()]);
            }
            if ($organizer->accept($this->getUser(), $suggestion)) {
                $this->addFlash('success', 'Les deux fiches sont réunies : les achats de la première sont repris par la seconde.');
            } else {
                $this->addFlash('info', 'Cette proposition n\'avait plus d\'objet : une des deux fiches a été archivée ou réunie entre-temps. Rien n\'a été changé.');
            }
        } elseif ($decision === 'variant') {
            $organizer->keepApart($suggestion, CourseProductMergeSuggestion::STATUS_VARIANT);
            $this->addFlash('info', 'Noté : ce sont deux déclinaisons du même produit. Les deux articles restent, chacun avec ses prix et ses promotions, et la paire ne sera plus proposée.');
        } elseif ($decision === 'format') {
            $organizer->keepApart($suggestion, CourseProductMergeSuggestion::STATUS_FORMAT);
            $this->addFlash('info', 'Noté : c\'est le même produit en deux formats. Les deux articles restent et la paire ne sera plus proposée.');
        } else {
            $organizer->refuse($suggestion);
            $this->addFlash('info', 'Noté : ces deux fiches n\'ont rien à voir. Elles restent séparées et la paire ne sera plus proposée.');
        }
        $entityManager->flush();

        return $this->redirect($onward);
    }

    /**
     * La paire a montrer parmi celles en attente, sa place (« 3 sur 32 ») et la suivante. Les paires se suivent en
     * rond: apres la derniere vient la premiere, si bien qu'une paire passee revient apres toutes les autres.
     *
     * @param array<int, CourseProductMergeSuggestion> $pending en attente, dans l'ordre de la page
     *
     * @return array{suggestion: ?CourseProductMergeSuggestion, position: int, total: int, next: string} next: vide quand il n'y a pas d'autre paire
     */
    private static function suggestionPlace(array $pending, string $wanted): array
    {
        $pending = array_values($pending);
        $index = 0;
        foreach ($pending as $rank => $suggestion) {
            if ($suggestion->getPublicId() === $wanted) {
                $index = $rank;
            }
        }
        $total = count($pending);

        return ['suggestion' => $pending[$index] ?? null, 'position' => $total > 0 ? $index + 1 : 0, 'total' => $total, 'next' => $total > 1 ? $pending[($index + 1) % $total]->getPublicId() : ''];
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
            $this->addFlash('info', 'Recherche lancée : les articles reçoivent leur type de produit au fur et à mesure. Rechargez cette page dans quelques minutes.');
            $aside = $researcher->setAside($this->getUser());
            if ($aside !== null) {
                $this->addFlash('warning', $aside);
            }
        } else {
            $this->addFlash('error', 'La recherche n\'a pas pu être lancée à part sur cette machine. Lancez la commande app:courses:research-products.');
        }

        return $this->redirectToRoute('app_courses_products');
    }

    /** Recherche tout de suite un produit avec Claude (la page attend le resultat). */
    #[Route('/products/{publicId}/research', name: 'product_research', methods: ['POST'])]
    public function productResearch(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductResearcher $researcher, CourseQueue $queue): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if (!$this->isCsrfTokenValid('courses_product_research_' . $product->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $back = $this->redirectToRoute($product->isArchived() ? 'app_courses_products' : 'app_courses_product_edit', $product->isArchived() ? [] : array_filter(['publicId' => $product->getPublicId(), 'back' => $this->backUrl($request)]));
        if (!$researcher->isConfigured()) {
            $this->addFlash('error', 'La clé de l\'API Claude n\'est pas posée : la recherche est éteinte.');
        } else {
            $this->freeSession($request);
            // Une seule recherche payante a la fois par compte: double clic, autre onglet, ou recherche en cours dans
            // la file.
            $lock = $queue->taskLock('research_' . (int) $product->getUser()?->getId());
            if (!$lock->acquire()) {
                $this->addFlash('info', 'Une recherche ou un rangement par Claude est déjà en cours pour votre compte : rien n\'a été demandé en double. Rechargez la page dans un instant.');

                return $back;
            }
            try {
                $summary = $researcher->research($this->getUser(), [$product]);
            } finally {
                $lock->release();
            }
            foreach ($researcher->errors() as $error) {
                $this->addFlash('error', $error);
            }
            if ($summary['verified'] > 0) {
                $this->addFlash('info', FrenchCount::format('%d opération(s) vérifiée(s) {garde|gardent} {sa|leur} répartition par catégorie dans la Banque, alors que la famille de cet article a changé. La page du ticket montre la différence et permet de la refaire d\'après le ticket.', $summary['verified']));
            }
            $this->warnUnfollowed(['verified' => 0] + $summary);
            if ($summary['named'] > 0) {
                $this->addFlash('success', sprintf('Article recherché. Coût estimé : %s.', FrenchNumber::money($summary['cost'], 2, '$')));
            } elseif ($summary['products'] > 0) {
                $this->addFlash('warning', 'Claude n\'a pas su dire avec assez d\'assurance ce qu\'est cet article : rien n\'a été changé. Donnez-lui un type de produit vous-même.');
            }
        }

        return $back;
    }

    /**
     * Classer d'un coup les produits ranges dans "Autres" (ou sans categorie). Les tickets confirmes
     * suivent, et la repartition de leurs operations dans la Banque est refaite.
     */
    #[Route('/products/classify', name: 'products_classify', methods: ['GET', 'POST'])]
    public function productsClassify(
        Request $request,
        CourseProductRepository $productRepository,
        CourseCategoryRepository $categoryRepository,
        CourseProductCategoryFollower $follower,
        CourseReceiptLineRepository $lineRepository,
        CourseProductOrganizer $organizer,
        EntityManagerInterface $entityManager,
        CourseCatalog $catalog,
    ): Response {
        $pending = array_values(array_filter($this->sortedProducts($productRepository), static fn (CourseProduct $product): bool => $product->isUnclassified()));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_products_classify', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $chosen = (array) $request->request->all('category');
            // La famille d'un type vaut pour tous ses articles: la premiere choisie ici pour un article d'un type est
            // celle du type. Les tickets confirmes suivent pour chaque article de cette page qui change de famille;
            // ceux des articles du type deja classes ailleurs ne sont pas reecrits.
            $families = array_map(static fn (CourseProduct $product): ?CourseCategory => $product->getCategory(), $pending);
            $typeFamilies = [];
            foreach ($pending as $product) {
                $category = isset($chosen[$product->getPublicId()]) && $chosen[$product->getPublicId()] !== '' ? $categoryRepository->findOneForUserByPublicId($this->getUser(), RequestText::of($chosen[$product->getPublicId()])) : null;
                $type = $product->getGroup() !== null && !$product->getGroup()->isArchived() ? $product->getGroup() : null;
                $category = $type !== null ? ($typeFamilies[spl_object_id($type)] ?? $category) : $category;
                if ($category !== null && $category !== $product->getCategory()) {
                    // Categorie saisie manuellement: la recherche par Claude ne la remplace pas.
                    $product->setCategory($category)->setSubcategory(null)->setCategoryByUser(true);
                }
                if ($type !== null && $category !== null && !isset($typeFamilies[spl_object_id($type)])) {
                    $typeFamilies[spl_object_id($type)] = $category;
                    $organizer->classify(array_filter($organizer->members($type), static fn (CourseProduct $other): bool => $other !== $product && $other->getCategory() !== $category), $category, null, true);
                }
            }
            $changes = [];
            foreach ($pending as $index => $product) {
                if ($product->getCategory() !== $families[$index]) {
                    $changes[] = ['product' => $product, 'from' => $families[$index]];
                }
            }
            $answer = $request->request->getString('splits');
            if (!in_array($answer, [CourseReceiptReviewService::SPLIT_REDO, CourseReceiptReviewService::SPLIT_KEEP], true)) {
                $question = $follower->verifiedReceipts($this->getUser(), array_map(static fn (array $change): array => $change + ['to' => $change['product']->getCategory()], $changes));
                if ($question['operations'] > 0) {
                    // Rien n'est enregistre tant que la question n'a pas de reponse: les familles choisies restent dans
                    // la page.
                    $page = $this->renderView('courses/products_classify.html.twig', [
                        'products' => $pending,
                        'searchTexts' => $catalog->searchIndex($this->getUser()),
                        'categories' => $categoryRepository->findActiveForUser($this->getUser()),
                        'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
                        'question' => $question,
                        'chosen' => array_filter($chosen, is_string(...)),
                    ]);
                    $entityManager->clear();

                    return new Response($page);
                }
            }
            $followed = $follower->followProductCategories($this->getUser(), $changes, $answer === CourseReceiptReviewService::SPLIT_REDO);
            $entityManager->flush();
            $this->addFlash($changes !== [] ? 'success' : 'info', $changes !== []
                ? FrenchCount::format('%d article(s) classé(s).', count($changes)) . self::followedLines($followed, '')
                : 'Aucune famille choisie : rien n\'a changé.');
            $this->warnUnfollowed($followed);

            return $this->redirectToRoute('app_courses_products_classify', array_filter(['q' => (string) $request->query->get('q', '')]));
        }


        return $this->render('courses/products_classify.html.twig', [
            'products' => $pending,
            'searchTexts' => $catalog->searchIndex($this->getUser()),
            'categories' => $categoryRepository->findActiveForUser($this->getUser()),
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    #[Route('/products/new', name: 'product_new', methods: ['GET', 'POST'])]
    public function productNew(Request $request, CourseProductGroupRepository $groupRepository, CourseProductOrganizer $organizer, CourseProductEditor $editor, EntityManagerInterface $entityManager): Response
    {
        // « Créer la fiche du produit » depuis le lecteur de code-barres: le code lu est deja dans le formulaire.
        $initial = ['defaultUnit' => CourseProduct::UNIT_PIECE];
        $barcode = preg_replace('/\D+/', '', (string) $request->query->get('barcode', '')) ?? '';
        if (\App\Service\Course\CourseBarcodeLookup::valid($barcode)) {
            $initial['barcode'] = $barcode;
        }
        // « Nouvel article de ce type » depuis la fiche d'un type: le type est deja pose, donc sa famille, sa
        // sous-categorie et son unite de comparaison aussi.
        $type = trim((string) $request->query->get('type', '')) !== '' ? $groupRepository->findOneForUserByPublicId($this->getUser(), (string) $request->query->get('type')) : null;
        $type = $type !== null && !$type->isArchived() ? $type : null;
        if ($type !== null) {
            $initial['usualName'] = $organizer->groupName($type);
        }
        $back = $this->backUrl($request);
        // Meme formulaire et memes suites que le rejeu des actions faites sans reseau (CourseProductEditor).
        $form = $editor->newForm($this->getUser(), $initial, $type === null);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $product = $editor->create($this->getUser(), $form);
            $entityManager->flush();
            $this->addFlash('success', 'L\'article a été créé.');

            return $back !== null ? $this->redirect(CourseReturn::to($back, $product)) : $this->redirectToRoute('app_courses_products');
        }

        return $this->render('courses/product_form.html.twig', [
            'title' => $type !== null ? 'Nouvel article de type « ' . $organizer->groupName($type) . ' »' : 'Nouvel article',
            'form' => $form,
            'back' => $back,
            'typeNames' => $organizer->usualNames($this->getUser()),
            'typeState' => $type !== null ? $this->typeState($type, $organizer) : null,
        ]);
    }

    #[Route('/products/{publicId}/edit', name: 'product_edit', methods: ['GET', 'POST'])]
    public function productEdit(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseProductOrganizer $organizer, CourseProductResearcher $researcher, CourseProductEditor $editor, CourseCatalog $catalog, CourseArticles $articles, CourseSuggestionView $suggestionView): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        $previousCategory = $product->getCategory();
        $type = $product->getGroup() !== null && !$product->getGroup()->isArchived() ? $product->getGroup() : null;
        $back = $this->backUrl($request);
        // Meme formulaire et memes suites que le rejeu des actions faites sans reseau (CourseProductEditor).
        $form = $editor->editForm($this->getUser(), $product);
        $form->handleRequest($request);
        $question = null;
        $answer = '';

        if ($form->isSubmitted() && $form->isValid()) {
            // Rien n'est enregistre tant que la question sur les operations verifiees n'a pas de reponse.
            $answer = $request->request->getString('splits');
            $question = in_array($answer, [CourseReceiptReviewService::SPLIT_REDO, CourseReceiptReviewService::SPLIT_KEEP], true) ? null : $editor->verifiedReceipts($this->getUser(), $product, $form, $type !== null);
        }
        if ($form->isSubmitted() && $form->isValid() && ($question === null || $question['operations'] === 0)) {
            $followed = $editor->update($this->getUser(), $product, $form, $previousCategory, $type !== null, $answer === CourseReceiptReviewService::SPLIT_REDO);
            $this->addFlash('success', 'L\'article a été modifié.' . self::followedLines($followed, ' sa nouvelle famille'));
            $this->warnUnfollowed($followed);

            return $back !== null ? $this->redirect(CourseReturn::to($back, $product)) : $this->redirectToRoute('app_courses_products');
        }

        // Retour d'une fusion a confirmer: l'article a garder est deja choisi, avec sa demande de confirmation.
        $mergeInto = $request->query->get('fusion') !== null ? $productRepository->findOneForUserByPublicId($this->getUser(), (string) $request->query->get('fusion')) : null;
        $mergeInto = $mergeInto !== null && $mergeInto !== $product && !$mergeInto->isArchived() ? $mergeInto : null;

        return $this->render('courses/product_form.html.twig', [
            'title' => 'Modifier l\'article',
            'form' => $form,
            'question' => $question,
            // « Retour » et « Annuler » ramenent aussi a ce produit dans la liste.
            'back' => $back !== null ? CourseReturn::to($back, $product) : null,
            'product' => $product,
            'lineCount' => $productManager->lineCount($product),
            'typeNames' => $organizer->usualNames($this->getUser()),
            'typeState' => $type !== null ? $this->typeState($type, $organizer) : null,
            'offContent' => $this->offContent($request, $product, $articles),
            'others' => array_values(array_filter($this->sortedProducts($productRepository), static fn (CourseProduct $other): bool => $other !== $product)),
            'searchTexts' => $catalog->searchIndex($this->getUser()),
            'researchConfigured' => $researcher->isConfigured(),
            'merge' => $mergeInto !== null ? ['target' => $mergeInto, 'contents' => $suggestionView->contents($product, $mergeInto)] : null,
        ]);
    }

    /**
     * Le contenu qu'Open Food Facts vient de donner pour cet article (CourseExternalController::enrich()), montre une
     * seule fois.
     *
     * @return array<string, mixed>|null
     */
    private function offContent(Request $request, CourseProduct $product, CourseArticles $articles): ?array
    {
        $read = $request->isMethod('GET') ? $request->getSession()->get(CourseExternalController::OFF_CONTENT) : null;
        if (!is_array($read) || ($read['product'] ?? null) !== $product->getPublicId()) {
            return null;
        }
        $request->getSession()->remove(CourseExternalController::OFF_CONTENT);

        return $articles->suggested($product, $read['content'], $read['count'], 'Open Food Facts');
    }

    /** Fusionne ce produit dans un autre: ses achats, ses libelles de ticket et ses offres passent a l'autre. */
    #[Route('/products/{publicId}/merge', name: 'product_merge', methods: ['POST'])]
    #[BankOperationsWrite]
    public function productMerge(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseArticles $articles, CourseSuggestionView $suggestionView, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if (!$this->isCsrfTokenValid('courses_product_merge_' . $product->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $target = $productRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('target'));
        if ($target === null || $target === $product || $target->isArchived()) {
            $this->addFlash('error', 'Choisissez l\'article à garder.');

            return $this->redirectToRoute('app_courses_product_edit', array_filter(['publicId' => $product->getPublicId(), 'back' => $this->backUrl($request)]));
        }
        // Deux contenus connus et differents: meme confirmation que sur « Rapprochements proposés », donnee pour cet
        // article precis.
        $contents = $suggestionView->contents($product, $target);
        if ($contents['confirm'] && $request->request->get('confirm_contents') !== $target->getPublicId()) {
            $this->addFlash('error', sprintf('Les deux fiches n\'ont pas le même contenu (« %s » et « %s ») : cochez la case de confirmation avant de les réunir. Rien n\'a été changé.', $contents['source'], $contents['target']));

            return $this->redirectToRoute('app_courses_product_edit', array_filter(['publicId' => $product->getPublicId(), 'fusion' => $target->getPublicId(), 'back' => $this->backUrl($request), '_fragment' => 'fusion']));
        }
        [$name, $kept] = [$articles->label($product), $articles->label($target)];
        $moved = $productManager->merge($this->getUser(), $product, $target);
        $entityManager->flush();
        $this->addFlash('success', trim(FrenchCount::format('« %s » est fusionné dans « %s » : %d achat(s) repris. Les prochains tickets portant ses libellés iront à l\'article gardé. %s', $name, $kept, $moved, $contents['kept'])));

        // Venu d'une liste: retour a cette liste, sur le produit garde. Sinon, ses prix.
        $back = $this->backUrl($request);

        return $back !== null ? $this->redirect(CourseReturn::to($back, $target)) : $this->redirectToRoute('app_courses_analytics', ['product' => $target->getPublicId()]);
    }

    #[Route('/products/{publicId}/archive', name: 'product_archive', methods: ['POST'])]
    #[BankOperationsWrite]
    public function productArchive(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_product_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $productManager->archive($this->getUser(), $this->productOr404($publicId, $productRepository));
        $entityManager->flush();
        $this->addFlash('warning', 'L\'article a été archivé.');

        return $this->redirectToRoute('app_courses_products');
    }

    /**
     * « Supprimer » un produit: archive s'il figure sur un ticket (ses tickets et ses prix restent, il se
     * retablit depuis les Archives), supprime pour de bon s'il n'a jamais ete achete. Depuis une fiche
     * (requete de la page), la reponse dit quelle fiche montrer ensuite.
     */
    #[Route('/products/{publicId}/delete', name: 'product_delete', methods: ['POST'])]
    #[BankOperationsWrite]
    public function productDelete(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseCatalog $catalog, CourseArticles $articles, EntityManagerInterface $entityManager, CourseReceivedActions $received): Response
    {
        $token = (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-Token'));
        if (!$this->isCsrfTokenValid('courses_product_delete_' . $publicId, $token) && !$this->isCsrfTokenValid(CourseShopController::CSRF, $token)) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }

        return $received->once($this->getUser(), $request, 'product.delete', fn (): Response => $this->removeProduct($publicId, $request, $productRepository, $productManager, $catalog, $articles, $entityManager));
    }

    private function removeProduct(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseCatalog $catalog, CourseArticles $articles, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if ($product->isArchived()) {
            throw $this->createNotFoundException();
        }
        $name = $articles->label($product);
        $group = $product->getGroup();
        $cardKey = CourseReturn::keyOf($product);
        $removed = $productManager->remove($this->getUser(), $product);
        $entityManager->flush();
        $message = $removed === CourseProductManager::REMOVED_DELETED
            ? sprintf('« %s » a été supprimé définitivement : il n\'apparaissait sur aucun ticket.', $name)
            : sprintf('« %s » a été archivé : il apparaît sur des tickets, qui restent intacts avec son historique de prix. Il se rétablit depuis les Archives.', $name);
        if ($request->isXmlHttpRequest()) {
            // La fiche du type reste a montrer tant qu'il lui reste un article.
            $key = $group !== null && !$group->isArchived() ? 'g' . $group->getPublicId() : null;
            $catalog->reset();

            $key = $key !== null && $catalog->entry($this->getUser(), $key) !== null ? $key : null;
            if ($request->request->getBoolean('flash')) {
                // La fiche en page complete est relue: le message y est affiche.
                $this->addFlash('warning', $message);
            }

            return $this->json(['ok' => true, 'removed' => $removed, 'message' => $message, 'key' => $key, 'gone' => $key === null, 'redirect' => $this->generateUrl('app_courses_products')]);
        }
        $this->addFlash('warning', $message);
        $back = $this->backUrl($request);

        return $back !== null ? $this->redirect(CourseReturn::to($back, $product, $cardKey)) : $this->redirectToRoute('app_courses_products_detail');
    }

    /**
     * Retablit un produit archive (depuis les Archives): son type de produit revient avec lui s'il avait ete archive
     * faute d'article.
     */
    #[Route('/products/{publicId}/restore', name: 'product_restore', methods: ['POST'])]
    public function productRestore(string $publicId, Request $request, CourseProductRepository $productRepository, CourseArticles $articles, CourseProductOrganizer $organizer, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_product_restore_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $product = $this->productOr404($publicId, $productRepository);
        if ($product->isArchived()) {
            $organizer->restore($this->getUser(), $product);
            $entityManager->flush();
            $type = $organizer->usualName($product);
            $this->addFlash('success', sprintf('« %s » est rétabli dans le catalogue%s.', $articles->label($product), $type !== null ? ', dans le type « ' . $type . ' »' : ', sans type de produit'));
        }

        return $this->redirectToRoute('app_archives');
    }

    /**
     * Lignes de tickets passees dans la nouvelle famille; la repartition des operations n'est citee que si une au
     * moins a ete refaite.
     *
     * @param array{lines: int, receipts: int, ...} $followed
     */
    private static function followedLines(array $followed, string $family): string
    {
        if ($followed['lines'] === 0) {
            return '';
        }

        return FrenchCount::format(' %d ligne(s) de ticket {a|ont} suivi%s', $followed['lines'], $family)
            . ($followed['receipts'] > 0 ? FrenchCount::format(' ; la répartition des opérations de %d ticket(s) a été refaite dans la Banque', $followed['receipts']) : '') . '.';
    }

    /**
     * Dit quand la repartition de certains tickets n'a pas ete refaite dans la Banque: elle y avait ete modifiee, ou
     * son operation est verifiee, et elle est gardee; ou la Banque l'a refusee, et ces tickets sont laisses tels quels.
     *
     * @param array{kept: int, verified: int, failed: int, reason: ?string} $followed
     */
    private function warnUnfollowed(array $followed): void
    {
        foreach (CourseProductCategoryFollower::unfollowed($followed) as $notice) {
            $this->addFlash($notice['level'], $notice['text']);
        }
    }

    /**
     * Ce que le formulaire dit du type d'un article: son nom, sa fiche, et la famille qu'il donne a ses articles.
     *
     * @return array{name: string, key: string, family: ?string, sub: ?string, count: int, unit: ?string, label: ?string}
     *                                                                                        unit: reglage « Prix et unités » du type (kg, l, unit) ou null; label: nom de son unite quand il en a un
     */
    private function typeState(CourseProductGroup $type, CourseProductOrganizer $organizer): array
    {
        $members = $organizer->members($type);
        [$category, $sub] = CourseProductOrganizer::majority($members);

        return ['name' => $organizer->groupName($type), 'key' => 'g' . $type->getPublicId(), 'family' => $category?->getName(), 'sub' => $sub?->getName(), 'count' => count($members), 'unit' => $type->getCompareUnit(), 'label' => $type->getCompareUnit() === CourseProductGroup::COMPARE_UNIT && CourseUnits::isNamedUnit($type->getCompareLabel()) ? CourseUnits::countLabel($type->getCompareLabel()) : null];
    }

    /** Adresse ou revenir apres l'enregistrement (« back »): seulement une adresse de cette application. */
    private function backUrl(Request $request): ?string
    {
        $back = (string) ($request->query->get('back') ?? $request->request->get('back') ?? '');

        return preg_match('#^/(?![/\\\\])[^\s]*$#', $back) === 1 ? $back : null;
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
