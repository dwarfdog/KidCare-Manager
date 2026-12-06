<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseShoppingListRepository;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\CourseAisles;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseShopListEditor;
use App\Service\Course\CourseShopSync;
use App\Service\Course\CoursePriceAlerts;
use App\Service\Course\CourseShoppingListOptimizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * L'ecran de preparation des courses: a gauche le catalogue (familles, sous-categories, noms usuels avec
 * leur meilleur prix), a droite la liste en cours et ce qu'elle coute dans chaque magasin. La page
 * recoit le catalogue une fois et le filtre elle-meme; chaque geste sur la liste (ajouter, changer une
 * quantite, cocher) est un appel JSON qui rend l'etat chiffre de la liste.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseShopController extends AbstractController
{
    public const CSRF = 'courses_shop';
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CourseShoppingListOptimizer $optimizer,
        private readonly CourseShoppingListRepository $lists,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseSettingsRepository $settings,
        private readonly CoursePriceAlerts $alerts,
        private readonly CourseShopListEditor $editor,
        private readonly CourseAisles $aisles,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(CourseReceiptRepository $receipts, CourseProductMergeSuggestionRepository $suggestions): Response
    {
        return $this->screen($this->currentList(), $receipts, $suggestions);
    }

    #[Route('/shopping-lists/{publicId}', name: 'shopping_list_show', requirements: ['publicId' => self::ULID], methods: ['GET'])]
    public function show(string $publicId, CourseReceiptRepository $receipts, CourseProductMergeSuggestionRepository $suggestions): Response
    {
        return $this->screen($this->listOr404($publicId), $receipts, $suggestions);
    }

    /** Le catalogue seul, pour le parcourir et le tenir a jour (meme ecran, sans la liste). */
    #[Route('/products', name: 'products', methods: ['GET'])]
    public function products(CourseReceiptRepository $receipts, CourseProductMergeSuggestionRepository $suggestions, CourseProductRepository $products, \App\Service\Course\Ai\CourseProductResearcher $researcher): Response
    {
        $all = $products->findActiveForUser($this->getUser());

        return $this->screen($this->currentList(), $receipts, $suggestions, 'catalogue', [
            'neverResearched' => count(array_filter($all, static fn (CourseProduct $product): bool => $product->getResearchedAt() === null)),
            'unclassified' => count(array_filter($all, static fn (CourseProduct $product): bool => $product->isUnclassified())),
            'productCount' => count($all),
            'groupCount' => count(array_filter($this->catalog->build($this->getUser())['entries'], static fn (array $entry): bool => $entry['named'])),
            'researchConfigured' => $researcher->isConfigured(),
        ]);
    }

    #[Route('/shop/lists/{publicId}/state', name: 'shop_state', requirements: ['publicId' => self::ULID], methods: ['GET'])]
    public function state(string $publicId): JsonResponse
    {
        return $this->json($this->stateOf($this->listOr404($publicId)));
    }

    /**
     * Jeton de securite neuf pour les gestes de la liste. La page le demande quand le sien n'a plus cours
     * (session renouvelee par « se souvenir de moi » pendant qu'elle restait ouverte), puis rejoue le geste.
     */
    #[Route('/shop/token', name: 'shop_token', methods: ['GET'])]
    public function token(): JsonResponse
    {
        return $this->json(['token' => $this->container->get('security.csrf.token_manager')->getToken(self::CSRF)->getValue()], 200, ['Cache-Control' => 'no-store']);
    }

    /** Ajoute un nom usuel (ou un article, ou un texte libre) a la liste; cree la liste si aucune n'est en cours. */
    #[Route('/shop/add', name: 'shop_add', methods: ['POST'])]
    public function add(Request $request): JsonResponse
    {
        $data = $this->payload($request);
        $user = $this->getUser();
        $listId = (string) ($data['list'] ?? '');
        $list = $listId !== '' ? $this->listOr404($listId) : $this->currentList();
        if ($list === null) {
            $list = (new CourseShoppingList())->setUser($user)->setName('Courses du ' . (new \DateTimeImmutable())->format('d/m/Y'));
            $this->entityManager->persist($list);
        }
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée.'], 422);
        }

        // Le meme produit deja dans la liste, pas encore pris: sa quantite augmente (CourseShopListEditor).
        $result = $this->editor->add($user, $list, $data);
        if ($result['item'] === null) {
            return $this->json(['error' => $result['error']], 422);
        }
        $list->touch();
        $this->editor->log($user, $list, $result['item']->getPublicId(), CourseShopListEditor::OP_ADD);
        $this->entityManager->flush();

        return $this->json($this->stateOf($list));
    }

    /**
     * Change une ligne: quantite, unite, article precis, cochee ou non; ou la retire. Une coche faite en mode
     * « En magasin » porte « store » (identifiant du magasin): elle apprend l'ordre des rayons de ce magasin.
     */
    #[Route('/shop/lists/{publicId}/items/{itemId}', name: 'shop_item', requirements: ['publicId' => self::ULID, 'itemId' => self::ULID], methods: ['POST'])]
    public function item(string $publicId, string $itemId, Request $request): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée.'], 422);
        }
        $item = $this->editor->find($list, $itemId);
        $ops = $item !== null ? $this->editor->change($this->getUser(), $list, $item, $data) : [];
        foreach ($ops as $op) {
            $this->editor->log($this->getUser(), $list, $itemId, $op);
        }
        if ($ops !== []) {
            $list->touch();
        }
        $this->entityManager->flush();

        $state = $this->stateOf($list);
        if (in_array(CourseShopListEditor::OP_CHECK, $ops, true) && is_string($data['store'] ?? null)) {
            $state = $this->learnAisles($list, [['item' => $itemId, 'store' => $data['store']]], $state);
        }

        return $this->json($state);
    }

    /**
     * Recoit en lot les gestes faits sans reseau (CourseShopSync): un geste deja recu n'est pas refait, le
     * plus recent l'emporte entre deux appareils. Corps: { base, gestures: [{ id, at, op, item, tempId, key,
     * label, quantity, unit, article, store }] }. Reponse: { applied, rejected, idMap, state }.
     */
    #[Route('/shop/lists/{publicId}/sync', name: 'shop_sync', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function sync(string $publicId, Request $request, CourseShopSync $sync): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        $result = $sync->sync($this->getUser(), $list, is_array($data['gestures'] ?? null) ? $data['gestures'] : []);
        $state = $this->learnAisles($list, $result['checks'], $this->stateOf($list));

        return $this->json([
            'applied' => $result['applied'],
            'rejected' => $result['rejected'],
            // Tableau vide rendu comme un objet: l'ecran y cherche par identifiant provisoire.
            'idMap' => $result['idMap'] !== [] ? $result['idMap'] : new \stdClass(),
            'state' => $state,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** Renomme la liste, la termine ou la rouvre, ou decoche tout pour la reutiliser. */
    #[Route('/shop/lists/{publicId}', name: 'shop_list', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function update(string $publicId, Request $request): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée.'], 422);
        }
        if (trim((string) ($data['name'] ?? '')) !== '') {
            $list->setName(mb_substr(trim((string) $data['name']), 0, 120));
        }
        if (array_key_exists('completed', $data)) {
            $data['completed'] ? $list->markCompleted() : $list->reopen();
        }
        if (($data['uncheckAll'] ?? false) === true) {
            foreach ($list->getItems() as $item) {
                if ($item->isChecked()) {
                    $item->setChecked(false);
                    $this->editor->log($this->getUser(), $list, $item->getPublicId(), CourseShopListEditor::OP_UNCHECK);
                }
            }
        }
        if (($data['removeChecked'] ?? false) === true) {
            foreach ($list->getItems()->toArray() as $item) {
                if ($item->isChecked()) {
                    $this->editor->change($this->getUser(), $list, $item, ['remove' => true]);
                    $this->editor->log($this->getUser(), $list, $item->getPublicId(), CourseShopListEditor::OP_REMOVE);
                }
            }
        }
        $list->touch();
        $this->entityManager->flush();

        return $this->json($this->stateOf($list));
    }

    /** Lance a part la recherche des prix du jour de la liste dans les magasins choisis (appel payant a Claude). */
    #[Route('/shop/lists/{publicId}/prices', name: 'shop_prices', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function prices(string $publicId, Request $request, CourseDayPriceFinder $finder, CourseQueue $queue): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée.'], 422);
        }
        if (!$this->settings->forUser($this->getUser())->isDayPricesEnabled()) {
            return $this->json(['error' => 'La recherche des prix du jour est réservée au mode avancé : cochez-la dans Courses > Réglages > Réglages.'], 422);
        }
        if (!$finder->isConfigured()) {
            return $this->json(['error' => 'La recherche par Claude n\'est pas configurée sur ce serveur (clé CLAUDE_API_KEY absente).'], 422);
        }
        if ($list->isRefreshingPrices()) {
            return $this->json(['error' => 'Une recherche des prix est déjà en cours pour cette liste.'], 422);
        }
        $stores = array_values(array_filter(array_map('strval', (array) ($data['stores'] ?? [])), static fn (string $id): bool => preg_match('/^' . self::ULID . '$/', $id) === 1));
        if ($stores === []) {
            return $this->json(['error' => 'Choisissez au moins un magasin.'], 422);
        }
        $list->markPricesRequested()->touch();
        $this->entityManager->flush();
        if (!$queue->dayPrices($list, array_slice($stores, 0, 6))) {
            $list->markPricesRefreshed('La recherche n\'a pas pu être lancée sur ce serveur.');
            $this->entityManager->flush();
        }

        return $this->json($this->stateOf($list));
    }

    private function screen(?CourseShoppingList $list, CourseReceiptRepository $receipts, CourseProductMergeSuggestionRepository $suggestions, string $view = 'prepare', array $extra = []): Response
    {
        $user = $this->getUser();
        $catalog = $this->catalog->build($user);
        $missing = 0;
        foreach ($catalog['entries'] as $entry) {
            $missing += $entry['missing'];
        }
        $stores = [];
        foreach ($catalog['stores'] as $store) {
            if ($store['usual']) {
                // « map »: lien vers la position exacte quand le magasin est rattache a un magasin du secteur (hors ligne, il ne s'ouvre pas).
                $stores[] = ['id' => $store['id'], 'name' => $store['name'], 'chain' => $store['chainKey'], 'linked' => $store['store']->getOsmRef() !== null, 'map' => \App\Twig\CourseExtension::storeMapUrl($store['store'])];
            }
        }
        usort($stores, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $others = [];
        foreach ($this->lists->findActiveForUser($user) as $other) {
            if ($other !== $list) {
                $others[] = $other;
            }
        }

        // Ce qui a bouge sur les produits d'habitude: les trois plus forts ecarts, le reste sur l'ecran Comparer.
        $alerts = $view !== 'catalogue' ? $this->alerts->forUser($user) : [];

        return $this->render('courses/prepare.html.twig', $extra + [
            'view' => $view,
            'alerts' => array_slice($alerts, 0, 3),
            'alertCount' => count($alerts),
            'alertRule' => $this->alerts->rule(),
            'list' => $list,
            'otherLists' => $others,
            'attention' => [
                'receipts' => count($receipts->findPendingReviewForUser($user)),
                'missing' => $missing,
                'suggestions' => $suggestions->countPendingForUser($user),
            ],
            'config' => [
                'view' => $view,
                'catalog' => $this->catalog->clientData($user),
                'stores' => $stores,
                'state' => $list !== null ? $this->stateOf($list) : null,
                // Ordre des rayons appris, par magasin: identifiants de famille (aussi dans « state », qui le tient a jour).
                'aisles' => $this->aislesOf(),
                // Recherche payante des prix du jour par Claude: montree seulement en mode avance (reglages).
                'dayPrices' => $this->settings->forUser($user)->isDayPricesEnabled(),
                'token' => $this->container->get('security.csrf.token_manager')->getToken(self::CSRF)->getValue(),
                'urls' => [
                    'add' => $this->generateUrl('app_courses_shop_add'),
                    'token' => $this->generateUrl('app_courses_shop_token'),
                    'list' => $this->generateUrl('app_courses_shop_list', ['publicId' => '00000000000000000000000000']),
                    'sync' => $this->generateUrl('app_courses_shop_sync', ['publicId' => '00000000000000000000000000']),
                    'card' => $this->generateUrl('app_courses_card', ['key' => 'g00000000000000000000000000']),
                    'compare' => $this->generateUrl('app_courses_analytics'),
                ],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function stateOf(CourseShoppingList $list): array
    {
        $plan = $this->optimizer->plan($this->getUser(), $list);
        $catalog = $this->catalog->build($this->getUser());
        $storeId = static fn (int $id): string => $catalog['stores'][$id]['id'];
        $storeRow = static fn (array $store): array => ['id' => $store['id'], 'name' => $store['name'], 'chain' => $store['chainKey']];

        $items = [];
        foreach ($plan['items'] as $item) {
            $prices = [];
            foreach ($item['prices'] as $id => $price) {
                $prices[$storeId($id)] = [
                    'total' => $price['total'],
                    'text' => $price['text'],
                    'sold' => $price['sold'],
                    'size' => $price['size'],
                    'sizePhrase' => $price['sizePhrase'],
                    'article' => $price['article'],
                    'src' => $price['source'],
                    'date' => $price['date']->format('d/m/Y'),
                    'borrowed' => $price['borrowed'],
                ];
            }
            // Prix anciens: jamais comptes, montres « a verifier » (le plus recent d'abord).
            $olds = [];
            foreach ($item['olds'] as $id => $price) {
                $olds[$storeId($id)] = ['sold' => $price['sold'], 'sizePhrase' => $price['sizePhrase'], 'total' => $price['total'], 'date' => $price['date']->format('d/m/Y')];
            }
            $items[] = [
                'id' => $item['id'],
                'key' => $item['key'],
                'name' => $item['name'],
                'detail' => $item['detail'],
                'free' => $item['free'],
                'qty' => $item['quantity'],
                'unit' => $item['unit'],
                'qtyText' => $item['quantityText'],
                'checked' => $item['checked'],
                'image' => $item['image'],
                'family' => $item['family'],
                'familyId' => $item['familyId'],
                'article' => $item['item']->getGroup() !== null ? $item['item']->getProduct()?->getPublicId() : null,
                'prices' => $prices,
                // Tableau vide rendu comme un objet: l'ecran y cherche par identifiant de magasin.
                'olds' => $olds !== [] ? $olds : new \stdClass(),
                'best' => $item['best'] !== null ? $storeId($item['best']) : null,
            ];
        }
        $single = array_map(static fn (array $row): array => $storeRow($row['store']) + ['total' => $row['total'], 'covered' => $row['covered'], 'missing' => $row['missing'], 'elsewhere' => $row['elsewhere'], 'old' => $row['old'], 'borrowed' => $row['borrowed']], $plan['single']);
        $routes = array_map(static fn (array $route): array => [
            'count' => $route['count'],
            'stores' => array_map(static fn (array $row): array => $storeRow($row['store']) + ['total' => $row['total'], 'items' => $row['items']], $route['stores']),
            'assign' => array_map($storeId, $route['assign']),
            'total' => $route['total'],
            'same' => $route['same'],
            'extra' => $route['extra'],
            'extraTotal' => $route['extraTotal'],
            'missing' => $route['missing'],
            'elsewhere' => $route['elsewhere'],
            'gain' => $route['gain'],
            'saving' => $route['saving'],
        ], $plan['routes']);
        $stale = array_map(static fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'store' => $row['store'], 'sold' => $row['sold'], 'sizePhrase' => $row['sizePhrase'], 'total' => $row['total'], 'date' => $row['date']->format('d/m/Y')], $plan['stale']);

        return [
            'list' => [
                'id' => $list->getPublicId(),
                'name' => $list->getName(),
                'completed' => $list->isCompleted(),
                'archived' => $list->isArchived(),
                'refreshing' => $list->isRefreshingPrices(),
                'refreshedAt' => $list->getPricesRefreshedAt()?->format('d/m/Y à H:i'),
                'note' => $list->getPricesNote(),
            ],
            'items' => $items,
            'single' => $single,
            'routes' => $routes,
            'advised' => $plan['advised'],
            'maxStores' => $plan['maxStores'],
            'minGain' => $plan['minGain'],
            'stale' => $stale,
            'unpriced' => $plan['unpriced'],
            'count' => $plan['count'],
            'checked' => $plan['checked'],
            // Compteur de la liste: avance a chaque changement. L'appareil le renvoie dans « base ».
            'version' => $list->getVersion(),
            'aisles' => $this->aislesOf(),
        ];
    }

    /** @return array<string, list<string>>|\stdClass un objet vide quand rien n'est appris: l'ecran y cherche par magasin */
    private function aislesOf(): array|\stdClass
    {
        $orders = $this->aisles->orders($this->getUser());

        return $orders !== [] ? $orders : new \stdClass();
    }

    /**
     * Les coches faites en magasin apprennent l'ordre de ses rayons: la famille de chaque ligne cochee est lue
     * dans l'etat de la liste.
     *
     * @param list<array{item: string, store: string}> $checks
     * @param array<string, mixed>                     $state
     * @return array<string, mixed>
     */
    private function learnAisles(CourseShoppingList $list, array $checks, array $state): array
    {
        $families = array_column($state['items'], 'familyId', 'id');
        $learned = false;
        foreach ($checks as $check) {
            $learned = $this->aisles->learn($this->getUser(), $list, $check['store'], $families[$check['item']] ?? null) || $learned;
        }
        if ($learned) {
            $state['aisles'] = $this->aislesOf();
        }

        return $state;
    }

    /** La liste en cours: la plus recente qui n'est ni terminee ni archivee. */
    private function currentList(): ?CourseShoppingList
    {
        $current = null;
        foreach ($this->lists->findActiveForUser($this->getUser()) as $list) {
            if (!$list->isCompleted() && ($current === null || $list->getCreatedAt() > $current->getCreatedAt())) {
                $current = $list;
            }
        }

        return $current;
    }

    private function listOr404(string $publicId): CourseShoppingList
    {
        return $this->lists->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Liste de courses introuvable.');
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
        try {
            return $request->getContent() !== '' ? $request->toArray() : [];
        } catch (\Throwable) {
            return [];
        }
    }

}
