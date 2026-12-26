<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiChange;
use App\Entity\CourseAuditLog;
use App\Entity\CourseCategory;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Repository\CourseAiChangeRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\UlidGenerator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Journal de ce que Claude change dans le catalogue (rangement du catalogue et recherche des produits; pas
 * la lecture des tickets), avec l'etat precedent. Mode mixte:
 *
 *  - attend l'accord de l'utilisateur (un par un ou par lot): rattacher a un autre nom usuel un article qui en a
 *    deja un (recherche des produits). Les propositions de renommer ou de reunir deja enregistrees se decident aussi;
 *  - sont faits tout de suite et s'annulent apres coup: le premier nom usuel d'un article qui n'en avait pas,
 *    et les complements simples d'une fiche (sous-categorie, contenance sure, nombre d'unites, marque,
 *    code-barres, photo) ou d'un nom usuel (unite de comparaison). Un complement ne s'annule que si la fiche
 *    n'a pas ete retouchee depuis: champ par champ, seul ce qui vaut encore ce que Claude avait pose revient a sa
 *    valeur precedente;
 *  - une proposition refusee n'est plus presentee a l'identique.
 *
 * Les fusions de fiches d'articles ne passent pas ici: elles restent des propositions de la page des
 * rapprochements, et ne s'annulent pas une fois acceptees. La famille d'un produit est notee pour memoire
 * mais ne s'annule pas ici (les tickets confirmes et la Banque la suivent): elle se change dans la fiche.
 */
final class CourseAiJournal
{
    public const KIND_RENAME = 'rename';
    public const KIND_JOIN = 'join';
    public const KIND_MOVE = 'move';
    public const KIND_NAME = 'name';
    public const KIND_FILL = 'fill';
    public const KIND_UNIT = 'unit';

    /** Ce qui attend un accord. */
    public const PROPOSALS = [self::KIND_RENAME, self::KIND_JOIN, self::KIND_MOVE];

    public const ORIGIN_TIDY = 'tidy';
    public const ORIGIN_RESEARCH = 'research';

    private string $batch = '';
    private string $origin = '';
    /** @var array<int, array<string, true>> propositions deja en attente, deja refusees ou annulees, par utilisateur */
    private array $known = [];
    /** @var array<int, array{fields: array<int, array<string, true>>, names: array<int, true>, units: array<string, true>}> ce qui a ete annule, par utilisateur */
    private array $barred = [];

    public function __construct(
        private readonly CourseAiChangeRepository $changes,
        private readonly CourseAiJournalView $view,
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductRepository $products,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseProductManager $productManager,
        private readonly \App\Service\Course\CourseListLineMerger $lines,
        private readonly \App\Service\Course\CourseTypeSuccession $succession,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Ouvre un lot: tout ce qui est note ensuite vient de la meme demande. */
    public function begin(string $origin): string
    {
        $this->origin = $origin;
        $this->known = [];
        $this->barred = [];

        return $this->batch = UlidGenerator::generate();
    }

    // Ce qui attend un accord.

    /**
     * Propose de rattacher a un autre nom usuel un article qui en a deja un. Faux: deja en attente, ou deja refuse a
     * l'identique.
     */
    public function proposeMove(User $user, CourseProduct $product, string $name): bool
    {
        $group = $product->getGroup();

        return $this->propose($user, self::KIND_MOVE, $product, 'move|' . $product->getPublicId() . '|' . CourseProductOrganizer::key($name),
            ['group' => $group?->getPublicId(), 'name' => $group !== null ? $this->organizer->groupName($group) : null], ['name' => $name]);
    }

    // Ce qui a ete annule.

    /**
     * Faux quand ce champ a ete vide a la main sur la fiche, ou que ce complement (« subcategory », « quantity »,
     * « unitCount », « brand », « barcode », « image ») y a ete annule: une annulation vaut « ne plus proposer »,
     * Claude ne le repose pas.
     */
    public function mayFill(User $user, CourseProduct $product, string $field): bool
    {
        $barred = $this->barredOf($user);

        return !isset($barred['fields'][(int) $product->getId()][$field]) && !isset($barred['cleared'][$product->getPublicId()][$field]);
    }

    /** Faux quand le nom usuel donne par Claude a cet article a ete annule: Claude ne lui en redonne pas. */
    public function mayName(User $user, CourseProduct $product): bool
    {
        return !isset($this->barredOf($user)['names'][(int) $product->getId()]);
    }

    /** Faux quand l'unite de comparaison posee par Claude sur ce nom usuel a ete annulee. */
    public function mayUnit(User $user, CourseProductGroup $group): bool
    {
        return !isset($this->barredOf($user)['units'][$group->getPublicId()]);
    }

    // Ce qui est fait tout de suite.

    /** Un article sans nom usuel vient d'en recevoir un (nom cree pour lui, ou nom existant qu'il rejoint). */
    public function named(User $user, CourseProduct $product, CourseProductGroup $group, bool $created, array $state = []): void
    {
        [$carriedBefore, $carriedAfter] = $this->carried($product, $state, null, $group);
        $this->record($user, self::KIND_NAME, CourseAiChange::STATUS_APPLIED, $product, ['group' => null] + $carriedBefore, ['group' => $group->getPublicId(), 'name' => $this->organizer->groupName($group), 'created' => $created] + $carriedAfter);
    }

    /**
     * Ce qu'un changement de type emporte avec lui, a relever avant le changement et a passer a named() ou
     * moved(): la famille et la sous-categorie de l'article (il prend celles de son nouveau type), les lignes
     * de liste, les prix du jour et la photo de son ancien type (ils suivent quand ce type ne regroupe plus
     * rien). Annuler le changement les rend.
     *
     * @return array<string, mixed>
     */
    public function beforeMove(CourseProduct $product): array
    {
        $state = ['category' => $product->getCategory()?->getId(), 'subcategory' => $product->getSubcategory()?->getId(), 'categoryByUser' => $product->isCategoryByUser(), 'items' => [], 'observations' => [], 'picture' => null];
        $from = $product->getGroup();
        if ($from !== null && $from->getId() !== null) {
            foreach (['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class] as $key => $class) {
                $state[$key] = array_map('intval', array_column($this->entityManager->createQuery(sprintf('SELECT e.id FROM %s e WHERE e.group = :from', $class))->setParameter('from', $from)->getScalarResult(), 'id'));
            }
            $state['picture'] = $from->getPictureRef();
        }

        return $state;
    }

    /**
     * Un article qui avait deja un type vient d'etre range sous un autre (rangement par types de produit): fait tout de
     * suite, annulable.
     */
    public function moved(User $user, CourseProduct $product, CourseProductGroup $from, CourseProductGroup $to, bool $created, array $state = []): void
    {
        [$carriedBefore, $carriedAfter] = $this->carried($product, $state, $from, $to);
        $this->record($user, self::KIND_MOVE, CourseAiChange::STATUS_APPLIED, $product,
            ['group' => $from->getPublicId(), 'name' => $this->organizer->groupName($from)] + $carriedBefore,
            ['group' => $to->getPublicId(), 'name' => $this->organizer->groupName($to), 'created' => $created] + $carriedAfter);
    }

    /**
     * De ce que beforeMove() avait releve, ce qui a effectivement suivi l'article vers son nouveau type.
     *
     * @param array<string, mixed> $state
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} a joindre a l'etat d'avant, et a l'etat d'apres
     */
    private function carried(CourseProduct $product, array $state, ?CourseProductGroup $from, CourseProductGroup $to): array
    {
        if (!array_key_exists('category', $state)) {
            return [[], []];
        }
        $before = ['category' => $state['category'], 'subcategory' => $state['subcategory'] ?? null, 'categoryByUser' => (bool) ($state['categoryByUser'] ?? false)];
        $after = ['category' => $product->getCategory()?->getId(), 'subcategory' => $product->getSubcategory()?->getId()];
        if ($from !== null && $to->getId() !== null) {
            foreach (['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class] as $key => $class) {
                $ids = array_map('intval', (array) ($state[$key] ?? []));
                if ($ids !== []) {
                    $before[$key] = array_map('intval', array_column($this->entityManager->createQuery(sprintf('SELECT e.id FROM %s e WHERE e.group = :to AND e.id IN (:ids)', $class))->setParameter('to', $to)->setParameter('ids', $ids)->getScalarResult(), 'id'));
                    if ($key === 'items' && $to->getUser() !== null) {
                        // Une ligne arrivee puis reunie a une autre: annuler les separera
                        // (CourseListLineMerger::release()).
                        $before[$key] = array_values(array_unique([...$before[$key], ...$this->lines->gone($to->getUser(), $ids)]));
                    }
                }
            }
            if (is_string($state['picture'] ?? null) && $from->getPictureRef() === null && $to->getPictureRef() === $state['picture']) {
                $before['picture'] = $state['picture'];
            }
        }

        return [$before, $after];
    }

    /**
     * Un type de produit vient d'etre renomme (tous ses articles gardent ce type, sous un nom plus large): fait tout de
     * suite, annulable.
     */
    public function renamed(User $user, CourseProductGroup $group, string $nameBefore): void
    {
        $this->record($user, self::KIND_RENAME, CourseAiChange::STATUS_APPLIED, null,
            ['group' => $group->getPublicId(), 'name' => $nameBefore], ['name' => $this->organizer->groupName($group)]);
    }

    /** Faux quand un renommage de ce type a ete annule: Claude ne le renomme pas et n'en retire aucun article. */
    public function mayRename(User $user, CourseProductGroup $group): bool
    {
        return !isset($this->barredOf($user)['renames'][$group->getPublicId()]);
    }

    /** Faux quand un changement de type fait par Claude sur cet article a ete annule: Claude ne le deplace pas. */
    public function mayMove(User $user, CourseProduct $product): bool
    {
        return !isset($this->barredOf($user)['moves'][(int) $product->getId()]);
    }

    /**
     * Retire les propositions encore en attente (renommer, reunir, rattacher): un rangement complet par types de
     * produit les rend sans objet. A enregistrer par l'appelant.
     */
    public function dropPending(User $user): int
    {
        $dropped = 0;
        foreach ($this->changes->findBy(['user' => $user, 'kind' => self::PROPOSALS, 'status' => CourseAiChange::STATUS_PROPOSED]) as $change) {
            $this->entityManager->remove($change);
            ++$dropped;
        }
        $this->known = [];

        return $dropped;
    }

    /**
     * Etat des champs d'une fiche que Claude peut completer; a prendre avant, puis a donner a filled().
     *
     * @return array<string, mixed>
     */
    public function snapshot(CourseProduct $product): array
    {
        return [
            'category' => $product->getCategory()?->getName(),
            'subcategory' => $product->getSubcategory()?->getId(),
            'subcategoryName' => $product->getSubcategory()?->getName(),
            'quantity' => $product->getPackageQuantity(),
            'contentUnit' => $product->getContentUnit(),
            'contentSource' => $product->getContentSource(),
            'unitCount' => $product->getUnitCount(),
            'brand' => $product->getEncryptedBrand() !== null ? $this->encryption->decrypt($product->getEncryptedBrand()) : null,
            'precision' => $this->organizer->precision($product),
            'barcode' => $product->getBarcode(),
            'barcodeSource' => $product->getBarcodeSource(),
            'image' => $product->getImageUrl(),
        ];
    }

    /**
     * Note ce qui a change sur la fiche depuis $before (rien si rien n'a change).
     *
     * @param array<string, mixed> $before
     */
    public function filled(User $user, CourseProduct $product, array $before): void
    {
        $after = $this->snapshot($product);
        $changed = array_filter(array_keys($after), static fn (string $field): bool => !self::same($before[$field] ?? null, $after[$field]));
        if ($changed === []) {
            return;
        }
        $keep = static fn (array $state): array => array_intersect_key($state, array_flip($changed));
        $this->record($user, self::KIND_FILL, CourseAiChange::STATUS_APPLIED, $product, $keep($before), $keep($after));
    }

    /** L'unite de comparaison d'un nom usuel vient d'etre posee ou changee. */
    public function unit(User $user, CourseProductGroup $group, ?string $unitBefore, ?string $labelBefore): void
    {
        if ($unitBefore === $group->getCompareUnit() && $labelBefore === $group->getCompareLabel()) {
            return;
        }
        $this->record($user, self::KIND_UNIT, CourseAiChange::STATUS_APPLIED, null,
            ['group' => $group->getPublicId(), 'name' => $this->organizer->groupName($group), 'unit' => $unitBefore, 'label' => $labelBefore],
            ['unit' => $group->getCompareUnit(), 'label' => $group->getCompareLabel()]);
    }

    // Lecture.

    public function pendingCount(User $user): int
    {
        return $this->changes->count(['user' => $user, 'status' => CourseAiChange::STATUS_PROPOSED]);
    }

    /**
     * Les propositions en attente, lot par lot, du plus recent au plus ancien.
     *
     * @return list<array{batch: string, origin: string, at: \DateTimeInterface, changes: list<array<string, mixed>>}>
     */
    public function pending(User $user): array
    {
        return $this->view->batches($this->changes->findBy(['user' => $user, 'status' => CourseAiChange::STATUS_PROPOSED], ['id' => 'DESC']));
    }

    /**
     * Ce que Claude a fait ou ce qui a ete decide, lot par lot, du plus recent au plus ancien.
     *
     * @param list<string>|null $kinds ne garder que ces natures de changement
     *
     * @return list<array{batch: string, origin: string, at: \DateTimeInterface, changes: list<array<string, mixed>>}>
     */
    public function history(User $user, int $limit = 300, ?array $kinds = null): array
    {
        $query = $this->changes->createQueryBuilder('c')->leftJoin('c.product', 'p')->addSelect('p')
            ->andWhere('c.user = :user')->andWhere('c.status <> :proposed')
            ->setParameter('user', $user)->setParameter('proposed', CourseAiChange::STATUS_PROPOSED)
            ->orderBy('c.id', 'DESC')->setMaxResults($limit);
        if ($kinds !== null && $kinds !== []) {
            $query->andWhere('c.kind IN (:kinds)')->setParameter('kinds', $kinds);
        }

        return $this->view->batches($query->getQuery()->getResult());
    }

    /**
     * Nombre de changements faits ou decides, par nature (rename, join, move, name, fill, unit).
     *
     * @return array<string, int>
     */
    public function historyCounts(User $user): array
    {
        $counts = [];
        foreach ($this->changes->createQueryBuilder('c')->select('c.kind AS kind, COUNT(c.id) AS total')
            ->andWhere('c.user = :user')->andWhere('c.status <> :proposed')
            ->setParameter('user', $user)->setParameter('proposed', CourseAiChange::STATUS_PROPOSED)
            ->groupBy('c.kind')->getQuery()->getArrayResult() as $row) {
            $counts[(string) $row['kind']] = (int) $row['total'];
        }

        return $counts;
    }

    // Decisions.

    /**
     * Applique une proposition. A enregistrer par l'appelant.
     *
     * @return 'applied'|'stale'|'ignored' « stale »: elle n'avait plus cours (le nom a change ou l'article est archive), elle est retiree
     */
    public function accept(User $user, CourseAiChange $change): string
    {
        if ($change->getUser() !== $user || $change->getStatus() !== CourseAiChange::STATUS_PROPOSED) {
            return 'ignored';
        }
        [$before, $after] = [$this->read($change->getEncryptedBefore()), $this->read($change->getEncryptedAfter())];
        $name = (string) ($after['name'] ?? '');
        $done = false;
        if ($change->getKind() === self::KIND_RENAME) {
            $group = $this->activeGroup($user, $before['group'] ?? null);
            if ($group !== null && $name !== '' && CourseProductOrganizer::key($this->organizer->groupName($group)) === CourseProductOrganizer::key((string) ($before['name'] ?? ''))) {
                $holder = $this->holder($user, $name, $group);
                if ($holder !== null) {
                    // Le nom vise est deja celui d'un autre nom usuel: renommer revient a les reunir.
                    $before += $this->merge($group, $holder) + ['into' => $holder->getPublicId()];
                } else {
                    $this->organizer->rename($group, $name, true);
                }
                $done = true;
            }
        } elseif ($change->getKind() === self::KIND_JOIN) {
            $group = $this->activeGroup($user, $before['group'] ?? null);
            $into = $this->activeGroup($user, $after['group'] ?? null);
            if ($group !== null && $into !== null && $group !== $into) {
                $before += $this->merge($group, $into) + ['into' => $into->getPublicId()];
                $done = true;
            }
        } elseif ($change->getKind() === self::KIND_MOVE) {
            $product = $change->getProduct();
            if ($product !== null && !$product->isArchived() && $name !== '' && $product->getGroup()?->getPublicId() === ($before['group'] ?? null)) {
                $from = $product->getGroup();
                $state = $this->beforeMove($product);
                $this->organizer->assign($user, $product, $name, true);
                $after['group'] = $product->getGroup()?->getPublicId();
                if ($product->getGroup() !== null) {
                    [$carriedBefore, $carriedAfter] = $this->carried($product, $state, $from, $product->getGroup());
                    $before += $carriedBefore;
                    $after += $carriedAfter;
                }
                $done = true;
            }
        }
        if (!$done) {
            $this->entityManager->remove($change);

            return 'stale';
        }
        $change->setEncryptedBefore($this->write($before))->setEncryptedAfter($this->write($after))->setStatus(CourseAiChange::STATUS_APPLIED);

        return 'applied';
    }

    /** Refuse une proposition: elle ne sera plus presentee a l'identique. */
    public function refuse(User $user, CourseAiChange $change): bool
    {
        if ($change->getUser() !== $user || $change->getStatus() !== CourseAiChange::STATUS_PROPOSED) {
            return false;
        }
        $change->setStatus(CourseAiChange::STATUS_REFUSED);

        return true;
    }

    /**
     * Annule un changement fait (par Claude d'office, ou accepte). A enregistrer par l'appelant.
     *
     * @return 'undone'|'partial'|'touched'|'gone'|'ignored' « partial »: une partie de la fiche avait ete retouchee et n'a pas bouge;
     *                                                      « touched »: tout avait ete retouche, rien n'a bouge;
     *                                                      « gone »: l'article ou le type n'est plus en service, rien n'a bouge
     */
    public function undo(User $user, CourseAiChange $change): string
    {
        if ($change->getUser() !== $user || $change->getStatus() !== CourseAiChange::STATUS_APPLIED) {
            return 'ignored';
        }
        if ($this->view->gone($change)) {
            return 'gone';
        }
        [$before, $after] = [$this->read($change->getEncryptedBefore()), $this->read($change->getEncryptedAfter())];
        $product = $change->getProduct();
        $result = 'touched';
        switch ($change->getKind()) {
            case self::KIND_RENAME:
            case self::KIND_JOIN:
                $group = $this->groups->findOneForUserByPublicId($user, (string) ($before['group'] ?? ''));
                if ($group === null) {
                    break;
                }
                if (isset($before['into'])) {
                    $into = $this->groups->findOneForUserByPublicId($user, (string) $before['into']);
                    if ($into !== null && $group->isArchived() && $this->holder($user, $this->organizer->groupName($group), $group) === null) {
                        $this->unmerge($user, $group, $into, $before);
                        $result = 'undone';
                    }
                } elseif (!$group->isArchived() && CourseProductOrganizer::key($this->organizer->groupName($group)) === CourseProductOrganizer::key((string) ($after['name'] ?? ''))
                    && $this->holder($user, (string) ($before['name'] ?? ''), $group) === null) {
                    $this->organizer->rename($group, (string) $before['name'], true);
                    $result = 'undone';
                }
                break;
            case self::KIND_MOVE:
            case self::KIND_NAME:
                if ($product !== null && $product->getGroup() !== null && $product->getGroup()->getPublicId() === ($after['group'] ?? null)) {
                    $left = $product->getGroup();
                    $back = $this->revive($user, $before['group'] ?? null);
                    $product->setGroup($back);
                    // La famille et la sous-categorie prises au type quitte reviennent, si elles n'ont pas ete
                    // retouchees depuis.
                    if (array_key_exists('category', $before) && $product->getCategory()?->getId() === ($after['category'] ?? null) && $product->getSubcategory()?->getId() === ($after['subcategory'] ?? null)) {
                        $category = $before['category'] !== null ? $this->entityManager->find(CourseCategory::class, (int) $before['category']) : null;
                        $sub = ($before['subcategory'] ?? null) !== null ? $this->entityManager->find(CourseSubcategory::class, (int) $before['subcategory']) : null;
                        if ($category !== null || $before['category'] === null) {
                            $product->setCategory($category)->setSubcategory($sub !== null && $sub->getCategory() === $category ? $sub : null)->setCategoryByUser((bool) ($before['categoryByUser'] ?? false));
                        }
                    }
                    $this->entityManager->flush();
                    // Les lignes de liste, les prix du jour et la photo qui avaient suivi l'article reviennent a son
                    // type precedent.
                    if ($back !== null && $back !== $left) {
                        foreach (['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class] as $key => $class) {
                            $ids = array_values(array_map('intval', (array) ($before[$key] ?? [])));
                            if ($key === 'items') {
                                $ids = $this->lines->release($user, $ids, $left, $back);
                            }
                            if ($ids !== []) {
                                $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = :to WHERE e.group = :from AND e.id IN (:ids)', $class))->setParameter('to', $back)->setParameter('from', $left)->setParameter('ids', $ids)->execute();
                            }
                        }
                        if (is_string($before['picture'] ?? null) && $left->getPictureRef() === $before['picture'] && $back->getPictureRef() === null) {
                            $back->setPictureRef($before['picture']);
                            $left->setPictureRef(null);
                        }
                    }
                    // Un nom usuel cree pour cet article et que plus rien ne porte disparait avec lui; une ligne de
                    // liste ou un prix du jour ajoute depuis sur ce nom suit l'article.
                    if (($after['created'] ?? false) && $this->products->count(['group' => $left]) === 0) {
                        $this->productManager->handOver($left, $product, $product);
                        if ($this->succession->pointers($left)['items'] === []) {
                            $left->archive();
                        }
                    }
                    $result = 'undone';
                }
                break;
            case self::KIND_UNIT:
                $group = $this->activeGroup($user, $before['group'] ?? null);
                if ($group !== null && !$group->isCompareByUser() && $group->getCompareUnit() === ($after['unit'] ?? null) && $group->getCompareLabel() === ($after['label'] ?? null)) {
                    $group->setCompare($before['unit'] ?? null, $before['label'] ?? null);
                    $result = 'undone';
                }
                break;
            case self::KIND_FILL:
                $result = $product !== null ? $this->unfill($product, $before, $after) : 'touched';
                break;
        }
        if ($result !== 'touched') {
            $change->setStatus(CourseAiChange::STATUS_UNDONE);
            // Annuler vaut « ne plus proposer »: ce qui est connu ou barre sera relu.
            $this->known = [];
            $this->barred = [];
        }

        return $result;
    }

    public function find(User $user, string $publicId): ?CourseAiChange
    {
        return $this->changes->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    // Fonctions internes.

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function propose(User $user, string $kind, ?CourseProduct $product, string $signature, array $before, array $after): bool
    {
        if (isset($this->knownOf($user)[$signature])) {
            return false;
        }
        $this->known[(int) $user->getId()][$signature] = true;
        $this->record($user, $kind, CourseAiChange::STATUS_PROPOSED, $product, $before, $after + ['signature' => $signature]);

        return true;
    }

    /**
     * Les propositions en attente, refusees ou acceptees puis annulees (par leur signature): aucune n'est presentee une
     * seconde fois.
     *
     * @return array<string, true>
     */
    private function knownOf(User $user): array
    {
        $userId = (int) $user->getId();
        if (!isset($this->known[$userId])) {
            $this->known[$userId] = [];
            foreach ($this->changes->findBy(['user' => $user, 'kind' => self::PROPOSALS, 'status' => [CourseAiChange::STATUS_PROPOSED, CourseAiChange::STATUS_REFUSED, CourseAiChange::STATUS_UNDONE]]) as $known) {
                $after = $this->read($known->getEncryptedAfter());
                $this->known[$userId][(string) ($after['signature'] ?? '')] = true;
            }
        }

        return $this->known[$userId];
    }

    /**
     * Ce que Claude avait fait d'office et qui a ete annule: par fiche les complements, les fiches
     * dont le premier nom usuel a ete annule, les noms usuels dont l'unite de comparaison a ete annulee.
     *
     * @return array{fields: array<int, array<string, true>>, cleared: array<string, array<string, true>>, names: array<int, true>, units: array<string, true>, moves: array<int, true>, renames: array<string, true>}
     */
    private function barredOf(User $user): array
    {
        $userId = (int) $user->getId();
        if (!isset($this->barred[$userId])) {
            $barred = ['fields' => [], 'cleared' => [], 'names' => [], 'units' => [], 'moves' => [], 'renames' => []];
            foreach ($this->changes->findBy(['user' => $user, 'kind' => [self::KIND_FILL, self::KIND_NAME, self::KIND_UNIT, self::KIND_MOVE, self::KIND_RENAME], 'status' => CourseAiChange::STATUS_UNDONE]) as $undone) {
                $productId = (int) $undone->getProduct()?->getId();
                if ($undone->getKind() === self::KIND_MOVE) {
                    $barred['moves'][$productId] = true;
                } elseif ($undone->getKind() === self::KIND_RENAME) {
                    $barred['renames'][(string) ($this->read($undone->getEncryptedBefore())['group'] ?? '')] = true;
                } elseif ($undone->getKind() === self::KIND_UNIT) {
                    $barred['units'][(string) ($this->read($undone->getEncryptedBefore())['group'] ?? '')] = true;
                } elseif ($undone->getKind() === self::KIND_NAME) {
                    $barred['names'][$productId] = true;
                } else {
                    foreach (array_keys($this->read($undone->getEncryptedAfter())) as $field) {
                        $barred['fields'][$productId][(string) $field] = true;
                    }
                }
            }
            // Un champ vide a la main sur la fiche (CourseProductManager::noteCleared()) reste vide.
            foreach ($this->entityManager->createQuery(sprintf('SELECT a.entityPublicId AS product, a.context FROM %s a WHERE a.user = :user AND a.action = :action', CourseAuditLog::class))
                ->setParameter('user', $user)->setParameter('action', CourseProductManager::ACTION_CLEAR)->getArrayResult() as $row) {
                foreach ((array) ($row['context']['fields'] ?? []) as $field) {
                    $barred['cleared'][(string) $row['product']][(string) $field] = true;
                }
            }
            $this->barred[$userId] = $barred;
        }

        return $this->barred[$userId];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function record(User $user, string $kind, string $status, ?CourseProduct $product, array $before, array $after): void
    {
        if ($this->batch === '') {
            $this->begin($this->origin !== '' ? $this->origin : self::ORIGIN_TIDY);
        }
        $change = (new CourseAiChange())->setUser($user)->setBatchId($this->batch)->setKind($kind)->setProduct($product)
            ->setEncryptedBefore($this->write($before))->setEncryptedAfter($this->write($after + ['origin' => $this->origin]));
        $change->setStatus($status);
        $this->entityManager->persist($change);
    }

    /**
     * Reunit $from a $into et rend de quoi defaire: articles, lignes de liste et prix releves deplaces, photo reprise.
     *
     * @return array{products: list<string>, items: list<int>, observations: list<int>, picture: ?string}
     */
    private function merge(CourseProductGroup $from, CourseProductGroup $into): array
    {
        $moved = ['products' => [], 'items' => [], 'observations' => [], 'picture' => null];
        foreach ($this->products->findBy(['group' => $from]) as $product) {
            $product->setGroup($into);
            $moved['products'][] = $product->getPublicId();
        }
        $this->entityManager->flush();
        // Ce qui designait l'ancien nom usuel suit le nouveau.
        foreach (['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class] as $key => $class) {
            $moved[$key] = array_map('intval', array_column($this->entityManager->createQuery(sprintf('SELECT e.id FROM %s e WHERE e.group = :from', $class))->setParameter('from', $from)->getScalarResult(), 'id'));
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = :to WHERE e.group = :from', $class))->setParameter('to', $into)->setParameter('from', $from)->execute();
        }
        if ($into->getPictureRef() === null && $from->getPictureRef() !== null) {
            $moved['picture'] = $from->getPictureRef();
            $into->setPictureRef($from->getPictureRef());
            $from->setPictureRef(null);
        }
        $from->archive();
        if ($into->getUser() !== null) {
            $this->lines->merge($into->getUser(), $into);
        }

        return $moved;
    }

    /** @param array<string, mixed> $moved ce que merge() avait rendu */
    private function unmerge(User $user, CourseProductGroup $group, CourseProductGroup $into, array $moved): void
    {
        $group->restore();
        foreach ((array) ($moved['products'] ?? []) as $publicId) {
            $product = $this->products->findOneForUserByPublicId($user, (string) $publicId);
            // Un article deplace depuis reste a sa nouvelle place.
            if ($product !== null && $product->getGroup() === $into) {
                $product->setGroup($group);
            }
        }
        $this->entityManager->flush();
        foreach (['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class] as $key => $class) {
            $ids = array_values(array_map('intval', (array) ($moved[$key] ?? [])));
            if ($key === 'items') {
                $ids = $this->lines->release($user, $ids, $into, $group);
            }
            if ($ids !== []) {
                $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.group = :to WHERE e.group = :from AND e.id IN (:ids)', $class))->setParameter('to', $group)->setParameter('from', $into)->setParameter('ids', $ids)->execute();
            }
        }
        if (is_string($moved['picture'] ?? null) && $into->getPictureRef() === $moved['picture']) {
            $group->setPictureRef($moved['picture']);
            $into->setPictureRef(null);
        }
    }

    /**
     * Rend a la fiche ses valeurs precedentes, champ par champ, la ou elle vaut encore ce que Claude avait pose.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return 'undone'|'partial'|'touched'
     */
    private function unfill(CourseProduct $product, array $before, array $after): string
    {
        $now = $this->snapshot($product);
        $still = static fn (string ...$fields): bool => array_reduce($fields, static fn (bool $carry, string $field): bool => $carry && (!array_key_exists($field, $after) || self::same($now[$field], $after[$field])), true);
        [$restored, $kept] = [0, 0];
        $count = static function (bool $ok) use (&$restored, &$kept): bool {
            $ok ? ++$restored : ++$kept;

            return $ok;
        };
        if (array_key_exists('subcategory', $after) && $count($still('subcategory'))) {
            // La sous-categorie precedente ne revient que si l'article est toujours dans sa famille.
            $sub = $before['subcategory'] !== null ? $this->entityManager->find(CourseSubcategory::class, (int) $before['subcategory']) : null;
            $product->setSubcategory($sub !== null && $sub->getCategory() === $product->getCategory() ? $sub : null);
        }
        $content = false;
        // Un contenu marque « user » depuis est une saisie manuelle: il est conserve, meme s'il vaut ce que Claude
        // avait pose.
        $chosen = $now['contentSource'] === 'user';
        if ((array_key_exists('quantity', $after) || array_key_exists('contentUnit', $after)) && $count(!$chosen && $still('quantity', 'contentUnit'))) {
            if (array_key_exists('quantity', $after)) {
                $product->setPackageQuantity($before['quantity']);
            }
            if (array_key_exists('contentUnit', $after)) {
                $product->setContentUnit($before['contentUnit']);
            }
            $content = true;
        }
        if (array_key_exists('unitCount', $after) && $count($still('unitCount') && (!$chosen || !array_key_exists('contentSource', $after)))) {
            $product->setUnitCount($before['unitCount']);
            $content = true;
        }
        if ($content && array_key_exists('contentSource', $after) && $still('contentSource')) {
            $product->setContentSource($before['contentSource']);
        }
        if (array_key_exists('brand', $after) && $count($still('brand'))) {
            $product->setEncryptedBrand($before['brand'] !== null ? $this->encryption->encrypt((string) $before['brand']) : null);
        }
        if (array_key_exists('precision', $after) && $count($still('precision'))) {
            $product->setEncryptedPrecision(($before['precision'] ?? null) !== null ? $this->encryption->encrypt((string) $before['precision']) : null);
        }
        if (array_key_exists('barcode', $after) && $count($still('barcode'))) {
            $product->setBarcode($before['barcode'])->setBarcodeSource($before['barcodeSource'] ?? null);
        }
        if (array_key_exists('image', $after) && $count($still('image'))) {
            $product->setImageUrl($before['image']);
        }

        return $restored === 0 ? 'touched' : ($kept === 0 ? 'undone' : 'partial');
    }

    private function activeGroup(User $user, mixed $publicId): ?CourseProductGroup
    {
        $group = is_string($publicId) && $publicId !== '' ? $this->groups->findOneForUserByPublicId($user, $publicId) : null;

        return $group !== null && !$group->isArchived() ? $group : null;
    }

    /**
     * Le nom usuel precedent, remis en service s'il avait ete archive (vide); celui qui porte son nom depuis, s'il y en
     * a un.
     */
    private function revive(User $user, mixed $publicId): ?CourseProductGroup
    {
        $group = is_string($publicId) && $publicId !== '' ? $this->groups->findOneForUserByPublicId($user, $publicId) : null;
        if ($group === null || !$group->isArchived()) {
            return $group;
        }

        return $this->holder($user, $this->organizer->groupName($group), $group) ?? $group->restore();
    }

    /** Un autre nom usuel en service qui porte deja ce nom, ou null. */
    private function holder(User $user, string $name, CourseProductGroup $except): ?CourseProductGroup
    {
        $key = CourseProductOrganizer::key($name);
        foreach ($this->groups->findActiveForUser($user) as $group) {
            if ($group !== $except && CourseProductOrganizer::key($this->organizer->groupName($group)) === $key) {
                return $group;
            }
        }

        return null;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.000001 : $a === $b;
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): string
    {
        return $this->encryption->encrypt(json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?? '';
    }

    /** @return array<string, mixed> */
    private function read(string $payload): array
    {
        $state = $payload !== '' ? json_decode($this->encryption->decrypt($payload), true) : null;

        return is_array($state) ? $state : [];
    }
}
