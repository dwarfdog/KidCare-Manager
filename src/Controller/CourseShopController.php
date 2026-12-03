<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseShoppingListRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\CourseBackgroundReader;
use App\Service\Course\CourseCatalog;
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
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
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
            'unclassified' => count(array_filter($all, static fn (CourseProduct $product): bool => $product->getCategory() === null || mb_strtolower($product->getCategory()->getName()) === 'autres')),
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

    /** Ajoute un nom usuel (ou un article, ou un texte libre) a la liste; cree la liste si aucune n'est en cours. */
    #[Route('/shop/add', name: 'shop_add', methods: ['POST'])]
    public function add(Request $request, CourseProductGroupRepository $groups, CourseProductRepository $products): JsonResponse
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

        $key = (string) ($data['key'] ?? '');
        $label = trim((string) ($data['label'] ?? ''));
        $group = str_starts_with($key, 'g') ? $groups->findOneForUserByPublicId($user, substr($key, 1)) : null;
        $product = str_starts_with($key, 'p') ? $products->findOneForUserByPublicId($user, substr($key, 1)) : null;
        $article = trim((string) ($data['article'] ?? '')) !== '' ? $products->findOneForUserByPublicId($user, (string) $data['article']) : null;
        if ($article !== null && $group !== null && $article->getGroup() !== $group) {
            $article = null;
        }
        if ($group === null && $product === null && $label === '') {
            return $this->json(['error' => 'Choisissez un produit, ou écrivez le nom d\'un article.'], 422);
        }
        $quantity = $this->quantity($data['quantity'] ?? 1);
        $unit = in_array($data['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $data['unit'] : CourseProduct::UNIT_PIECE;

        // Le meme produit deja dans la liste, pas encore pris: sa quantite augmente.
        foreach ($list->getItems() as $existing) {
            if (!$existing->isChecked() && $existing->getUnit() === $unit && ($group !== null || $product !== null)
                && $existing->getGroup() === $group && $existing->getProduct() === ($group !== null ? $article : $product)) {
                $existing->setDesiredQuantity($existing->getDesiredQuantity() + $quantity);
                $this->entityManager->flush();

                return $this->json($this->stateOf($list));
            }
        }
        $item = (new CourseShoppingListItem())
            ->setGroup($group)
            ->setProduct($group !== null ? $article : $product)
            // Un article libre n'est pas au catalogue: il porte son nom, et n'aura pas de prix.
            ->setEncryptedLabel($group === null && $product === null ? $this->encryption->encrypt(mb_substr($label, 0, 120)) : null)
            ->setDesiredQuantity($quantity)
            ->setUnit($unit);
        $list->addItem($item);
        $this->entityManager->flush();

        return $this->json($this->stateOf($list));
    }

    /** Change une ligne: quantite, unite, article precis, cochee ou non; ou la retire. */
    #[Route('/shop/lists/{publicId}/items/{itemId}', name: 'shop_item', requirements: ['publicId' => self::ULID, 'itemId' => self::ULID], methods: ['POST'])]
    public function item(string $publicId, string $itemId, Request $request, CourseProductRepository $products): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        foreach ($list->getItems() as $item) {
            if ($item->getPublicId() !== $itemId) {
                continue;
            }
            if (($data['remove'] ?? false) === true) {
                $list->removeItem($item);
                $this->entityManager->remove($item);
                break;
            }
            if (array_key_exists('quantity', $data)) {
                $item->setDesiredQuantity($this->quantity($data['quantity']));
            }
            if (in_array($data['unit'] ?? null, CourseProduct::UNITS, true)) {
                $item->setUnit((string) $data['unit']);
            }
            if (array_key_exists('checked', $data)) {
                $item->setChecked((bool) $data['checked']);
            }
            if (array_key_exists('article', $data) && $item->getGroup() !== null) {
                $article = trim((string) $data['article']) !== '' ? $products->findOneForUserByPublicId($this->getUser(), (string) $data['article']) : null;
                $item->setProduct($article !== null && $article->getGroup() === $item->getGroup() ? $article : null);
            }
            break;
        }
        $this->entityManager->flush();

        return $this->json($this->stateOf($list));
    }

    /** Renomme la liste, la termine ou la rouvre, ou decoche tout pour la reutiliser. */
    #[Route('/shop/lists/{publicId}', name: 'shop_list', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function update(string $publicId, Request $request): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        if (trim((string) ($data['name'] ?? '')) !== '') {
            $list->setName(mb_substr(trim((string) $data['name']), 0, 120));
        }
        if (array_key_exists('completed', $data)) {
            $data['completed'] ? $list->markCompleted() : $list->reopen();
        }
        if (($data['uncheckAll'] ?? false) === true) {
            foreach ($list->getItems() as $item) {
                $item->setChecked(false);
            }
        }
        if (($data['removeChecked'] ?? false) === true) {
            foreach ($list->getItems()->toArray() as $item) {
                if ($item->isChecked()) {
                    $list->removeItem($item);
                    $this->entityManager->remove($item);
                }
            }
        }
        $this->entityManager->flush();

        return $this->json($this->stateOf($list));
    }

    /** Lance a part la recherche des prix du jour de la liste dans les magasins choisis (appel payant a Claude). */
    #[Route('/shop/lists/{publicId}/prices', name: 'shop_prices', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function prices(string $publicId, Request $request, CourseDayPriceFinder $finder, CourseBackgroundReader $background): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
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
        $list->markPricesRequested();
        $this->entityManager->flush();
        $arguments = ['app:courses:day-prices', '--list=' . $list->getPublicId()];
        foreach (array_slice($stores, 0, 6) as $store) {
            $arguments[] = '--store=' . $store;
        }
        if (!$background->launchCommand($arguments)) {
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
                $stores[] = ['id' => $store['id'], 'name' => $store['name'], 'chain' => $store['chainKey']];
            }
        }
        usort($stores, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $others = [];
        foreach ($this->lists->findActiveForUser($user) as $other) {
            if ($other !== $list) {
                $others[] = $other;
            }
        }

        return $this->render('courses/prepare.html.twig', $extra + [
            'view' => $view,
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
                'token' => $this->container->get('security.csrf.token_manager')->getToken(self::CSRF)->getValue(),
                'urls' => [
                    'add' => $this->generateUrl('app_courses_shop_add'),
                    'list' => $this->generateUrl('app_courses_shop_list', ['publicId' => '00000000000000000000000000']),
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
                    'old' => $price['old'],
                    'src' => $price['source'],
                    'date' => $price['date']->format('d/m/Y'),
                    'borrowed' => $price['borrowed'],
                ];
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
                'article' => $item['item']->getGroup() !== null ? $item['item']->getProduct()?->getPublicId() : null,
                'prices' => $prices,
                'best' => $item['best'] !== null ? $storeId($item['best']) : null,
            ];
        }
        $single = array_map(static fn (array $row): array => $storeRow($row['store']) + ['total' => $row['total'], 'covered' => $row['covered'], 'missing' => $row['missing'], 'old' => $row['old'], 'borrowed' => $row['borrowed']], $plan['single']);
        $split = $plan['split'];
        $split['stores'] = array_map(static fn (array $row): array => $storeRow($row['store']) + ['total' => $row['total'], 'items' => $row['items']], $split['stores']);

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
            'split' => $split,
            'count' => $plan['count'],
            'checked' => $plan['checked'],
        ];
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

    private function quantity(mixed $value): float
    {
        $quantity = (float) str_replace(',', '.', (string) (is_scalar($value) ? $value : 1));

        return $quantity > 0 ? min(round($quantity, 3), 9999.0) : 1.0;
    }
}
