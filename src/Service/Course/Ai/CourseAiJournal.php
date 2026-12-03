<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiChange;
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
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseUnits;
use App\Service\UlidGenerator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Journal de ce que Claude change dans le catalogue (rangement du catalogue et recherche des produits; pas
 * la lecture des tickets), avec l'etat d'avant. Mode mixte, decide le 03/12/2026:
 *
 *  - attendent l'accord de l'utilisateur (un par un ou par lot): renommer un nom usuel existant, reunir deux
 *    noms usuels existants, rattacher a un autre nom usuel un article qui en a deja un;
 *  - sont faits tout de suite et s'annulent apres coup: le premier nom usuel d'un article qui n'en avait pas,
 *    et les complements simples d'une fiche (sous-categorie, contenance sûre, nombre d'unites, marque,
 *    code-barres, photo) ou d'un nom usuel (unite de comparaison). Un complement ne s'annule que si la fiche
 *    n'a pas ete retouchee depuis: champ par champ, seul ce qui vaut encore ce que Claude avait pose revient
 *    a sa valeur d'avant;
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
    /** @var array<int, array<string, true>> propositions deja en attente ou deja refusees, par utilisateur */
    private array $known = [];

    public function __construct(
        private readonly CourseAiChangeRepository $changes,
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductRepository $products,
        private readonly CourseProductOrganizer $organizer,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Ouvre un lot: tout ce qui est note ensuite vient de la meme demande. */
    public function begin(string $origin): string
    {
        $this->origin = $origin;
        $this->known = [];

        return $this->batch = UlidGenerator::generate();
    }

    // ------------------------------------------------------------------ ce qui attend un accord

    /** Propose de renommer un nom usuel existant. Faux: deja en attente, ou deja refuse a l'identique. */
    public function proposeRename(User $user, CourseProductGroup $group, string $name): bool
    {
        return $this->propose($user, self::KIND_RENAME, null, 'rename|' . $group->getPublicId() . '|' . CourseProductOrganizer::key($name),
            ['group' => $group->getPublicId(), 'name' => $this->organizer->groupName($group)], ['name' => $name]);
    }

    /** Propose de reunir un nom usuel existant a un autre, sous le nom $name. */
    public function proposeJoin(User $user, CourseProductGroup $group, CourseProductGroup $into, string $name): bool
    {
        return $this->propose($user, self::KIND_JOIN, null, 'join|' . $group->getPublicId() . '|' . $into->getPublicId(),
            ['group' => $group->getPublicId(), 'name' => $this->organizer->groupName($group)], ['group' => $into->getPublicId(), 'name' => $name]);
    }

    /** Propose de rattacher a un autre nom usuel un article qui en a deja un. */
    public function proposeMove(User $user, CourseProduct $product, string $name): bool
    {
        $group = $product->getGroup();

        return $this->propose($user, self::KIND_MOVE, $product, 'move|' . $product->getPublicId() . '|' . CourseProductOrganizer::key($name),
            ['group' => $group?->getPublicId(), 'name' => $group !== null ? $this->organizer->groupName($group) : null], ['name' => $name]);
    }

    /** Vrai si l'utilisateur a deja refuse que ce nom usuel prenne ce nom (renommage ou reunion): il garde le sien. */
    public function refusedName(User $user, CourseProductGroup $group, string $name): bool
    {
        return isset($this->knownOf($user)['left|' . $group->getPublicId() . '|' . CourseProductOrganizer::key($name)]);
    }

    // ------------------------------------------------------------------ ce qui est fait tout de suite

    /** Un article sans nom usuel vient d'en recevoir un (nom cree pour lui, ou nom existant qu'il rejoint). */
    public function named(User $user, CourseProduct $product, CourseProductGroup $group, bool $created): void
    {
        $this->record($user, self::KIND_NAME, CourseAiChange::STATUS_APPLIED, $product, ['group' => null], ['group' => $group->getPublicId(), 'name' => $this->organizer->groupName($group), 'created' => $created]);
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

    // ------------------------------------------------------------------ lecture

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
        return $this->batches($this->changes->findBy(['user' => $user, 'status' => CourseAiChange::STATUS_PROPOSED], ['id' => 'DESC']));
    }

    /**
     * Ce que Claude a fait ou ce qui a ete decide, lot par lot, du plus recent au plus ancien.
     *
     * @return list<array{batch: string, origin: string, at: \DateTimeInterface, changes: list<array<string, mixed>>}>
     */
    public function history(User $user, int $limit = 300): array
    {
        return $this->batches($this->changes->createQueryBuilder('c')
            ->andWhere('c.user = :user')->andWhere('c.status <> :proposed')
            ->setParameter('user', $user)->setParameter('proposed', CourseAiChange::STATUS_PROPOSED)
            ->orderBy('c.id', 'DESC')->setMaxResults($limit)->getQuery()->getResult());
    }

    // ------------------------------------------------------------------ decisions

    /**
     * Applique une proposition. A enregistrer par l'appelant.
     *
     * @return 'applied'|'stale'|'ignored' « stale »: elle n'avait plus cours (le nom a change entre-temps), elle est retiree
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
                    $this->organizer->rename($group, $name);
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
            if ($product !== null && $name !== '' && $product->getGroup()?->getPublicId() === ($before['group'] ?? null)) {
                $this->organizer->assign($user, $product, $name);
                $after['group'] = $product->getGroup()?->getPublicId();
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
     * @return 'undone'|'partial'|'touched'|'ignored' « partial »: une partie de la fiche avait ete retouchee et n'a pas bouge;
     *                                               « touched »: tout avait ete retouche, rien n'a bouge
     */
    public function undo(User $user, CourseAiChange $change): string
    {
        if ($change->getUser() !== $user || $change->getStatus() !== CourseAiChange::STATUS_APPLIED) {
            return 'ignored';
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
                    $this->organizer->rename($group, (string) $before['name']);
                    $result = 'undone';
                }
                break;
            case self::KIND_MOVE:
            case self::KIND_NAME:
                if ($product !== null && $product->getGroup() !== null && $product->getGroup()->getPublicId() === ($after['group'] ?? null)) {
                    $left = $product->getGroup();
                    $back = $this->revive($user, $before['group'] ?? null);
                    $product->setGroup($back);
                    $this->entityManager->flush();
                    // Un nom usuel cree pour cet article et que plus rien ne porte disparait avec lui.
                    if (($after['created'] ?? false) && $this->products->count(['group' => $left]) === 0) {
                        $left->archive();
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
        }

        return $result;
    }

    public function find(User $user, string $publicId): ?CourseAiChange
    {
        return $this->changes->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    // ------------------------------------------------------------------ interne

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
     * Les propositions en attente ou refusees (par leur signature), et les noms refuses pour un nom usuel (« left|… »).
     *
     * @return array<string, true>
     */
    private function knownOf(User $user): array
    {
        $userId = (int) $user->getId();
        if (!isset($this->known[$userId])) {
            $this->known[$userId] = [];
            foreach ($this->changes->findBy(['user' => $user, 'kind' => self::PROPOSALS, 'status' => [CourseAiChange::STATUS_PROPOSED, CourseAiChange::STATUS_REFUSED]]) as $known) {
                $after = $this->read($known->getEncryptedAfter());
                $this->known[$userId][(string) ($after['signature'] ?? '')] = true;
                if ($known->getStatus() === CourseAiChange::STATUS_REFUSED && $known->getKind() !== self::KIND_MOVE) {
                    $this->known[$userId]['left|' . (string) ($this->read($known->getEncryptedBefore())['group'] ?? '') . '|' . CourseProductOrganizer::key((string) ($after['name'] ?? ''))] = true;
                }
            }
        }

        return $this->known[$userId];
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

        return $moved;
    }

    /** @param array<string, mixed> $moved ce que merge() avait rendu */
    private function unmerge(User $user, CourseProductGroup $group, CourseProductGroup $into, array $moved): void
    {
        $group->restore();
        foreach ((array) ($moved['products'] ?? []) as $publicId) {
            $product = $this->products->findOneForUserByPublicId($user, (string) $publicId);
            // Un article deplace depuis par l'utilisateur reste ou il l'a mis.
            if ($product !== null && $product->getGroup() === $into) {
                $product->setGroup($group);
            }
        }
        $this->entityManager->flush();
        foreach (['items' => CourseShoppingListItem::class, 'observations' => CoursePriceObservation::class] as $key => $class) {
            $ids = array_map('intval', (array) ($moved[$key] ?? []));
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
     * Rend a la fiche ses valeurs d'avant, champ par champ, la ou elle vaut encore ce que Claude avait pose.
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
            $product->setSubcategory($before['subcategory'] !== null ? $this->entityManager->find(CourseSubcategory::class, (int) $before['subcategory']) : null);
        }
        $content = false;
        if ((array_key_exists('quantity', $after) || array_key_exists('contentUnit', $after)) && $count($still('quantity', 'contentUnit'))) {
            if (array_key_exists('quantity', $after)) {
                $product->setPackageQuantity($before['quantity']);
            }
            if (array_key_exists('contentUnit', $after)) {
                $product->setContentUnit($before['contentUnit']);
            }
            $content = true;
        }
        if (array_key_exists('unitCount', $after) && $count($still('unitCount'))) {
            $product->setUnitCount($before['unitCount']);
            $content = true;
        }
        if ($content && array_key_exists('contentSource', $after) && $still('contentSource')) {
            $product->setContentSource($before['contentSource']);
        }
        if (array_key_exists('brand', $after) && $count($still('brand'))) {
            $product->setEncryptedBrand($before['brand'] !== null ? $this->encryption->encrypt((string) $before['brand']) : null);
        }
        if (array_key_exists('barcode', $after) && $count($still('barcode'))) {
            $product->setBarcode($before['barcode'])->setBarcodeSource($before['barcodeSource'] ?? null);
        }
        if (array_key_exists('image', $after) && $count($still('image'))) {
            $product->setImageUrl($before['image']);
        }

        return $restored === 0 ? 'touched' : ($kept === 0 ? 'undone' : 'partial');
    }

    /**
     * @param list<CourseAiChange> $changes
     *
     * @return list<array{batch: string, origin: string, at: \DateTimeInterface, changes: list<array<string, mixed>>}>
     */
    private function batches(array $changes): array
    {
        $batches = [];
        foreach ($changes as $change) {
            $view = $this->view($change);
            $batches[$change->getBatchId()] ??= ['batch' => $change->getBatchId(), 'origin' => $view['origin'], 'at' => $change->getCreatedAt(), 'changes' => []];
            $batches[$change->getBatchId()]['changes'][] = $view;
        }

        return array_values($batches);
    }

    /**
     * Un changement, dit en clair.
     *
     * @return array{id: string, kind: string, status: string, origin: string, at: \DateTimeInterface, decidedAt: ?\DateTimeInterface, text: string, details: list<string>, canUndo: bool}
     */
    private function view(CourseAiChange $change): array
    {
        [$before, $after] = [$this->read($change->getEncryptedBefore()), $this->read($change->getEncryptedAfter())];
        $product = $change->getProduct();
        $label = $product !== null ? $this->encryption->decrypt($product->getEncryptedName()) : 'fiche disparue';
        $quote = static fn (mixed $name): string => '« ' . ($name !== null && $name !== '' ? (string) $name : 'sans nom usuel') . ' »';
        $details = [];
        switch ($change->getKind()) {
            case self::KIND_RENAME:
                $text = sprintf('Renommer le nom usuel %s en %s', $quote($before['name'] ?? null), $quote($after['name'] ?? null));
                break;
            case self::KIND_JOIN:
                $into = $this->groups->findOneBy(['user' => $change->getUser(), 'publicId' => (string) ($after['group'] ?? '')]);
                $text = sprintf('Réunir le nom usuel %s avec %s', $quote($before['name'] ?? null), $quote($into !== null ? $this->organizer->groupName($into) : ($after['name'] ?? null)));
                if ($into !== null && CourseProductOrganizer::key($this->organizer->groupName($into)) !== CourseProductOrganizer::key((string) ($after['name'] ?? ''))) {
                    $details[] = sprintf('nom proposé pour l\'ensemble : %s', $quote($after['name'] ?? null));
                }
                break;
            case self::KIND_MOVE:
                $text = sprintf('Rattacher l\'article %s au nom usuel %s (aujourd\'hui : %s)', $quote($label), $quote($after['name'] ?? null), $quote($before['name'] ?? null));
                break;
            case self::KIND_NAME:
                $text = sprintf('%s a reçu le nom usuel %s', $quote($label), $quote($after['name'] ?? null));
                break;
            case self::KIND_UNIT:
                $text = sprintf('%s se compare %s', $quote($before['name'] ?? null), self::unitText($after['unit'] ?? null, $after['label'] ?? null));
                if (($before['unit'] ?? null) !== null) {
                    $details[] = 'avant : ' . self::unitText($before['unit'], $before['label'] ?? null);
                }
                break;
            default:
                $text = sprintf('Fiche %s complétée', $quote($label));
                $details = self::fillDetails($before, $after);
        }

        return [
            'id' => $change->getPublicId(),
            'kind' => $change->getKind(),
            'status' => $change->getStatus(),
            'origin' => (string) ($after['origin'] ?? self::ORIGIN_TIDY),
            'at' => $change->getCreatedAt(),
            'decidedAt' => $change->getDecidedAt(),
            'text' => $text,
            'details' => $details,
            // Un complement qui n'a touche que la famille ne s'annule pas ici.
            'canUndo' => $change->getStatus() === CourseAiChange::STATUS_APPLIED
                && ($change->getKind() !== self::KIND_FILL || array_intersect(array_keys($after), ['subcategory', 'quantity', 'contentUnit', 'unitCount', 'brand', 'barcode', 'image']) !== []),
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    private static function fillDetails(array $before, array $after): array
    {
        $none = static fn (mixed $value): string => $value !== null && $value !== '' ? (string) $value : 'rien';
        $details = [];
        if (array_key_exists('category', $after)) {
            $details[] = sprintf('famille : %s → %s (ne s\'annule pas ici : elle se change dans la fiche)', $none($before['category'] ?? null), $none($after['category']));
        }
        if (array_key_exists('subcategoryName', $after)) {
            $details[] = sprintf('sous-catégorie : %s → %s', $none($before['subcategoryName'] ?? null), $none($after['subcategoryName']));
        }
        if (array_key_exists('quantity', $after) || array_key_exists('contentUnit', $after)) {
            $details[] = sprintf('contenance : %s', $none(CourseUnits::content(isset($after['quantity']) ? (float) $after['quantity'] : null, $after['contentUnit'] ?? ($before['contentUnit'] ?? null))));
        }
        if (array_key_exists('unitCount', $after)) {
            $details[] = sprintf('nombre d\'unités : %s → %s', $none($before['unitCount'] ?? null), $none($after['unitCount']));
        }
        if (array_key_exists('brand', $after)) {
            $details[] = sprintf('marque : %s → %s', $none($before['brand'] ?? null), $none($after['brand']));
        }
        if (array_key_exists('barcode', $after)) {
            $details[] = sprintf('code-barres : %s → %s', $none($before['barcode'] ?? null), $none($after['barcode']));
        }
        if (array_key_exists('image', $after)) {
            $details[] = ($before['image'] ?? null) === null ? 'photo ajoutée' : 'photo remplacée';
        }

        return $details;
    }

    private static function unitText(?string $unit, ?string $label): string
    {
        return match ($unit) {
            CourseProductGroup::COMPARE_KG => 'au kilo',
            CourseProductGroup::COMPARE_L => 'au litre',
            CourseProductGroup::COMPARE_UNIT => 'à l\'unité' . ($label !== null && $label !== '' ? ' (' . $label . ')' : ''),
            null => 'sans unité de comparaison',
            default => 'à la pièce',
        };
    }

    private function activeGroup(User $user, mixed $publicId): ?CourseProductGroup
    {
        $group = is_string($publicId) && $publicId !== '' ? $this->groups->findOneForUserByPublicId($user, $publicId) : null;

        return $group !== null && !$group->isArchived() ? $group : null;
    }

    /** Le nom usuel d'avant, remis en service s'il avait ete archive (vide); celui qui porte son nom depuis, s'il y en a un. */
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
