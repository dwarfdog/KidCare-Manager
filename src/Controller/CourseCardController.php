<?php

namespace App\Controller;

use App\Entity\CoursePicture;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseSubcategory;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseChainRepository;
use App\Repository\CoursePictureRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCardSettings;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseChainRegistry;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CourseOrder;
use App\Service\Course\CoursePictureService;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseRebuy;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseTypedContent;
use App\Service\Course\CourseUnits;
use App\Service\Course\CourseStoreDeduplicator;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\External\CourseChainLogoService;
use App\Service\Course\External\CourseExternalException;
use App\Service\Course\Offline\CourseReceivedActions;
use App\Service\FrenchCount;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * La fiche d'un type de produit (ou d'un article sans type): prix par enseigne dans l'unite de comparaison, evolution,
 * articles et libelles de ticket. C'est le seul endroit ou se reglent l'unite de comparaison (bloc « Prix et unités »),
 * la famille et la sous-categorie d'un type, pour tous ses articles. La meme adresse rend la fiche seule quand la page
 * la demande pour sa fenetre (requete XMLHttpRequest), ou une page complete sinon. S'y ajoutent ce qui enrichit le
 * catalogue: photos, contenances a completer, sous-categories, logos.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseCardController extends AbstractController
{
    use FreesSession;

    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';
    private const KEY = '[gp][0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CourseProductRepository $products,
        private readonly CoursePictureService $pictures,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/card/{key}', name: 'card', requirements: ['key' => self::KEY], methods: ['GET'])]
    public function card(string $key, Request $request, CourseShelfPrices $shelfPrices, CourseProductOrganizer $organizer, CourseRebuy $rebuy): Response
    {
        $user = $this->getUser();
        $entry = $this->catalog->entry($user, $key) ?? throw $this->createNotFoundException('Fiche introuvable.');
        $catalog = $this->catalog->build($user);
        // Prix vus en rayon deja saisis pour les articles de cette fiche (pour retirer une erreur), et magasins
        // proposes.
        $articleNames = [];
        foreach ($entry['articles'] as $article) {
            $articleNames[(int) $article['product']->getId()] = $article['label'];
        }
        $shelf = [];
        foreach ($shelfPrices->recent($user, array_column($entry['articles'], 'product')) as $seen) {
            $storeId = (int) $seen->getStore()?->getId();
            if (isset($catalog['stores'][$storeId])) {
                $shelf[] = [
                    'id' => $seen->getId(),
                    'date' => $seen->getObservedOn(),
                    'store' => $catalog['stores'][$storeId]['name'],
                    'article' => $articleNames[(int) $seen->getProduct()?->getId()] ?? '',
                    'sold' => CourseUnits::sold($seen->getUnitPrice(), $seen->getUnit()),
                ];
            }
        }
        $shelfStores = array_values($catalog['stores']);
        usort($shelfStores, static fn (array $a, array $b): int => [!$a['usual']] <=> [!$b['usual']] ?: CourseOrder::compare($a['name'], $b['name']));

        return $this->render($request->isXmlHttpRequest() ? 'courses/_card.html.twig' : 'courses/card_page.html.twig', [
            'entry' => $entry,
            // « À racheter bientôt »: ou en est ce type (rythme, ecarte par l'utilisateur, famille exclue).
            'rebuy' => $rebuy->describe($user, $entry),
            'prices' => $this->catalog->chainPrices($user, $entry),
            'listed' => $this->catalog->cardArticles($user, $entry),
            'history' => $this->catalog->history($user, $entry),
            'family' => $entry['family'] !== null ? $catalog['families'][$entry['family']] : null,
            'chains' => $catalog['chains'],
            'shelf' => $shelf,
            'shelfStores' => $shelfStores,
            // Bloc « Prix et unités »: ce que devient un vrai dernier prix avec chacun des trois reglages.
            'examples' => $this->catalog->unitExamples($entry),
            'families' => $catalog['families'],
            'typeNames' => $organizer->usualNames($user),
            'lineCounts' => $this->lineCounts(array_column($entry['articles'], 'product')),
            // Ou revenir apres « Nouvel article de ce type » ou « Tous les réglages »: la page d'ou la fiche est
            // ouverte.
            'back' => $this->backOf($request),
            'shelfUntil' => (new \DateTimeImmutable('today'))->modify('+' . CourseShelfPrices::PROMO_DAYS . ' days')->format('Y-m-d'),
            'token' => $this->container->get('security.csrf.token_manager')->getToken(CourseShopController::CSRF)->getValue(),
        ]);
    }

    /**
     * Reglages d'une fiche, chacun envoye par son propre formulaire (seuls les champs presents sont appliques):
     *  - « name »: nom du type (les articles rejoignent ce type; s'il existe deja, les deux fiches n'en font qu'une);
     *  - « category » et « subcategory »: famille et sous-categorie de tous les articles du type. Les tickets
     *    deja confirmes et la Banque ne sont pas reecrits;
     *  - « compareUnit » (kg, l ou unit) et « compareLabel »: l'unite de comparaison, sur le type, ou sur
     *    l'article quand il n'a pas de type.
     */
    #[Route('/card/{key}/settings', name: 'card_settings', requirements: ['key' => self::KEY], methods: ['POST'])]
    public function settings(string $key, Request $request, CourseCardSettings $settings, CourseReceivedActions $received): Response
    {
        $this->guard($request);

        return $received->once($this->getUser(), $request, 'type.edit', fn (): JsonResponse => $this->saveSettings($key, $request, $settings), $key);
    }

    private function saveSettings(string $key, Request $request, CourseCardSettings $settings): JsonResponse
    {
        // Memes regles que le rejeu des actions faites sans reseau (CourseCardSettings).
        $result = $settings->apply($this->getUser(), $key, $request->request->all());
        if (!$result['found']) {
            throw $this->createNotFoundException('Fiche introuvable.');
        }
        if ($result['error'] !== null) {
            return $this->json(['error' => $result['error']], 422);
        }

        return $this->json(['ok' => true, 'key' => $result['key']]);
    }

    /**
     * « Ne plus proposer » ce type dans « À racheter bientôt » (hidden = 1), ou le proposer a nouveau (hidden = 0).
     * Demande le reseau: ce choix n'est pas garde sur l'appareil.
     */
    #[Route('/card/{key}/rebuy', name: 'card_rebuy', requirements: ['key' => 'g[0-9A-HJKMNP-TV-Z]{26}'], methods: ['POST'])]
    public function rebuy(string $key, Request $request): JsonResponse
    {
        $this->guard($request);
        $entry = $this->catalog->entry($this->getUser(), $key) ?? throw $this->createNotFoundException('Fiche introuvable.');
        $hidden = $request->getPayload()->getBoolean('hidden');
        if ($hidden !== ($entry['group']->getRebuyHiddenAt() !== null)) {
            $entry['group']->setRebuyHiddenAt($hidden ? new \DateTime() : null);
            $this->entityManager->flush();
        }

        return $this->json(['ok' => true, 'key' => $key, 'message' => $hidden
            ? '« ' . $entry['name'] . ' » ne sera plus proposé dans « À racheter bientôt ».'
            : '« ' . $entry['name'] . ' » peut à nouveau être proposé dans « À racheter bientôt ».']);
    }

    /**
     * Un article de la fiche, corrige sans la quitter: marque, precision, contenu du paquet (nombre d'unites ×
     * contenu d'une unite), et son type de produit (le changer deplace l'article vers un autre type).
     */
    #[Route('/card/{key}/article/{publicId}', name: 'card_article', requirements: ['key' => self::KEY, 'publicId' => self::ULID], methods: ['POST'])]
    public function article(string $key, string $publicId, Request $request, CourseProductOrganizer $organizer, CourseProductManager $productManager, CourseArticles $articles, CourseReceivedActions $received): Response
    {
        $this->guard($request);

        return $received->once($this->getUser(), $request, 'product.edit', fn (): JsonResponse => $this->saveArticle($key, $publicId, $request, $organizer, $productManager, $articles), $key);
    }

    private function saveArticle(string $key, string $publicId, Request $request, CourseProductOrganizer $organizer, CourseProductManager $productManager, CourseArticles $articles): JsonResponse
    {
        $user = $this->getUser();
        $entry = $this->catalog->entry($user, $key) ?? throw $this->createNotFoundException('Fiche introuvable.');
        $product = null;
        foreach ($entry['articles'] as $article) {
            if ($article['id'] === $publicId) {
                $product = $article['product'];
            }
        }
        if (!$product instanceof CourseProduct) {
            throw $this->createNotFoundException('Article introuvable.');
        }
        $fields = $request->request;
        if ($fields->has('brand')) {
            $productManager->applyBrand($product, mb_substr(trim((string) $fields->get('brand')), 0, 80));
        }
        if ($fields->has('precision')) {
            $articles->setPrecision($product, (string) $fields->get('precision'));
        }
        if ($fields->has('unitCount') || $fields->has('unitQuantity')) {
            foreach (['unitCount' => 'Le nombre d\'unités', 'unitQuantity' => 'Le contenu d\'une unité'] as $field => $what) {
                $typed = trim((string) $fields->get($field, ''));
                if ($typed !== '' && round(CourseNumbers::tryParse($typed) ?? 0.0, 3) <= 0) {
                    return $this->json(['error' => $what . ' doit être un nombre plus grand que zéro (« ' . $typed . ' » n\'en est pas un).'], 422);
                }
            }
            $productManager->applyContent($product, (string) $fields->get('unitCount', ''), (string) $fields->get('unitQuantity', ''), (string) $fields->get('contentUnit', ''));
        }
        if ($fields->has('type')) {
            $type = CourseProductOrganizer::cleanName((string) $fields->get('type'));
            if ($type !== (string) $organizer->usualName($product)) {
                // Il rejoint ce type (cree au besoin) et en prend la famille; un nom vide le laisse sans type.
                $organizer->assign($user, $product, $type);
            }
        }
        $this->entityManager->flush();
        $this->catalog->reset();
        // La fiche d'origine reste a l'ecran tant qu'elle a un article; sinon celle ou l'article est parti.
        $stay = $this->catalog->entry($user, $key) !== null ? $key : $this->catalog->keyOf($product);

        return $this->json(['ok' => true, 'key' => $stay]);
    }

    /** Photo d'une fiche (type de produit) ou d'un article: envoi d'un fichier, ou retrait. */
    #[Route('/card/{key}/picture', name: 'card_picture', requirements: ['key' => self::KEY], methods: ['POST'])]
    public function picture(string $key, Request $request): JsonResponse
    {
        $this->guard($request);
        $user = $this->getUser();
        $entry = $this->catalog->entry($user, $key) ?? throw $this->createNotFoundException('Fiche introuvable.');
        $article = trim((string) $request->request->get('article', ''));
        /** @var CourseProduct|CourseProductGroup|null $owner */
        $owner = $entry['group'];
        foreach ($entry['articles'] as $candidate) {
            if (($article !== '' && $candidate['id'] === $article) || ($article === '' && $owner === null)) {
                $owner = $candidate['product'];
                break;
            }
        }
        if ($owner === null) {
            throw $this->createNotFoundException('Fiche introuvable.');
        }
        if ($request->request->getBoolean('remove')) {
            $this->pictures->remove($user, $owner->getPictureRef());
            $owner->setPictureRef(null);
            $this->entityManager->flush();

            return $this->json(['ok' => true, 'key' => $key]);
        }
        $file = $request->files->get('picture');
        if (!$file instanceof UploadedFile) {
            return $this->json(['error' => 'Choisissez une image.'], 422);
        }
        try {
            $picture = $this->pictures->fromUpload($user, $file);
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }
        $this->pictures->remove($user, $owner->getPictureRef());
        $owner->setPictureRef($picture->getPublicId());
        $this->entityManager->flush();

        return $this->json(['ok' => true, 'key' => $key]);
    }

    #[Route('/pictures/{publicId}', name: 'picture', requirements: ['publicId' => CoursePicture::REFERENCE], methods: ['GET'])]
    public function show(string $publicId, CoursePictureRepository $pictures): Response
    {
        $picture = $pictures->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Image introuvable.');
        $response = new Response($picture->getBinary(), 200, ['Content-Type' => $picture->getMime(), 'X-Content-Type-Options' => 'nosniff']);
        // Une image ne change jamais sous le meme identifiant: le navigateur peut la garder.
        $response->setPrivate();
        $response->setMaxAge(2592000);
        $response->setImmutable();
        // Le cookie de session change a la connexion et a la deconnexion: une copie gardee ne sert plus a un autre
        // compte, meme dans un navigateur qui ignore Clear-Site-Data.
        $response->setVary('Cookie');

        return $response;
    }

    /**
     * Les articles dont le prix ne peut pas etre ramene a l'unite de comparaison de leur type, faute de
     * contenu ou de nombre d'unites: une ligne par article, a completer a la main. Les derniers achetes
     * sont en tete (jamais achetes: a la fin), dans le meme ordre d'une page a l'autre.
     */
    #[Route('/complete', name: 'complete', methods: ['GET', 'POST'])]
    public function complete(Request $request, CourseProductManager $productManager, \App\Service\Course\CoursePriceChecks $priceChecks, \App\Service\Course\CourseDeposits $deposits, CourseArticles $articles): Response
    {
        $user = $this->getUser();
        $refused = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
            }
            $saved = 0;
            foreach ((array) $request->request->all('rows') as $publicId => $row) {
                $product = is_array($row) ? $this->products->findOneForUserByPublicId($user, (string) $publicId) : null;
                if ($product === null || $product->isArchived()) {
                    continue;
                }
                $content = CourseTypedContent::read($row);
                if ($content['refused'] !== null) {
                    $refused[$product->getPublicId()] = CourseTypedContent::named($articles->label($product), $content['refused']);
                    continue;
                }
                $saved += $this->saveContent($productManager, $product, $row) ? 1 : 0;
            }
            $this->entityManager->flush();
            if ($request->isXmlHttpRequest()) {
                return $this->json(['ok' => $refused === [], 'saved' => $saved] + ($refused !== [] ? ['error' => CourseTypedContent::message($refused)] : []), $refused === [] ? 200 : 422);
            }
            if ($saved > 0 || $refused === []) {
                $this->addFlash($saved > 0 ? 'success' : 'warning', $saved > 0 ? FrenchCount::format('%d article(s) complété(s).', $saved) : 'Rien à enregistrer : remplissez au moins une ligne.');
            }
            if ($refused === []) {
                // Retour sur la meme page, la meme recherche, la meme famille et le meme tri.
                return $this->redirectToRoute('app_courses_complete', ['page' => max(1, $request->query->getInt('page', 1))] + array_filter(['q' => (string) $request->query->get('q', ''), 'tri' => (string) $request->query->get('tri', ''), 'famille' => (string) $request->query->get('famille', '')]));
            }
            $this->addFlash('error', CourseTypedContent::message($refused));
        }

        $rows = [];
        foreach ($this->catalog->build($user)['entries'] as $entry) {
            foreach ($entry['articles'] as $article) {
                if (!$article['missing']) {
                    continue;
                }
                $last = null;
                foreach ($article['prices'] as $price) {
                    if ($last === null || $price['date'] > $last['date']) {
                        $last = $price;
                    }
                }
                $rows[] = ['entry' => $entry, 'article' => $article, 'last' => $last];
            }
        }
        // Dernier achat le plus recent d'abord; les articles jamais achetes a la fin. L'ordre est fait ici, sur
        // toute la liste, avant le decoupage en pages.
        usort($rows, static function (array $a, array $b): int {
            [$dateA, $dateB] = [$a['article']['lastDate'], $b['article']['lastDate']];
            if (($dateA === null) !== ($dateB === null)) {
                return $dateA === null ? 1 : -1;
            }

            return $dateB <=> $dateA ?: CourseOrder::compare($a['entry']['name'], $b['entry']['name']) ?: CourseOrder::compare($a['article']['name'], $b['article']['name']);
        });

        // Une recherche a trouve des articles d'autres pages: leurs lignes seules.
        if ($request->isXmlHttpRequest() && $request->query->has('ids')) {
            $wanted = array_flip(array_slice(explode(',', (string) $request->query->get('ids')), 0, 40));
            $html = '';
            foreach ($rows as $row) {
                if (isset($wanted[$row['article']['id']])) {
                    $html .= $this->renderView('courses/_complete_row.html.twig', ['row' => $row, 'stores' => $this->catalog->build($user)['stores']]);
                }
            }

            return new Response($html);
        }

        // Affichage par tranches de 40 articles (les memes donnees, dans le meme ordre): la page serait sinon tres
        // lourde.
        $perPage = 40;
        $total = count($rows);
        // Le filtre par famille: seulement celles ou il reste des articles a completer, dans l'ordre du catalogue.
        $counts = array_count_values(array_map(static fn (array $row): string => $row['entry']['family'] ?? 'aucune', $rows));
        $families = array_values(array_map(static fn (array $family): array => ['id' => $family['id'], 'name' => $family['name'], 'icon' => $family['icon'], 'count' => $counts[$family['id']]], array_filter($this->catalog->build($user)['families'], static fn (array $family): bool => isset($counts[$family['id']]))));
        if (isset($counts['aucune'])) {
            $families[] = ['id' => 'aucune', 'name' => 'Sans famille', 'icon' => null, 'count' => $counts['aucune']];
        }
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));
        $shown = array_slice($rows, ($page - 1) * $perPage, $perPage);
        // Une ligne refusee est montree avec sa saisie, meme quand elle est d'une autre page.
        $elsewhere = array_diff_key($refused, array_flip(array_map(static fn (array $row): string => $row['article']['id'], $shown)));

        return $this->render('courses/complete.html.twig', [
            'rows' => [...array_filter($rows, static fn (array $row): bool => isset($elsewhere[$row['article']['id']])), ...$shown],
            'typed' => CourseTypedContent::shown($request->request->all('rows'), array_keys($refused)),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
            'families' => $families,
            // Seconde liste, « Prix à vérifier » (CoursePriceCheckController).
            'checks' => count($priceChecks->rows($user)),
            // Troisieme liste, « Consignes à valider » (CourseDepositController).
            'deposits' => count($deposits->proposals($user)),
            'stores' => $this->catalog->build($user)['stores'],
            // Toutes les lignes, en donnees legeres: la recherche et le filtre par famille portent sur toutes les
            // pages.
            'index' => array_map(static fn (array $row): array => ['key' => $row['article']['id'], 'family' => $row['entry']['family'] ?? 'aucune', 'name' => $row['entry']['name'] . ' ' . $row['article']['label'], 'extra' => implode(' ', CourseCatalog::searchTexts($row['article'], $productManager->germanName($row['article']['product'])))], $rows),
        ]);
    }

    #[Route('/categories/{publicId}/subcategories', name: 'subcategory_add', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function subcategoryAdd(string $publicId, Request $request, CourseCategoryRepository $categories, CourseSubcategoryRepository $subcategories): Response
    {
        $this->guard($request);
        $category = $categories->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Famille introuvable.');
        $name = trim((string) $request->request->get('name', ''));
        if ($name === '') {
            $this->addFlash('error', 'Donnez un nom à la sous-catégorie.');
        } else {
            $position = 0;
            foreach ($subcategories->findBy(['user' => $this->getUser(), 'category' => $category]) as $existing) {
                $position = max($position, $existing->getPosition() + 1);
            }
            $this->entityManager->persist((new CourseSubcategory())->setUser($this->getUser())->setCategory($category)->setName($name)->setPosition($position));
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Sous-catégorie « %s » ajoutée à « %s ».', $name, $category->getName()));
        }

        return $this->redirectToRoute('app_courses_categories');
    }

    #[Route('/subcategories/{publicId}', name: 'subcategory_edit', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function subcategoryEdit(string $publicId, Request $request, CourseSubcategoryRepository $subcategories): Response
    {
        $this->guard($request);
        $sub = $subcategories->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Sous-catégorie introuvable.');
        if ($request->request->getBoolean('archive')) {
            // Ses produits retournent dans leur famille, sans sous-categorie.
            foreach ($this->products->findBy(['user' => $this->getUser(), 'subcategory' => $sub]) as $product) {
                $product->setSubcategory(null);
            }
            $sub->archive();
            $this->addFlash('warning', sprintf('Sous-catégorie « %s » retirée : ses types de produit restent dans leur famille.', $sub->getName()));
        } elseif (trim((string) $request->request->get('name', '')) !== '') {
            $sub->setName((string) $request->request->get('name'));
            $this->addFlash('success', 'Sous-catégorie renommée.');
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('app_courses_categories');
    }

    /** Pose les sous-categories proposees, pour un compte qui n'en a aucune. */
    #[Route('/subcategories/seed', name: 'subcategory_seed', methods: ['POST'])]
    public function subcategorySeed(Request $request, CourseSubcategorySeeder $seeder): Response
    {
        $this->guard($request);
        $created = $seeder->seed($this->getUser());
        $this->addFlash($created > 0 ? 'success' : 'warning', $created > 0 ? sprintf('%d sous-catégories proposées ont été créées.', $created) : 'Vous avez déjà des sous-catégories : rien n\'a été ajouté.');

        return $this->redirectToRoute('app_courses_categories');
    }

    /**
     * Reunit un groupe de magasins en double surs: celui dont les identifiants sont envoyes, le magasin garde en
     * premier.
     */
    #[Route('/stores/tidy', name: 'stores_tidy', methods: ['POST'])]
    public function storesTidy(Request $request, CourseStoreDeduplicator $deduplicator): Response
    {
        $this->guard($request);
        $done = $deduplicator->apply($this->getUser(), array_values(array_filter($request->request->all('stores'), is_string(...))));
        $this->addFlash($done !== [] ? 'success' : 'warning', $done !== [] ? implode(' ', array_map(static fn (string $line): string => $line . '.', $done)) : 'Ces magasins ont changé entre-temps : rien n\'a été réuni. Vérifiez la liste ci-dessous.');

        return $this->redirectToRoute('app_courses_stores');
    }

    /** Cherche sur Wikimedia le logo des enseignes qui n'en ont pas. */
    #[Route('/chains/logos', name: 'chain_logos', methods: ['POST'])]
    public function chainLogos(Request $request, CourseChainLogoService $logos): Response
    {
        $this->guard($request);
        try {
            $this->freeSession($request);
            $result = $logos->fetchMissing($this->getUser(), true);
            $this->addFlash('success', sprintf('Logos trouvés : %s. %s', $result['found'] !== [] ? implode(', ', $result['found']) : 'aucun', $result['missing'] !== [] ? 'Sans logo : ' . implode(', ', $result['missing']) . ' (vous pouvez envoyer le vôtre).' : ''));
        } catch (CourseExternalException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_stores');
    }

    #[Route('/chains/{publicId}/logo', name: 'chain_logo', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function chainLogo(string $publicId, Request $request, CourseChainRepository $chains, CourseChainRegistry $registry): Response
    {
        $this->guard($request);
        $user = $this->getUser();
        $registry->sync($user);
        $chain = $chains->findOneForUserByPublicId($user, $publicId) ?? throw $this->createNotFoundException('Enseigne introuvable.');
        $file = $request->files->get('logo');
        if ($request->request->getBoolean('remove')) {
            $this->pictures->remove($user, $chain->getPictureRef());
            $chain->setPictureRef(null);
            $this->addFlash('warning', sprintf('Logo de %s retiré.', $chain->getName()));
        } elseif ($file instanceof UploadedFile) {
            try {
                $picture = $this->pictures->fromUpload($user, $file, CoursePictureService::LOGO_SIZE, true);
                $this->pictures->remove($user, $chain->getPictureRef());
                $chain->setPictureRef($picture->getPublicId());
                $this->addFlash('success', sprintf('Logo de %s enregistré.', $chain->getName()));
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        } else {
            $this->addFlash('error', 'Choisissez une image.');
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('app_courses_stores');
    }

    /**
     * Une ligne de « Articles à compléter »: nombre d'unites × contenu d'une unite + unite. Un champ laisse vide garde
     * ce que l'article savait deja. (Anciens noms encore acceptes: « count », et « quantity » + « unit » pour le
     * contenu total du paquet.)
     *
     * @param array<string, mixed> $row unitCount, unitQuantity, contentUnit
     */
    private function saveContent(CourseProductManager $productManager, CourseProduct $product, array $row): bool
    {
        $number = static fn (string $name): ?float => ($read = CourseNumbers::tryParse(RequestText::of($row[$name] ?? null))) !== null && $read > 0 ? $read : null;
        $count = $number('unitCount') ?? $number('count');
        $each = $number('unitQuantity');
        $unit = RequestText::of($row['contentUnit'] ?? null);
        if ($each === null && $number('quantity') !== null) {
            $packCount = $count ?? $product->getUnitCount();
            $each = $number('quantity') / ($packCount !== null && $packCount > 0 ? $packCount : 1.0);
            $unit = RequestText::of($row['unit'] ?? null);
        }
        if ($count === null && $each === null) {
            return false;
        }

        return $productManager->applyContent($product, $count, $each, $unit, true);
    }

    /**
     * Nombre de lignes de ticket de chaque article (tous tickets confondus): « Supprimer » archive un article
     * qui en a, et supprime pour de bon celui qui n'en a pas.
     *
     * @param list<CourseProduct> $products
     *
     * @return array<int, int> par identifiant de produit
     */
    private function lineCounts(array $products): array
    {
        if ($products === []) {
            return [];
        }
        $counts = [];
        $rows = $this->entityManager->createQuery(sprintf('SELECT IDENTITY(l.product) AS product, COUNT(l.id) AS n FROM %s l WHERE l.product IN (:products) GROUP BY l.product', CourseReceiptLine::class))
            ->setParameter('products', $products)->getArrayResult();
        foreach ($rows as $row) {
            $counts[(int) $row['product']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * La page d'ou la fiche est regardee: celle qui porte la fenetre (Referer), ou la fiche elle-meme en page complete.
     */
    private function backOf(Request $request): string
    {
        if ($request->isXmlHttpRequest()) {
            $referer = (string) $request->headers->get('referer', '');
            $parts = $referer !== '' ? parse_url($referer) : false;
            if (is_array($parts) && ($parts['host'] ?? '') === $request->getHost() && str_starts_with((string) ($parts['path'] ?? ''), '/') && !str_starts_with((string) $parts['path'], '//')) {
                return $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
            }

            return $this->generateUrl('app_courses_products');
        }

        return $request->getRequestUri();
    }

    private function guard(Request $request): void
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-Token')))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
    }
}
