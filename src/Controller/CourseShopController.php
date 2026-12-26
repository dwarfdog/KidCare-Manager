<?php

namespace App\Controller;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseShopGesture;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseLabelReadingRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseShopGestureRepository;
use App\Repository\CourseShoppingListRepository;
use App\Service\BankOperationsWrite;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\CourseAisles;
use App\Service\Course\CourseBudgetStatus;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseDeals;
use App\Service\Course\CourseDayPriceResult;
use App\Service\Course\CourseOfferEnds;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseRebuy;
use App\Service\Course\CourseDeviceClock;
use App\Service\Course\CourseListWrite;
use App\Service\Course\CourseShopListEditor;
use App\Service\Course\Offline\CourseOfflineConflicts;
use App\Service\Course\Offline\CourseOfflineReplay;
use App\Service\Course\CourseShopSync;
use App\Service\Course\CourseShopWholeList;
use App\Service\Course\CoursePriceAlerts;
use App\Service\Course\CourseShoppingListOptimizer;
use App\Service\RequestText;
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
        private readonly \App\Service\Course\CoursePriceChecks $priceChecks,
        private readonly \App\Service\Course\CourseListLineMerger $lineMerger,
        private readonly CourseRebuy $rebuy,
        private readonly CourseShopGestureRepository $gestures,
        private readonly CourseDeals $deals,
        private readonly CourseDayPriceResult $dayPriceResult,
        private readonly CourseBudgetStatus $budget,
        private readonly CourseLabelReadingRepository $labels,
        private readonly CourseOfferEnds $offerEnds,
        private readonly CourseShopSync $sync,
        private readonly CourseShopWholeList $wholeList,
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

    /** La liste en cours de « Mes courses », ou { list: null }: un ecran sans liste la prend sans etre recharge. */
    #[Route('/shop/current', name: 'shop_current', methods: ['GET'])]
    public function current(): JsonResponse
    {
        $list = $this->currentList();

        return $this->json($list !== null ? $this->stateOf($list) : ['list' => null], 200, ['Cache-Control' => 'no-store']);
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

    /**
     * Releve des prix garde sur l'appareil (assets/alpine/shop/offline.js): de quoi chiffrer, sans reseau, une ligne
     * ajoutee a la liste ou un article choisi. Par fiche du catalogue, les prix d'une unite dans les magasins
     * d'habitude, dans la forme des prix d'une ligne (priceState).
     */
    #[Route('/shop/price-book', name: 'shop_price_book', methods: ['GET'])]
    public function priceBook(): JsonResponse
    {
        $catalog = $this->catalog->build($this->getUser());
        $rows = static function (array $prices) use ($catalog): array|\stdClass {
            $out = [];
            foreach ($prices as $id => $price) {
                $out[$catalog['stores'][$id]['id']] = self::priceState($price);
            }

            return $out !== [] ? $out : new \stdClass();
        };
        $side = static fn (array $one): array => [
            'prices' => $rows($one['prices']),
            'olds' => $rows($one['olds']),
            'uncosted' => $rows($one['uncosted']),
            'byUnit' => self::byUnitState($one['byUnit'], static fn (int $id): string => $catalog['stores'][$id]['id']),
            'best' => $one['prices'] !== [] ? $catalog['stores'][array_key_first($one['prices'])]['id'] : null,
        ];
        $full = static fn (array $entry): array => $side($entry) + ['articles' => $entry['articles'] !== [] ? array_map($side, $entry['articles']) : new \stdClass()];
        $entries = [];
        // Sans les prix du web: ils ne valent que le jour meme, et ce releve peut servir plus tard.
        $read = fn (): array => $this->optimizer->book($this->getUser());
        $book = $this->catalog->assuming(null, $read);
        $after = $this->offerEnds->after($book, $this->catalog->offerStarts($this->getUser()), $read, static fn (array $entry): array => array_merge(...array_map(CourseShoppingListOptimizer::rowsOf(...), [$entry, ...array_values($entry['articles'])])), $full);
        foreach ($book as $key => $entry) {
            if (!isset($after[$key]) && $entry['prices'] === [] && $entry['olds'] === [] && $entry['uncosted'] === [] && $entry['articles'] === []) {
                continue;
            }
            $entries[$key] = ['unit' => $entry['unit']] + $full($entry);
            // Ses prix quand une offre finit ou commence: [{ from: premier jour, ... }].
            foreach ($after[$key] ?? [] as $from => $later) {
                $entries[$key]['later'][] = ['from' => $from] + $later;
            }
        }

        return $this->json(['entries' => $entries !== [] ? $entries : new \stdClass()], 200, ['Cache-Control' => 'no-store']);
    }

    /** Ajoute un nom usuel (ou un article, ou un texte libre) a la liste; cree la liste si aucune n'est en cours. */
    #[Route('/shop/add', name: 'shop_add', methods: ['POST'])]
    #[CourseListWrite]
    public function add(Request $request): JsonResponse
    {
        [$data, $at] = $this->gesture($request);
        $user = $this->getUser();
        // L'ecran donne un identifiant a chaque ajout avant de l'envoyer: si la reponse se perd (mauvais reseau), il
        // le renvoie ou le garde dans sa file avec le meme identifiant, et l'ajout n'est fait qu'une fois.
        $gestureId = is_string($data['id'] ?? null) && $data['id'] !== '' && strlen($data['id']) <= 40 ? $data['id'] : null;
        $past = $gestureId !== null ? $this->entityManager->getRepository(CourseShopGesture::class)->findOneBy(['user' => $user, 'gestureId' => $gestureId]) : null;
        if ($past !== null && $past->getShoppingList() !== null) {
            $line = $this->editor->find($past->getShoppingList(), (string) $past->getItemPublicId());
            $note = $this->sync->notesOf($user, [$past->getGestureId()])[$past->getGestureId()] ?? ($line !== null ? $this->editor->articleNote($user, $line, $data) : null);

            return $this->json($this->stateOf($past->getShoppingList()) + ($note !== null ? ['note' => $note] : []));
        }
        $listId = RequestText::of($data['list'] ?? null);
        $list = $listId !== '' ? $this->listOr404($listId) : $this->currentList();
        if ($list === null) {
            $list = (new CourseShoppingList())->setUser($user)->setName('Courses du ' . (new \DateTimeImmutable())->format('d/m/Y'));
            $this->entityManager->persist($list);
        }
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée' . $this->unnamedOr(' : « %s » n\'y a pas été ajouté.', $this->editor->gestureName($user, $data))], 422);
        }

        // Le meme produit deja dans la liste, pas encore pris: sa quantite augmente (CourseShopListEditor).
        $result = $this->editor->add($user, $list, $data);
        if ($result['item'] === null) {
            return $this->json(['error' => $result['error']], 422);
        }
        $list->touch();
        $this->editor->log($user, $list, $result['item']->getPublicId(), CourseShopListEditor::OP_ADD, $at, $gestureId);
        if ($result['note'] !== null && $gestureId !== null) {
            $this->sync->keepNote($user, $gestureId, CourseShopListEditor::OP_ADD, $at, $result['note']);
        }
        $this->entityManager->flush();

        // « note »: la ligne n'est pas exactement celle demandee (article disparu, quantite la plus grande atteinte).
        return $this->json($this->stateOf($list) + ($result['note'] !== null ? ['note' => $result['note']] : []));
    }

    /**
     * Change une ligne: quantite, unite, article precis, cochee ou non; ou la retire. « step » (avec « stepUnit » et
     * « stepChecked », l'unite et la coche de l'ecran): la difference d'un « + » ou d'un « − ». « shown »: la quantite que l'ecran
     * montrait au moment d'une coche. Une coche faite en mode
     * « En magasin » porte « store » (identifiant du magasin): elle apprend l'ordre des rayons de ce magasin. « ids »:
     * l'identifiant de chaque geste ({ check: ... }), le meme que dans la file de l'appareil. Si la reponse se perd, le
     * geste renvoye est reconnu, et n'est pas pris pour celui d'un autre appareil. « at » et « now »: comme pour
     * replay(). La ligne a ete retiree entre-temps: rien n'est change, et la reponse porte « note » ({ reason, message
     * }), le message que donnerait la file sans reseau; « label »: le nom de la ligne a l'ecran.
     */
    #[Route('/shop/lists/{publicId}/items/{itemId}', name: 'shop_item', requirements: ['publicId' => self::ULID, 'itemId' => self::ULID], methods: ['POST'])]
    #[CourseListWrite]
    public function item(string $publicId, string $itemId, Request $request): JsonResponse
    {
        [$data, $at] = $this->gesture($request);
        $list = $this->listOr404($publicId);
        $ids = array_filter(is_array($data['ids'] ?? null) ? $data['ids'] : [], static fn (mixed $id): bool => is_string($id) && $id !== '' && strlen($id) <= 40);
        if ($ids !== [] && $this->gestures->findOneBy(['user' => $this->getUser(), 'gestureId' => array_values($ids)]) !== null) {
            // Deja recu: la file de l'appareil l'a rejoue avant que cette requete n'arrive.
            $said = array_values($this->sync->notesOf($this->getUser(), array_values($ids)));

            return $this->json($this->stateOf($list) + ($said !== [] ? ['note' => $said[0]] : []));
        }
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée' . $this->unnamedOr(' : « %s » n\'a pas été changé.', $this->editor->gestureName($this->getUser(), $data, $this->editor->find($list, $itemId)))], 422);
        }
        $item = $this->editor->find($list, $itemId);
        if ($item === null) {
            $removed = $this->gestures->findOneBy(['shoppingList' => $list, 'itemPublicId' => $itemId, 'op' => CourseShopListEditor::OP_REMOVE]) !== null;
            $message = CourseShopSync::missing(is_string($data['label'] ?? null) ? $data['label'] : '', ($data['remove'] ?? false) === true ? CourseShopListEditor::OP_REMOVE : '', $removed);

            return $this->json($this->stateOf($list) + ['note' => ['reason' => 'missing', 'message' => $message]]);
        }
        $note = null;
        $shownChecked = ($data['stepChecked'] ?? false) === true;
        // Retrait de la quantite de l'ecran: une difference, quand la ligne demande plus.
        $shown = ($data['remove'] ?? false) === true && is_array($data['shown'] ?? null) ? $data['shown'] : null;
        $less = 0.0;
        // Les gestes notes ne comptent que pour une ligne cochee que l'ecran montrait a prendre.
        $parts = $shown !== null || array_key_exists('step', $data) ? CourseShopListEditor::parts($item->isChecked() && !$shownChecked ? $this->gestures->findBy(['shoppingList' => $list], ['id' => 'ASC']) : [], $itemId) : ['rest' => null, 'withdrawn' => 0.0];
        $rest = $parts['rest'] !== null ? $this->editor->find($list, $parts['rest']) : null;
        if ($shown !== null) {
            $less = CourseShopListEditor::less($item, $shown, $shownChecked, $rest);
            if ($less === null) {
                return $this->json($this->stateOf($list) + ['note' => ['reason' => 'conflict', 'message' => CourseShopSync::otherUnit($this->editor->name($item))]]);
            }
        }
        // Un ecran qui ne montrait pas la ligne telle qu'elle est: elle reste, et le message la nomme.
        $stale = match (true) {
            $shown !== null => $less === 0.0 && is_bool($data['stepChecked'] ?? null) ? $this->sync->staleRemoval($item, $shownChecked) : null,
            array_key_exists('unit', $data) => $this->sync->staleUnit($item, $data['unit'], $data['quantity'] ?? null, $data['shown'] ?? null),
            ($data['checked'] ?? false) === true => $this->sync->staleTick($item, $data['shown'] ?? null),
            default => null,
        };
        if ($stale !== null) {
            return $this->json($this->stateOf($list) + ['note' => ['reason' => 'conflict', 'message' => $stale]]);
        }
        if ($less !== 0.0 || array_key_exists('step', $data)) {
            // « + » et « − »: une difference, qui s'ajoute a la quantite du moment.
            $delta = $less !== 0.0 ? $less : CourseShopListEditor::delta($item, $data['step'], $data['stepUnit'] ?? null);
            if ($delta === null) {
                return is_numeric($data['step'])
                    ? $this->json($this->stateOf($list) + ['note' => ['reason' => 'conflict', 'message' => CourseShopSync::otherUnit($this->editor->name($item))]])
                    : $this->json(['error' => CourseShopListEditor::unchanged(CourseShopListEditor::OP_STEP, $this->editor->name($item))], 422);
            }
            $stepped = $this->editor->step($list, $item, $delta, $shownChecked, $less === 0.0, $rest, $parts['withdrawn']);
            $note = $stepped['note'] ?? ($less !== 0.0 ? $this->editor->lessNote($stepped['rest'] ?? $item, $shown ?? []) : null);
            if ($stepped['gone'] !== null) {
                $this->gestures->followAdditions($list, $stepped['gone']->getPublicId(), $itemId);
                $this->editor->log($this->getUser(), $list, $stepped['gone']->getPublicId(), CourseShopListEditor::OP_REMOVE, $at);
            }
            foreach ($stepped['logs'] as [$lineId, $op, $id]) {
                $this->editor->log($this->getUser(), $list, $lineId, $op, $at, $id);
            }
            $ops = [CourseShopListEditor::OP_STEP];
            if ($less !== 0.0 && isset($ids[CourseShopListEditor::OP_REMOVE])) {
                $ids[CourseShopListEditor::OP_STEP] = $ids[CourseShopListEditor::OP_REMOVE];
            }
        } else {
            // La coche vaut pour la quantite que l'ecran montrait (« shown »).
            $kept = ($data['checked'] ?? false) ? $this->editor->keepShown($this->getUser(), $list, $item, $data['shown'] ?? null, $this->gestures->latestMs($list, $itemId, CourseShopListEditor::OP_QUANTITY)) : null;
            $note = $kept['note'] ?? null;
            $ops = $this->editor->change($this->getUser(), $list, $item, $data);
        }
        if ($ops === []) {
            $type = array_key_exists('type', $data);
            $message = CourseShopListEditor::unchanged($type ? CourseShopListEditor::OP_TYPE : (array_key_exists('article', $data) ? CourseShopListEditor::OP_ARTICLE : ''), $this->editor->name($item));

            // Type choisi ailleurs entre-temps: la ligne a jour revient avec la raison.
            return $type ? $this->json($this->stateOf($list) + ['note' => ['reason' => 'invalid', 'message' => $message]]) : $this->json(['error' => $message], 422);
        }
        foreach ($ops as $op) {
            // En ligne, le geste est applique meme si un autre appareil vient d'en faire un: il est alors le dernier.
            $this->editor->log($this->getUser(), $list, $itemId, $op, max($at, $this->gestures->latestMs($list, $itemId, CourseShopSync::nature($op))), $ids[$op] ?? null);
        }
        $noted = array_values(array_intersect_key($ids, [CourseShopListEditor::OP_STEP => 1, CourseShopListEditor::OP_CHECK => 1]))[0] ?? null;
        if ($note !== null && $noted !== null) {
            $this->sync->keepNote($this->getUser(), $noted, $ops[0], $at, $note);
        }
        // La ligne du meme produit que l'ecran montrait aussi a prendre (« with »), et celle du reste d'une coche, rejoignent la
        // ligne decochee.
        foreach (in_array(CourseShopListEditor::OP_UNCHECK, $ops, true) ? array_unique([RequestText::of($data['with'] ?? null), (string) $this->gestures->restOf($list, $itemId)]) : [] as $twinId) {
            $twin = $this->editor->find($list, $twinId);
            if ($twin !== null) {
                $this->wholeList->rejoin($this->getUser(), $list, $item, $twin);
            }
        }
        $list->touch();
        $this->entityManager->flush();
        if (in_array(CourseShopListEditor::OP_TYPE, $ops, true)) {
            // La liste portait peut-etre deja le type choisi: une seule ligne, quantites additionnees.
            $this->lineMerger->merge($this->getUser(), $item->getGroup() ?? $item->getProduct());
        }

        $state = $this->stateOf($list);
        if (in_array(CourseShopListEditor::OP_CHECK, $ops, true) && is_string($data['store'] ?? null)) {
            $state = $this->learnAisles($list, [['item' => $itemId, 'store' => $data['store']]], $state);
        }

        return $this->json($state + ($note !== null ? ['note' => $note] : []));
    }

    /**
     * Recoit en un lot, dans l'ordre ou elles ont ete faites, toutes les actions faites sans reseau dans Courses
     * (CourseOfflineReplay): gestes des listes, listes creees, renommees ou archivees, produits et fiches du catalogue,
     * prix vus en rayon. Une action deja recue n'est pas refaite. Corps: { actions: [...], now: heure de l'appareil a
     * l'envoi, shift: celui du lot precedent (CourseOfflineReplay::shift()), want: [identifiants de listes dont l'ecran
     * attend l'etat] }. Reponse: { shift, applied, rejected, notes (gestes
     * appliques, mais pas exactement comme demande), conflicted, idMap, lists: { identifiant: etat },
     * conflicts: nombre de conflits et de refus qui attendent l'utilisateur }.
     */
    #[Route('/shop/replay', name: 'shop_replay', methods: ['POST'])]
    #[BankOperationsWrite(required: false)]
    public function replay(Request $request, CourseOfflineReplay $replay, CourseOfflineConflicts $conflicts): JsonResponse
    {
        $data = $this->payload($request);
        $actions = is_array($data['actions'] ?? null) ? $data['actions'] : [];
        if (!CourseOfflineReplay::ownedBy($this->getUser(), $actions)) {
            // Gardees sur l'appareil par un autre compte (session expiree, puis autre connexion): rien n'est applique.
            return $this->json(['error' => 'Ces actions ont été gardées sur cet appareil par un autre compte : rien n\'a été enregistré.', 'account' => false], 409, ['Cache-Control' => 'no-store']);
        }
        $shift = CourseOfflineReplay::shift($data['now'] ?? null, $data['shift'] ?? null);
        $result = $replay->replay($this->getUser(), CourseOfflineReplay::onServerClock($actions, $data['now'] ?? null, $shift));
        // Le catalogue a pu changer (produits crees, corriges, supprimes; prix notes): les listes sont rechiffrees.
        $this->catalog->reset();
        $lists = $result['lists'];
        foreach (is_array($data['want'] ?? null) ? array_slice($data['want'], 0, 20) : [] as $wanted) {
            $id = is_string($wanted) ? ($result['idMap'][$wanted] ?? $wanted) : '';
            if (!isset($lists[$id]) && preg_match('/^' . self::ULID . '$/', $id) === 1 && ($list = $this->lists->findOneForUserByPublicId($this->getUser(), $id)) !== null) {
                $lists[$id] = $list;
            }
        }
        $states = [];
        foreach ($lists as $id => $list) {
            $states[$id] = $this->learnAisles($list, $result['checks'][$id] ?? [], $this->stateOf($list));
        }

        return $this->json([
            'shift' => $shift,
            'applied' => $result['applied'],
            'rejected' => $result['rejected'],
            'notes' => $result['notes'],
            'conflicted' => $result['conflicted'],
            // Tableaux vides rendus comme des objets: l'appareil y cherche par identifiant.
            'idMap' => $result['idMap'] !== [] ? $result['idMap'] : new \stdClass(),
            'lists' => $states !== [] ? $states : new \stdClass(),
            'conflicts' => $conflicts->count($this->getUser()),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * Renomme la liste, la termine ou la rouvre, retire ses lignes prises, ou decoche tout pour la reutiliser.
     *
     * « lines »: les lignes que l'ecran montre, les seules que le geste touche (CourseShopWholeList); « id »: l'identifiant
     * du geste. Deja recu, il n'est pas refait. La reponse porte « note » ({ reason, message }) quand l'ecran doit dire
     * quelque chose.
     */
    #[Route('/shop/lists/{publicId}', name: 'shop_list', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    #[CourseListWrite]
    public function update(string $publicId, Request $request): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        $id = CourseShopWholeList::id($data);
        if ($id !== null && $this->gestures->findOneBy(['user' => $this->getUser(), 'gestureId' => $id]) !== null) {
            $said = array_values($this->sync->notesOf($this->getUser(), [$id]));

            return $this->json($this->stateOf($list) + ($said !== [] ? ['note' => $said[0]] : []));
        }
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée.'], 422);
        }
        if (trim(RequestText::of($data['name'] ?? null)) !== '') {
            $list->setName(mb_substr(trim((string) $data['name']), 0, 120));
        }
        if (array_key_exists('completed', $data)) {
            $data['completed'] ? $list->markCompleted() : $list->reopen();
        }
        $note = $this->wholeList->apply($this->getUser(), $list, $data);
        $list->touch();
        $this->entityManager->flush();

        return $this->json($this->stateOf($list) + ($note !== null ? ['note' => $note] : []));
    }

    /** « $format » avec le nom de la ligne, ou un point quand il est inconnu. */
    private function unnamedOr(string $format, string $name): string
    {
        return $name !== '' ? sprintf($format, $name) : '.';
    }

    /** Ce que la recherche des prix du jour demanderait: magasins, lignes de chacun, cout maximal. Rien n'est lance. */
    #[Route('/shop/lists/{publicId}/prices', name: 'shop_prices_offers', requirements: ['publicId' => self::ULID], methods: ['GET'])]
    public function priceOffers(string $publicId, CourseDayPriceFinder $finder): JsonResponse
    {
        return $this->json($finder->offers($this->getUser(), $this->listOr404($publicId)), 200, ['Cache-Control' => 'no-store']);
    }

    /** Resultat de la derniere recherche du jour, et ce qu'il changerait a la liste. */
    #[Route('/shop/lists/{publicId}/prices/result', name: 'shop_prices_result', requirements: ['publicId' => self::ULID], methods: ['GET'])]
    public function priceResult(string $publicId, Request $request): JsonResponse
    {
        // « kept »: les prix coches a l'ecran (« 12,15 », vide: aucun), pour recalculer l'avant / apres avant la
        // reponse.
        $kept = $request->query->has('kept') ? array_map('intval', array_filter(explode(',', $request->query->getString('kept')), 'ctype_digit')) : null;
        $view = $this->dayPriceResult->view($this->getUser(), $this->listOr404($publicId), $kept !== null ? array_values($kept) : null);

        return $view !== null
            ? $this->json($view, 200, ['Cache-Control' => 'no-store'])
            : $this->json(['error' => 'Aucune recherche de prix aujourd\'hui pour cette liste : un prix trouvé sur le web ne vaut que le jour même.'], 404, ['Cache-Control' => 'no-store']);
    }

    /**
     * Les prix retenus, un par un. Corps: { search, keep: [identifiants], vide: aucun }. Avant cette reponse, aucun ne
     * compte; elle se change le jour meme.
     */
    #[Route('/shop/lists/{publicId}/prices/decision', name: 'shop_prices_decision', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    #[CourseListWrite]
    public function priceDecision(string $publicId, Request $request): JsonResponse
    {
        $data = $this->payload($request);
        $list = $this->listOr404($publicId);
        if ($list->isArchived()) {
            return $this->json(['error' => 'Cette liste est archivée.'], 422);
        }
        $keep = $data['keep'] ?? null;
        if (!is_array($keep) || array_filter($keep, static fn (mixed $id): bool => !is_int($id)) !== []) {
            return $this->json(['error' => 'Réponse illisible : rechargez la page.'], 422);
        }
        $error = $this->dayPriceResult->decide($this->getUser(), $list, RequestText::of($data['search'] ?? null), array_values($keep));

        return $error !== null ? $this->json(['error' => $error], 422) : $this->json($this->stateOf($list));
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
        $stores = array_values(array_filter(RequestText::all((array) ($data['stores'] ?? [])), static fn (string $id): bool => preg_match('/^' . self::ULID . '$/', $id) === 1));
        if ($stores === []) {
            return $this->json(['error' => 'Choisissez au moins un magasin.'], 422);
        }
        // Un magasin sans aucun article deja connu dans son enseigne n'est pas interroge.
        $stores = array_values(array_intersect($stores, array_column($finder->offers($this->getUser(), $list)['shops'], 'id')));
        if ($stores === []) {
            return $this->json(['error' => 'Aucun article de la liste n\'est déjà connu dans les enseignes choisies : rien n\'a été demandé.'], 422);
        }
        // Deux appareils a la meme seconde: le second relit la liste une fois la demande du premier notee.
        $lock = $queue->taskLock('day_prices_ask_' . $list->getPublicId());
        if (!$lock->acquire()) {
            return $this->json(['error' => 'Une recherche des prix est déjà en cours pour cette liste.'], 422);
        }
        try {
            $this->entityManager->refresh($list);
            if ($list->isRefreshingPrices()) {
                return $this->json(['error' => 'Une recherche des prix est déjà en cours pour cette liste.'], 422);
            }
            $list->markPricesRequested()->touch();
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        if (!$queue->dayPrices($list, array_slice($stores, 0, 6))) {
            $list->markPricesRefreshed('La recherche n\'a pas pu être lancée sur ce serveur.');
            $this->entityManager->flush();
        }

        return $this->json($this->stateOf($list));
    }

    /**
     * Le corps d'un geste fait en ligne, et son heure a l'horloge du serveur: « at » (heure de l'appareil) corrigee de
     * l'ecart que donne « now » (son heure au depart de la requete).
     *
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function gesture(Request $request): array
    {
        $data = $this->payload($request);

        return [$data, CourseDeviceClock::ms(CourseOfflineReplay::onServerClock([$data], $data['now'] ?? null)[0]['at'] ?? null)];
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
                // « map »: lien vers la position exacte quand le magasin est rattache a un magasin du secteur (hors
                // ligne, il ne s'ouvre pas).
                $stores[] = ['id' => $store['id'], 'name' => $store['name'], 'chain' => $store['chainKey'], 'linked' => $store['store']->getOsmRef() !== null, 'map' => \App\Twig\CourseExtension::storeMapUrl($store['store'])];
            }
        }
        usort($stores, static fn (array $a, array $b): int => \App\Service\Course\CourseOrder::compare($a['name'], $b['name']));
        $others = [];
        foreach ($this->lists->findActiveForUser($user) as $other) {
            if ($other !== $list) {
                $others[] = $other;
            }
        }

        // Ce qui a bouge sur les produits d'habitude: les trois plus forts ecarts, le reste sur l'ecran Comparer.
        $alerts = $view !== 'catalogue' ? $this->alerts->forUser($user) : [];

        $toReview = count($receipts->findPendingReviewForUser($user));

        return $this->render('courses/prepare.html.twig', $extra + [
            'view' => $view,
            'alerts' => array_slice($alerts, 0, 3),
            'alertCount' => count($alerts),
            'alertRule' => $this->alerts->rule(),
            'list' => $list,
            'otherLists' => $others,
            'attention' => [
                'receipts' => $toReview,
                'missing' => $missing,
                'checks' => count($this->priceChecks->rows($user)),
                'suggestions' => $suggestions->countPendingForUser($user),
                'labels' => $this->labels->countForUser($user),
                'budget' => $this->budget->pill($user),
            ],
            'config' => [
                'view' => $view,
                'catalog' => $this->catalog->clientData($user, $view === 'catalogue'),
                'stores' => $stores,
                'state' => $list !== null ? $this->stateOf($list) : null,
                // Ordre des rayons appris, par magasin: identifiants de famille (aussi dans « state », qui le tient a
                // jour).
                'aisles' => $this->aislesOf(),
                // Reglages des parcours: une liste creee sans reseau n'a pas encore d'etat qui les porte.
                'rules' => ['maxStores' => $this->settings->forUser($user)->getRouteMaxStores(), 'minGain' => $this->settings->forUser($user)->getRouteMinGain()],
                // « À racheter bientôt »: rythmes d'achat, tickets a relire (non comptes); « aujourd'hui » est lu sur
                // l'appareil.
                'rebuy' => $view !== 'catalogue' ? $this->rebuy->forUser($user) + ['receipts' => $toReview] : null,
                // « Bonnes affaires »: offres et prix bas sur les habituels, avec leurs dates.
                'deals' => $view !== 'catalogue' ? $this->deals->forUser($user) : null,
                // « Budget courses »: aussi dans « state », qui le tient a jour; ici pour une liste creee sans reseau.
                'budget' => $view !== 'catalogue' ? $this->budget->client($user) : null,
                // Recherche payante des prix du jour par Claude: montree seulement en mode avance (reglages).
                'dayPrices' => $this->settings->forUser($user)->isDayPricesEnabled(),
                'token' => $this->container->get('security.csrf.token_manager')->getToken(self::CSRF)->getValue(),
                'urls' => [
                    'add' => $this->generateUrl('app_courses_shop_add'),
                    'token' => $this->generateUrl('app_courses_shop_token'),
                    'current' => $this->generateUrl('app_courses_shop_current'),
                    'list' => $this->generateUrl('app_courses_shop_list', ['publicId' => '00000000000000000000000000']),
                    // Envoi de tout ce qui a ete fait sans reseau (listes, catalogue, prix en rayon), et l'ecran des
                    // conflits.
                    'replay' => $this->generateUrl('app_courses_shop_replay'),
                    'priceBook' => $this->generateUrl('app_courses_shop_price_book'),
                    'conflicts' => $this->generateUrl('app_courses_conflicts'),
                    'show' => $this->generateUrl('app_courses_shopping_list_show', ['publicId' => '00000000000000000000000000']),
                    'card' => $this->generateUrl('app_courses_card', ['key' => 'g00000000000000000000000000']),
                    'rebuy' => $this->generateUrl('app_courses_card_rebuy', ['key' => 'g00000000000000000000000000']),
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

        // Des prix du web comptent aujourd'hui: la copie gardee sur l'appareil porte aussi les prix releves, qu'elle
        // reprend des le lendemain, meme sans reseau (assets/alpine/shop/prices.js).
        $recorded = [];
        foreach ($plan['items'] as $item) {
            if (in_array(CoursePriceObservation::SOURCE_WEB, array_column(CourseShoppingListOptimizer::rowsOf($item), 'source'), true)) {
                $recorded = array_column($this->catalog->assuming(null, fn (): array => $this->optimizer->plan($this->getUser(), $list))['items'], null, 'id');
                break;
            }
        }
        $rows = static function (array $prices) use ($storeId): array|\stdClass {
            $out = [];
            foreach ($prices as $id => $price) {
                $out[$storeId($id)] = self::priceState($price);
            }

            return $out !== [] ? $out : new \stdClass();
        };

        $side = static fn (array $item): array => [
            'prices' => $rows($item['prices']),
            'olds' => $rows($item['olds']),
            'uncosted' => $rows($item['uncosted']),
            'byUnit' => self::byUnitState($item['byUnit'], $storeId),
            'best' => $item['best'] !== null ? $storeId($item['best']) : null,
        ];
        // Une offre comptee se termine un jour, une autre commencera: la copie de l'appareil porte aussi ces prix-la,
        // pour les compter des ce jour-la, meme sans reseau (assets/alpine/shop/prices.js).
        $only = ['types' => [], 'products' => []];
        foreach ($list->getItems() as $line) {
            $only['types'][] = (int) ($line->getGroup() ?? $line->getProduct()?->getGroup())?->getId();
            $only['products'][] = (int) $line->getProduct()?->getId();
        }
        $after = $this->offerEnds->after(
            array_column($plan['items'], null, 'id'),
            $this->catalog->offerStarts($this->getUser(), array_map(static fn (array $ids): array => array_values(array_filter($ids)), $only)),
            fn (): array => array_column($this->optimizer->plan($this->getUser(), $list)['items'], null, 'id'),
            CourseShoppingListOptimizer::rowsOf(...),
            $side,
        );

        // Jour de chaque coche: « À racheter bientôt » n'en tient compte que quelques jours (CourseRebuy::TICK_DAYS).
        $tickDays = $this->gestures->tickDays([$list]);
        $items = [];
        foreach ($plan['items'] as $item) {
            $prices = [];
            foreach ($item['prices'] as $id => $price) {
                $prices[$storeId($id)] = self::priceState($price);
            }
            // Prix anciens: jamais comptes, montres « à vérifier » (le plus recent d'abord).
            $olds = [];
            foreach ($item['olds'] as $id => $price) {
                $olds[$storeId($id)] = self::priceState($price);
            }
            // Prix connus qui ne chiffrent pas la quantite voulue (« reason » dit pourquoi).
            $uncosted = [];
            foreach ($item['uncosted'] as $id => $price) {
                $uncosted[$storeId($id)] = self::priceState($price);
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
                'tickedOn' => $tickDays[$item['id']] ?? null,
                'image' => $item['image'],
                'family' => $item['family'],
                'familyId' => $item['familyId'],
                // Type reparti entre plusieurs: les choix possibles [{key, name, articles}], a envoyer en « type ».
                // Sinon vide.
                'split' => $item['split'],
                // Vrai: le meme produit est aussi a prendre sur cette liste dans une autre unite (les deux lignes
                // restent).
                'otherUnit' => $item['otherUnit'],
                'article' => $item['item']->getGroup() !== null ? $item['item']->getProduct()?->getPublicId() : null,
                'prices' => $prices,
                // Tableau vide rendu comme un objet: l'ecran y cherche par identifiant de magasin.
                'olds' => $olds !== [] ? $olds : new \stdClass(),
                'uncosted' => $uncosted !== [] ? $uncosted : new \stdClass(),
                // Le prix que la ligne prendrait dans une autre sorte d'unite, la ou c'en est un autre.
                'byUnit' => self::byUnitState($item['byUnit'], $storeId),
                // Quantite et unite des totaux ci-dessus: sans reseau, l'ecran change « qty » et « unit », et
                // recalcule.
                'pricedQty' => $item['quantity'],
                'pricedUnit' => $item['unit'],
                'best' => $item['best'] !== null ? $storeId($item['best']) : null,
            ] + (isset($recorded[$item['id']]) ? ['recorded' => $side($recorded[$item['id']])] : [])
                + (isset($after[$item['id']]) ? ['later' => array_map(static fn (string $from, array $later): array => ['from' => $from] + $later, array_keys($after[$item['id']]), $after[$item['id']])] : []);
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
                'created' => $list->getCreatedAt()->format('d/m/Y'),
                'completed' => $list->isCompleted(),
                'archived' => $list->isArchived(),
                'refreshing' => $list->isRefreshingPrices(),
                'refreshedAt' => $list->getPricesRefreshedAt()?->format('d/m/Y à H:i'),
                'note' => $list->getPricesNote(),
                // Derniere recherche des prix du jour, tant que la journee dure: en attente de reponse, acceptee,
                // refusee.
                'dayPrices' => $this->dayPriceResult->status($this->getUser(), $list),
            ],
            // Jour de cet etat: les prix du web qu'il porte ne comptent plus le lendemain.
            'day' => (new \DateTimeImmutable())->format('Y-m-d'),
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
            'budget' => $this->budget->client($this->getUser()),
        ];
    }

    /**
     * Un prix d'une ligne pour l'ecran: « sold », le prix de l'article tel que vendu; « unitText », le meme
     * ramene a l'unite de mesure (null: « unitNote » dit pourquoi).
     *
     * @param array<string, mixed> $price
     * @return array<string, mixed>
     */
    private static function priceState(array $price): array
    {
        return [
            'total' => $price['total'],
            'text' => $price['text'],
            'sold' => $price['sold'],
            'size' => $price['size'],
            'sizePhrase' => $price['sizePhrase'],
            'unitText' => $price['unitText'],
            'unitNote' => $price['unitNote'],
            'weighed' => $price['weighed'],
            'article' => $price['article'],
            'articleId' => $price['articleId'],
            'comparable' => $price['comparable'],
            'cheapest' => $price['cheapest'],
            'deposit' => $price['deposit'],
            'promo' => $price['promo'],
            'old' => $price['old'],
            'reason' => $price['reason'] ?? null,
            'src' => $price['source'],
            'date' => $price['date']->format('d/m/Y'),
            'borrowed' => $price['borrowed'],
            'unitPrice' => $price['unitPrice'],
            'priceUnit' => $price['priceUnit'],
            'content' => $price['content'],
        ];
    }

    /**
     * « byUnit » pour l'ecran: { magasin: { « piece », « mass » ou « volume »: prix } }; un objet vide quand il n'y a rien.
     *
     * @param array<int, array<string, array<string, mixed>>> $byUnit
     * @param callable(int): string                           $storeId
     *
     * @return array<string, array<string, array<string, mixed>>>|\stdClass
     */
    private static function byUnitState(array $byUnit, callable $storeId): array|\stdClass
    {
        $out = [];
        foreach ($byUnit as $id => $kinds) {
            $out[$storeId($id)] = array_map(self::priceState(...), $kinds);
        }

        return $out !== [] ? $out : new \stdClass();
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
