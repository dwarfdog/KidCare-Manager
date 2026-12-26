<?php

namespace App\Service\Course;

use App\Entity\CourseAiChange;
use App\Entity\CourseAuditLog;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseAiChangeRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Destination des articles d'un type de produit vide, et donc destination a donner aux lignes de liste de courses et
 * aux prix du jour qui le designent encore.
 *
 * Seulement d'apres des faits: le journal de Claude (articles deplaces, types reunis, changements faits et non
 * annules), les departs notes par noteDeparture() (ceux faits a la main ne sont pas au journal), et le type que ces
 * articles ont aujourd'hui.
 * Plusieurs types possibles, ou aucun: rien n'est choisi ici, la destination se choisit a l'ecran.
 *
 * En temps normal CourseProductManager::handOver() fait suivre lignes et prix au moment ou le type se vide; ce service
 * traite les cas restants pour CourseProductOrganizer::organize() et de la commande app:courses:repair-list-lines.
 */
final class CourseTypeSuccession
{
    private const ACTION_LEAVE = 'courses.type.leave';
    /** Note par CourseProductManager::merge(): l'article garde, et « merged », celui qu'il a repris. */
    public const ACTION_MERGE = 'courses.product.merge';
    private const POINTERS = ['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class];

    public function __construct(
        private readonly CourseAiChangeRepository $changes,
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductRepository $products,
        private readonly CoursePriceObservationWriter $priceWriter,
        private readonly BankEncryptionService $encryption,
        private readonly CourseArticles $articles,
        private readonly CourseListLineMerger $lines,
        private readonly CourseAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Ce qui designe un type de produit: lignes de liste et prix du jour.
     *
     * @return array{items: list<int>, observations: list<int>} identifiants
     */
    public function pointers(CourseProductGroup $type): array
    {
        $ids = [];
        foreach (self::POINTERS as $key => $class) {
            $ids[$key] = array_map('intval', array_column($this->entityManager->createQuery(sprintf('SELECT e.id FROM %s e WHERE e.group = :type ORDER BY e.id', $class))->setParameter('type', $type)->getScalarResult(), 'id'));
        }

        return $ids;
    }

    /**
     * Les types de produit d'un compte qui n'ont plus d'article en service et que des lignes de liste ou des prix
     * designent encore.
     *
     * @return list<CourseProductGroup>
     */
    public function orphans(User $user): array
    {
        $found = [];
        foreach (self::POINTERS as $class) {
            foreach ($this->entityManager->createQuery(sprintf(
                'SELECT g FROM %s g WHERE g.user = :user AND EXISTS (SELECT e.id FROM %s e WHERE e.group = g) AND NOT EXISTS (SELECT p.id FROM %s p WHERE p.group = g AND p.archivedAt IS NULL)',
                CourseProductGroup::class,
                $class,
                CourseProduct::class
            ))->setParameter('user', $user)->getResult() as $type) {
                $found[(int) $type->getId()] = $type;
            }
        }
        ksort($found);

        return array_values($found);
    }

    /** Un article quitte ce type; $heir: lui-meme, ou la fiche qui l'a repris. A enregistrer par l'appelant. */
    public function noteDeparture(CourseProductGroup $left, CourseProduct $heir): void
    {
        $this->auditLogger->record($left->getUser(), self::ACTION_LEAVE, 'course_product_group', $left->getPublicId(), ['product' => $heir->getPublicId(), 'to' => $heir->getGroup()?->getPublicId()]);
    }

    /**
     * Les types en service ou sont passes les articles de celui-ci, avec le nombre d'articles suivis vers chacun.
     *
     * Un article qui n'a plus de type est sa propre destination (« product »).
     *
     * @return list<array{type: ?CourseProductGroup, product: ?CourseProduct, articles: int}> vide: aucune destination
     *     connue; plusieurs: le choix se fait a l'ecran
     */
    public function destinations(User $user, CourseProductGroup $type): array
    {
        $found = [];
        $add = function (?CourseProductGroup $to, string $follower) use (&$found, $type, $user): void {
            if ($to !== null && $to !== $type && $to->getUser() === $user && !$to->isArchived() && $this->products->count(['group' => $to, 'archivedAt' => null]) > 0) {
                $found[(int) $to->getId()] ??= ['type' => $to, 'product' => null, 'followers' => []];
                $found[(int) $to->getId()]['followers'][$follower] = true;
            }
        };
        foreach ($this->departures($user, $type) as ['change' => $change, 'before' => $before, 'after' => $after]) {
            if ($change->getKind() !== 'move') {
                // Type reuni a un autre (« into »); un simple changement de nom garde le meme type et n'indique aucune
                // destination.
                $add($this->typeOf($user, $before['into'] ?? null), 'type');
                continue;
            }
            $product = $change->getProduct();
            $follower = $product !== null ? $product->getPublicId() : $change->getPublicId();
            $add($this->typeOf($user, $after['group'] ?? null), $follower);
            if ($product !== null && !$product->isArchived()) {
                $add($product->getGroup(), $follower);
            }
        }
        foreach ($this->entityManager->createQuery(sprintf('SELECT a.context FROM %s a WHERE a.user = :user AND a.action = :action AND a.entityPublicId = :type ORDER BY a.id', CourseAuditLog::class))
            ->setParameter('user', $user)->setParameter('action', self::ACTION_LEAVE)->setParameter('type', $type->getPublicId())->getArrayResult() as ['context' => $left]) {
            $product = $this->products->findOneForUserByPublicId($user, (string) ($left['product'] ?? ''));
            if ($product === null || $product->isArchived()) {
                $add($this->typeOf($user, $left['to'] ?? null), (string) ($left['product'] ?? ''));
            } elseif ($product->getGroup() === null) {
                $found['p' . $product->getId()] = ['type' => null, 'product' => $product, 'followers' => [$product->getPublicId() => true]];
            } else {
                $add($product->getGroup(), $product->getPublicId());
            }
        }
        ksort($found, SORT_STRING);

        return array_map(static fn (array $one): array => ['type' => $one['type'], 'product' => $one['product'], 'articles' => count($one['followers'])], array_values($found));
    }

    /**
     * Ce que designe aujourd'hui un type demande par un appareil qui ne sait pas encore ce qu'il est devenu: lui-meme
     * tant qu'il est en service; reuni a un autre (ou vide), le type ou l'article ou tous ses articles sont passes.
     *
     * Plusieurs destinations, ou aucune: lui-meme, et la liste propose les choix (choices()) ou garde son nom, sans
     * prix.
     *
     * @return array{type: ?CourseProductGroup, product: ?CourseProduct}
     */
    public function current(User $user, CourseProductGroup $type): array
    {
        if ($type->isArchived() || $this->products->count(['group' => $type, 'archivedAt' => null]) === 0) {
            $destinations = $this->destinations($user, $type);
            if (count($destinations) === 1) {
                return ['type' => $destinations[0]['type'], 'product' => $destinations[0]['product']];
            }
        }

        return ['type' => $type, 'product' => null];
    }

    /**
     * L'article lui-meme, ou celui qui l'a repris (« Fusionner », journal des actions) s'il est archive; null: archive,
     * et repris par aucun.
     */
    public function heir(User $user, CourseProduct $product): ?CourseProduct
    {
        $last = $this->last($user, $product)['product'];

        return $last->isArchived() ? null : $last;
    }

    /**
     * Le dernier article d'une suite de reunions, en service ou non.
     *
     * @return array{product: CourseProduct, deleted: bool} deleted: il avait ete reuni a un article supprime depuis
     */
    public function last(User $user, CourseProduct $product): array
    {
        for ($step = 0; $step < 10 && $product->isArchived(); ++$step) {
            $next = null;
            $merged = false;
            foreach ($this->entityManager->createQuery(sprintf('SELECT a.entityPublicId, a.context FROM %s a WHERE a.user = :user AND a.action = :action AND a.context LIKE :merged ORDER BY a.id DESC', CourseAuditLog::class))
                ->setParameter('user', $user)->setParameter('action', self::ACTION_MERGE)->setParameter('merged', '%' . $product->getPublicId() . '%')->getArrayResult() as $row) {
                if (($row['context']['merged'] ?? null) === $product->getPublicId()) {
                    $merged = true;
                    $next = $this->products->findOneForUserByPublicId($user, (string) $row['entityPublicId']);
                    break;
                }
            }
            if ($next === null) {
                return ['product' => $product, 'deleted' => $merged];
            }
            $product = $next;
        }

        return ['product' => $product, 'deleted' => false];
    }

    /**
     * Fait passer d'un type a un autre les lignes de liste et les prix du jour, et le note dans le journal: annuler le
     * deplacement des articles les rendra a leur type d'avant, comme s'ils avaient suivi au moment du deplacement.
     *
     * @return array{items: list<int>, observations: list<int>, journal: ?int, lines: list<array<string, mixed>>} journal: le changement qui les rendra,
     *                                                                 null s'il n'y en a pas; lines: les lignes reunies (CourseListLineMerger)
     */
    public function repoint(User $user, CourseProductGroup $from, CourseProductGroup $to): array
    {
        $this->entityManager->flush();
        $moved = $this->pointers($from);
        foreach (self::POINTERS as $key => $class) {
            if ($moved[$key] !== []) {
                $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = :to WHERE e.group = :from', $class))->setParameter('to', $to)->setParameter('from', $from)->execute();
            }
        }
        $this->priceWriter->touch();
        $last = null;
        foreach ($this->departures($user, $from) as $departure) {
            $goal = $departure['change']->getKind() === 'move' ? ($departure['after']['group'] ?? null) : ($departure['before']['into'] ?? null);
            if ($goal === $to->getPublicId()) {
                $last = $departure;
            }
        }
        if ($last !== null) {
            $before = $last['before'];
            foreach (array_keys(self::POINTERS) as $key) {
                $before[$key] = array_values(array_unique([...array_map('intval', (array) ($before[$key] ?? [])), ...$moved[$key]]));
            }
            $last['change']->setEncryptedBefore((string) $this->encryption->encrypt(json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
        }
        $this->entityManager->flush();

        return $moved + ['journal' => $last !== null ? $last['change']->getId() : null, 'lines' => $this->lines->merge($user, $to)];
    }

    /**
     * Les choix a proposer pour une ligne dont le type a ete reparti: vide quand il a encore un article, ou moins de
     * deux destinations.
     *
     * @return list<array{key: string, name: string, cardName: ?string, articles: int}> cardName: libelle de la fiche, si le nom ne le dit pas; key: « g… » (type) ou « p… » (article sans type)
     */
    public function choices(User $user, CourseProductGroup $type): array
    {
        if ($this->products->count(['group' => $type, 'archivedAt' => null]) > 0) {
            return [];
        }
        $destinations = $this->destinations($user, $type);

        return count($destinations) < 2 ? [] : array_map(fn (array $one): array => [
            'key' => $one['type'] !== null ? 'g' . $one['type']->getPublicId() : 'p' . $one['product']?->getPublicId(),
            'name' => $one['type'] !== null ? (string) $this->encryption->decrypt($one['type']->getEncryptedName()) : ($one['product'] !== null ? $this->articles->label($one['product']) : ''),
            'cardName' => $one['type'] === null && $one['product'] !== null ? $this->articles->cardName($one['product']) : null,
            'articles' => $one['articles'],
        ], $destinations);
    }

    /**
     * Les changements faits, et non annules, qui ont retire des articles a ce type, du plus ancien au plus recent.
     *
     * @return list<array{change: CourseAiChange, before: array<string, mixed>, after: array<string, mixed>}>
     */
    private function departures(User $user, CourseProductGroup $type): array
    {
        $found = [];
        foreach ($this->changes->findBy(['user' => $user, 'kind' => ['move', 'rename', 'join'], 'status' => CourseAiChange::STATUS_APPLIED], ['id' => 'ASC']) as $change) {
            $before = $this->read($change->getEncryptedBefore());
            if (($before['group'] ?? null) === $type->getPublicId()) {
                $found[] = ['change' => $change, 'before' => $before, 'after' => $this->read($change->getEncryptedAfter())];
            }
        }

        return $found;
    }

    private function typeOf(User $user, mixed $publicId): ?CourseProductGroup
    {
        return is_string($publicId) && $publicId !== '' ? $this->groups->findOneForUserByPublicId($user, $publicId) : null;
    }

    /** @return array<string, mixed> */
    private function read(string $payload): array
    {
        $state = $payload !== '' ? json_decode((string) $this->encryption->decrypt($payload), true) : null;

        return is_array($state) ? $state : [];
    }
}
