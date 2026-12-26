<?php

namespace App\Service\Course\Offline;

use App\Doctrine\WriteTransaction;
use App\Entity\CourseOfflineAction;
use App\Entity\CourseOfflineConflict;
use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Form\CourseShoppingListType;
use App\Repository\CourseOfflineActionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseShopGestureRepository;
use App\Repository\CourseShoppingListRepository;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseListAsShown;
use App\Service\Course\CourseDeviceClock;
use App\Service\Course\CourseMergedArticle;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseShopListEditor;
use App\Service\Course\CourseShopSync;
use App\Service\Course\CourseUnits;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Rejeu des actions faites sans reseau dans Courses, recues en un lot dans l'ordre ou elles ont ete faites.
 *
 * Chaque action porte: id (fabrique par l'appareil: une action recue deux fois n'est faite qu'une fois, meme si la
 * premiere fois etait en ligne: CourseReceivedActions), at (heure ou elle a ete faite), op, et selon l'op:
 *  - gestes d'une liste (add, check, uncheck, qty, unit, article, type, remove): « list » + les champs du geste. Ils
 *    passent tels quels par CourseShopSync, qui garde ses regles (le plus recent l'emporte);
 *  - list.create { tempId, name, first } (« first »: identifiant de l'ajout fait en ligne dont la reponse s'est perdue;
 *    la liste que le serveur avait alors creee est reprise) · list.rename { list, name, base: { name } } · list.archive
 *    { list, base: { version, name, lines } };
 *  - product.create { tempId, fields } · product.edit { target, fields, base } · product.delete { target, base };
 *  - type.edit { target: cle de fiche, fields, base };
 *  - shelf.price { product, store, price, unit, promo, until }: date du jour ou il a ete note.
 * « fields »: seulement les champs modifies; « base »: leur valeur affichee avant la modification.
 *
 * Regle de fusion, reglage par reglage: la valeur du serveur egale encore la valeur de base (ou deja la
 * nouvelle) => le changement est applique; sinon rien n'est ecrase et un conflit est note
 * (CourseOfflineConflict). Supprimer ce qui a ete modifie entre-temps, ou modifier ce qui a ete supprime,
 * est un conflit aussi. Une saisie refusee par les regles du formulaire est notee avec sa raison.
 *
 * Une action que le serveur ne peut pas traiter (erreur pendant son enregistrement) est annulee, refusee avec sa raison
 * sur l'ecran « Conflits », et la suite du lot continue. Une base injoignable ou verrouillee n'est pas un refus:
 * l'envoi echoue et l'appareil garde ce qui n'a pas ete fait.
 *
 * Ce qui a ete cree sans reseau porte un identifiant provisoire (tempId): le vrai est rendu dans « idMap », et
 * les actions suivantes du lot qui le visent suivent.
 */
final class CourseOfflineReplay
{
    public const MAX_ACTIONS = 500;
    /** Un envoi abandonne au bout de 30 secondes (assets/lib/courses_sync.js), avec un peu de marge. */
    private const LONGEST_SEND_MS = 40000;
    private const ULID = '/^[0-9A-HJKMNP-TV-Z]{26}$/';
    private const FAILED = 'Le serveur n\'a pas pu traiter cette action : elle n\'a pas été enregistrée. Refaites-la si elle est toujours utile.';
    private const FAILED_LINE = 'Le serveur n\'a pas pu traiter votre modification sur « %s » : elle n\'a pas été enregistrée. Refaites-la si elle est toujours utile.';

    /** @var array<string, string> identifiant provisoire (ou ancienne cle de fiche) => identifiant reel */
    private array $idMap = [];
    /** @var list<string> */
    private array $applied = [];
    /** @var list<array{id: string, reason: string, message: string, list?: string}> */
    private array $rejected = [];
    /** @var list<array{id: string, count: int}> */
    private array $conflicted = [];
    /** @var array<string, CourseShoppingList> listes touchees, par identifiant public */
    private array $lists = [];
    /** @var array<string, string>|null identifiants provisoires des envois precedents (lu au besoin) */
    private ?array $stored = null;
    /** @var array<string, int> compteur de chaque liste quand ce lot l'a vue pour la premiere fois */
    private array $versions = [];
    /** @var array<string, list<array{item: string, store: string}>> coches faites en magasin, par liste */
    private array $checks = [];
    /** @var list<array{id: string, reason: string, message: string, list: string}> gestes appliques, mais pas exactement comme demande */
    private array $notes = [];

    public function __construct(
        private readonly CourseOfflineActionRepository $actions,
        private readonly CourseOfflineConflicts $conflicts,
        private readonly CourseOfflineFields $fields,
        private readonly CourseShopSync $sync,
        private readonly CourseShopListEditor $shopEditor,
        private readonly CourseShopGestureRepository $gestures,
        private readonly CourseShoppingListRepository $listRepository,
        private readonly CourseProductRepository $products,
        private readonly CourseProductManager $productManager,
        private readonly CourseShelfPrices $shelf,
        private readonly CourseMergedArticle $merged,
        private readonly CourseCatalog $catalog,
        private readonly FormFactoryInterface $forms,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $registry,
        private readonly TokenStorageInterface $tokens,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<int, mixed> $actions
     * @return array{applied: list<string>, rejected: list<array{id: string, reason: string, message: string, list?: string}>, notes: list<array{id: string, reason: string, message: string, list: string}>, conflicted: list<array{id: string, count: int}>, idMap: array<string, string>, lists: array<string, CourseShoppingList>, checks: array<string, list<array{item: string, store: string}>>}
     */
    public function replay(User $user, array $actions): array
    {
        [$this->idMap, $this->applied, $this->rejected, $this->conflicted, $this->lists, $this->versions, $this->checks, $this->notes, $this->stored] = [[], [], [], [], [], [], [], [], null];
        $rows = [];
        foreach (array_slice(array_values($actions), 0, self::MAX_ACTIONS) as $action) {
            if (is_array($action)) {
                $rows[] = $action + ['id' => '', 'op' => ''];
            }
        }
        $rows = CourseDeviceClock::inOrder($rows);
        $known = $this->actions->knownAmong($user, array_map(static fn (array $row): string => is_string($row['id']) ? trim($row['id']) : '', $rows));

        // Les gestes d'une meme liste qui se suivent partent ensemble vers CourseShopSync.
        $run = [];
        $runList = null;
        foreach ($rows as $row) {
            $past = is_string($row['id']) ? ($known[trim($row['id'])] ?? null) : null;
            // Un geste deja refuse garde sa raison (action()); celui d'une liste disparue repasse par lost(), et un geste
            // applique par CourseShopSync, qui redit son message.
            if (self::isGesture($row) && ($past === null || $past->getOutcome() === CourseOfflineAction::APPLIED || ($past->getResult()['reason'] ?? '') === 'gone')) {
                $list = is_string($row['list'] ?? null) ? $row['list'] : '';
                if ($runList !== null && $list !== $runList) {
                    $user = $this->gestures($user, $runList, $run);
                    $run = [];
                }
                $runList = $list;
                $run[] = $row;
                continue;
            }
            if ($run !== [] && $runList !== null) {
                $user = $this->gestures($user, $runList, $run);
                [$run, $runList] = [[], null];
            }
            $user = $this->action($user, $row, $known);
        }
        if ($run !== [] && $runList !== null) {
            $user = $this->gestures($user, $runList, $run);
        }
        $this->purge($user);

        return ['applied' => $this->applied, 'rejected' => $this->rejected, 'notes' => $this->notes, 'conflicted' => $this->conflicted, 'idMap' => $this->idMap, 'lists' => $this->lists, 'checks' => $this->checks];
    }

    /**
     * Vrai quand ces actions sont celles du compte connecte.
     *
     * Chacune porte le compte qui l'a gardee sur l'appareil (« account »): une seule d'un autre compte (session
     * expiree, puis autre connexion sur le meme telephone) et rien du lot ne doit etre applique.
     *
     * Une action sans marque passe.
     *
     * @param array<int, mixed> $actions
     */
    public static function ownedBy(User $user, array $actions): bool
    {
        foreach ($actions as $action) {
            $account = is_array($action) ? ($action['account'] ?? null) : null;
            if (is_scalar($account) && (string) $account !== '' && (string) $account !== (string) $user->getId()) {
                return false;
            }
        }

        return true;
    }

    /** Oublie les actions de plus de 30 jours, comme les gestes de la liste. */
    public function purge(User $user): void
    {
        $this->entityManager->createQuery('DELETE FROM App\\Entity\\CourseOfflineAction a WHERE a.user = :user AND a.receivedAt < :limit')
            ->setParameter('user', $user)
            ->setParameter('limit', new \DateTime('-' . CourseShopSync::KEEP_DAYS . ' days'))
            ->execute();
    }

    /**
     * Les heures d'un envoi, ramenees a l'horloge du serveur: l'appareil joint l'heure qu'il est chez lui (« now »), et
     * l'ecart avec celle du serveur est ajoute a chaque « at ».
     *
     * « Le plus recent l'emporte » compare ainsi des heures d'une meme horloge, meme quand un telephone retarde ou
     * avance. Sans « now »: inchangees.
     *
     * @param array<int, mixed> $actions
     * @param int|null          $shift l'ecart a ajouter (shift())
     * @return array<int, mixed>
     */
    public static function onServerClock(array $actions, mixed $now, ?int $shift = null): array
    {
        $shift ??= self::shift($now);
        if ($shift === null) {
            return $actions;
        }

        return array_map(static function (mixed $action) use ($shift): mixed {
            $at = is_array($action) ? self::parse($action['at'] ?? null) : null;

            return $at !== null ? ['at' => CourseDeviceClock::iso($at + $shift)] + $action : $action;
        }, $actions);
    }

    /**
     * L'ecart a ajouter aux heures de l'appareil, en millisecondes.
     *
     * Il compte aussi le temps du trajet: quand une longue file part en plusieurs lots, un second lot plus rapide que
     * le premier ferait paraitre ses gestes plus anciens. L'appareil rend donc l'ecart du lot precedent ($before), et
     * le plus grand des deux sert. Un ecart qui depasse la duree d'un envoi est ignore (horloge remise a l'heure entre
     * les deux).
     */
    public static function shift(mixed $now, mixed $before = null): ?int
    {
        $device = self::parse($now);
        if ($device === null) {
            return null;
        }
        $shift = CourseShopListEditor::nowMs() - $device;

        return is_int($before) && $before > $shift && $before - $shift <= self::LONGEST_SEND_MS ? $before : $shift;
    }

    /** Millisecondes d'une heure ISO 8601, ou null si elle est illisible. */
    private static function parse(mixed $at): ?int
    {
        if (!is_string($at) || $at === '') {
            return null;
        }
        try {
            $ms = (int) (new \DateTimeImmutable($at))->format('Uv');
        } catch (\Throwable) {
            return null;
        }

        return $ms > 0 ? $ms : null;
    }

    /** CourseDeviceClock::ms(). */
    public static function ms(mixed $at): int
    {
        return CourseDeviceClock::ms($at);
    }

    /** L'heure d'une action, a l'heure du serveur (fuseau de l'application). */
    public static function moment(int $ms): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /** @param array<string, mixed> $row */
    private static function isGesture(array $row): bool
    {
        return in_array($row['op'], CourseShopListEditor::OPS, true);
    }

    /**
     * Les gestes sont enregistres ensemble ou pas du tout.
     *
     * Si l'un d'eux ne peut pas etre traite, le groupe est repris en deux moities, jusqu'a isoler celui-la: lui seul
     * est refuse.
     *
     * @param list<array<string, mixed>> $rows gestes d'une meme liste, dans l'ordre
     * @return User le compte, relu si la base a du etre rouverte
     */
    private function gestures(User $user, string $listRef, array $rows): User
    {
        $connection = $this->entityManager->getConnection();
        $this->begin();
        $list = $this->listOf($user, $listRef);
        if ($list === null) {
            $this->lost($user, $listRef, $rows);
            $connection->commit();

            return $user;
        }
        $gestures = [];
        foreach ($rows as $row) {
            unset($row['list']);
            foreach (['item', 'article', 'with'] as $name) {
                if (is_string($row[$name] ?? null) && isset($this->idMap[$row[$name]])) {
                    $row[$name] = $this->idMap[$row[$name]];
                }
            }
            // Un article cree sans reseau puis mis dans la liste: sa cle provisoire mene a sa fiche.
            if (is_string($row['key'] ?? null) && str_starts_with($row['key'], 'p')) {
                $product = $this->productOf($user, substr($row['key'], 1));
                if ($product !== null && $product->getGroup() !== null && !$product->getGroup()->isArchived()) {
                    $row['key'] = 'g' . $product->getGroup()->getPublicId();
                    $row['article'] = $product->getPublicId();
                } elseif ($product !== null) {
                    $row['key'] = 'p' . $product->getPublicId();
                }
            } elseif (is_string($row['key'] ?? null) && isset($this->idMap[$row['key']])) {
                $row['key'] = $this->idMap[$row['key']];
            }
            $gestures[] = $row;
        }
        $listId = $list->getPublicId();
        try {
            $result = $this->sync->sync($user, $list, $gestures);
            $this->refusedGestures($user, $list, $result['refusals']);
            $connection->commit();
        } catch (\Throwable $error) {
            $user = $this->recover($user, $error);
            if (count($rows) > 1) {
                $half = intdiv(count($rows), 2);
                $user = $this->gestures($user, $listRef, array_slice($rows, 0, $half));

                return $this->gestures($user, $listRef, array_slice($rows, $half));
            }
            $name = $this->shopEditor->gestureName($user, $rows[0], is_string($rows[0]['item'] ?? null) && ($list = $this->listOf($user, $listRef)) !== null ? $this->shopEditor->find($list, $this->idMap[$rows[0]['item']] ?? $rows[0]['item']) : null);
            $this->failed($user, $rows[0], CourseOfflineConflict::TARGET_LIST, $name !== '' ? $name : 'Liste de courses', ['list' => $listId], $name !== '' ? sprintf(self::FAILED_LINE, $name) : self::FAILED);

            return $user;
        }
        array_push($this->applied, ...$result['applied']);
        foreach ($result['rejected'] as $refusal) {
            $this->rejected[] = $refusal + ['list' => $listId];
        }
        foreach ($result['notes'] as $note) {
            $this->notes[] = $note + ['list' => $listId];
        }
        $this->idMap = $result['idMap'] + $this->idMap;
        if ($result['checks'] !== []) {
            $this->checks[$listId] = [...($this->checks[$listId] ?? []), ...$result['checks']];
        }

        return $user;
    }

    /**
     * Des gestes refuses: gardes pour l'ecran « Conflits » (un seul conflit par message), chacun avec son accuse de
     * reception: le meme lot renvoye rend les memes refus sans en noter de nouveaux.
     *
     * @param list<array{gesture: array<string, mixed>, reason: string, message: string, label: string}> $refusals
     */
    private function refusedGestures(User $user, CourseShoppingList $list, array $refusals): void
    {
        $ids = array_map(static fn (array $refusal): string => is_string($refusal['gesture']['id'] ?? null) ? trim($refusal['gesture']['id']) : '', $refusals);
        $known = $this->actions->knownAmong($user, array_values(array_filter($ids, static fn (string $id): bool => $id !== '')));
        $told = [];
        foreach ($refusals as $index => $refusal) {
            $id = $ids[$index];
            if ($id === '' || strlen($id) > 40 || isset($known[$id])) {
                continue;
            }
            $known[$id] = true;
            $gesture = $refusal['gesture'];
            $told[$refusal['message']][] = $refusal;
            $this->entityManager->persist((new CourseOfflineAction())
                ->setUser($user)
                ->setActionId($id)
                ->setOp(is_string($gesture['op'] ?? null) ? $gesture['op'] : '')
                ->setMadeAtMs(self::ms($gesture['at'] ?? null))
                ->setOutcome(CourseOfflineAction::REJECTED)
                ->setResult(['reason' => $refusal['reason'], 'message' => $refusal['message'], 'list' => $list->getPublicId()]));
        }
        foreach ($told as $message => $same) {
            $first = $same[0];
            $mine = $first['reason'] === 'archived' ? self::countText(count($same)) : implode(' · ', array_unique(array_map(static fn (array $one): string => self::gestureText($one['gesture']), $same)));
            $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $first['gesture'], self::ms($first['gesture']['at'] ?? null), CourseOfflineConflict::TARGET_LIST, $list->getPublicId(), $first['label'] !== '' ? $first['label'] : $list->getName(), null, $mine, null, (string) $message, []);
        }
        if ($told !== []) {
            $this->entityManager->flush();
        }
    }

    private static function countText(int $count): string
    {
        return $count > 1 ? $count . ' gestes faits sans réseau sur cette liste (ajouts, coches, quantités)' : '1 geste fait sans réseau sur cette liste (ajout, coche ou quantité)';
    }

    /**
     * Un geste en quelques mots, pour l'ecran « Conflits ».
     *
     * @param array<string, mixed> $gesture
     */
    private static function gestureText(array $gesture): string
    {
        $unit = in_array($gesture['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $gesture['unit'] : CourseProduct::UNIT_PIECE;

        return match ($gesture['op'] ?? null) {
            CourseShopListEditor::OP_ADD => 'Ajouter à la liste, quantité : ' . CourseUnits::quantity(CourseShopListEditor::quantity($gesture['quantity'] ?? 1), $unit),
            CourseShopListEditor::OP_CHECK => 'Cocher',
            CourseShopListEditor::OP_UNCHECK => 'Décocher',
            CourseShopListEditor::OP_QUANTITY => 'Changer la quantité : ' . CourseUnits::quantity(CourseShopListEditor::quantity($gesture['quantity'] ?? 1), CourseProduct::UNIT_PIECE),
            CourseShopListEditor::OP_STEP => 'Changer la quantité de ' . (is_numeric($gesture['delta'] ?? null) ? ((float) $gesture['delta'] > 0 ? '+' : '−') . CourseUnits::quantity(abs((float) $gesture['delta']), $unit) : 'plus ou de moins'),
            CourseShopListEditor::OP_UNIT => 'Changer l\'unité' . (($gesture['unit'] ?? null) !== $unit ? '' : ' : ' . ($unit === CourseProduct::UNIT_PIECE ? 'pièce' : $unit)),
            CourseShopListEditor::OP_ARTICLE => 'Changer d\'article',
            CourseShopListEditor::OP_TYPE => 'Changer de type de produit',
            CourseShopListEditor::OP_REMOVE => 'Retirer de la liste',
            default => 'Geste non reconnu',
        };
    }

    /**
     * Apres une erreur: annule ce qui etait en cours et rouvre le gestionnaire d'entites (Doctrine ferme le sien), puis
     * relit le compte et les listes touchees.
     *
     * Une erreur de la base elle-meme (verrou, disque, connexion) est relancee.
     */
    private function recover(User $user, \Throwable $error): User
    {
        $connection = $this->entityManager->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        if ($error instanceof DriverException && !$error instanceof ConstraintViolationException) {
            throw $error;
        }
        $this->logger->error('Action faite sans reseau non traitee: ' . $error->getMessage(), ['exception' => $error]);
        $this->registry->resetManager();
        $this->catalog->reset();
        $fresh = $this->entityManager->find(User::class, $user->getId()) ?? throw $error;
        $token = $this->tokens->getToken();
        if ($token?->getUser() instanceof User && $token->getUser()->getId() === $fresh->getId()) {
            $token->setUser($fresh);
        }
        foreach (array_keys($this->lists) as $id) {
            $list = $this->listRepository->findOneForUserByPublicId($fresh, $id);
            if ($list !== null) {
                $this->lists[$id] = $list;
            } else {
                unset($this->lists[$id]);
            }
        }

        return $fresh;
    }

    /**
     * Refuse une action que le serveur n'a pas pu traiter: signalee une fois sur l'ecran « Conflits », avec son accuse
     * de reception (renvoyee, elle n'est ni refaite, ni signalee de nouveau).
     *
     * @param array<string, mixed>  $row
     * @param array{list?: string} $extra
     */
    private function failed(User $user, array $row, string $targetKind, string $label, array $extra = [], string $message = self::FAILED): void
    {
        $id = is_string($row['id']) ? trim($row['id']) : '';
        $this->rejected[] = ['id' => $id, 'reason' => 'error', 'message' => $message] + $extra;
        if ($id === '' || strlen($id) > 40 || $this->actions->knownAmong($user, [$id]) !== []) {
            return;
        }
        $at = self::ms($row['at'] ?? null);
        $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $row, $at, $targetKind, null, $label, null, null, null, $message, []);
        $this->entityManager->persist((new CourseOfflineAction())
            ->setUser($user)
            ->setActionId($id)
            ->setOp(is_string($row['op']) ? $row['op'] : '')
            ->setMadeAtMs($at)
            ->setOutcome(CourseOfflineAction::REJECTED)
            ->setResult(['reason' => 'error', 'message' => $message] + $extra));
        $this->entityManager->flush();
    }

    /**
     * Des gestes sur une liste qui n'existe plus (supprimee ailleurs): refuses, et signales une fois sur l'ecran
     * « Conflits », meme quand l'ecran de la liste n'est plus ouvert.
     *
     * Leur accuse de reception est garde: le meme lot renvoye ne les signale pas de nouveau.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function lost(User $user, string $listRef, array $rows): void
    {
        $message = 'Cette liste n\'existe plus : ce qui y a été fait sans réseau n\'a pas été appliqué' . $this->sync->named($user, $rows) . '.';
        $ids = array_map(static fn (array $row): string => is_string($row['id']) ? trim($row['id']) : '', $rows);
        $known = $this->actions->knownAmong($user, array_values(array_filter($ids, static fn (string $id): bool => $id !== '')));
        $new = [];
        foreach ($rows as $index => $row) {
            $id = $ids[$index];
            $this->rejected[] = ['id' => $id, 'reason' => 'gone', 'message' => $message, 'list' => $listRef];
            if ($id === '' || strlen($id) > 40 || isset($known[$id]) || isset($new[$id])) {
                continue;
            }
            $new[$id] = $row;
            $this->entityManager->persist((new CourseOfflineAction())
                ->setUser($user)
                ->setActionId($id)
                ->setOp(is_string($row['op']) ? $row['op'] : '')
                ->setMadeAtMs(self::ms($row['at'] ?? null))
                ->setOutcome(CourseOfflineAction::REJECTED)
                ->setResult(['reason' => 'gone', 'message' => $message]));
        }
        if ($new !== []) {
            $first = reset($new);
            $count = count($new);
            $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $first, self::ms($first['at'] ?? null), CourseOfflineConflict::TARGET_LIST, null, 'Liste de courses', null, self::countText($count), null, $message, []);
            $this->entityManager->flush();
        }
    }

    /**
     * @param array<string, mixed>               $row
     * @param array<string, CourseOfflineAction> $known
     * @return User le compte, relu si la base a du etre rouverte
     */
    private function action(User $user, array $row, array &$known): User
    {
        $id = is_string($row['id']) ? trim($row['id']) : '';
        $op = is_string($row['op']) ? $row['op'] : '';
        if ($id === '' || strlen($id) > 40) {
            $this->rejected[] = ['id' => $id, 'reason' => 'invalid', 'message' => 'Cette action n\'a pas été comprise.'];

            return $user;
        }
        if (isset($known[$id])) {
            // Deja recue: rien n'est refait, l'appareil recoit ce qu'elle avait donne.
            $past = $known[$id];
            $result = $past->getResult();
            foreach (is_array($result['map'] ?? null) ? $result['map'] : [] as $from => $to) {
                $this->idMap[(string) $from] = (string) $to;
            }
            if ($past->getOutcome() === CourseOfflineAction::REJECTED) {
                $this->rejected[] = ['id' => $id, 'reason' => (string) ($result['reason'] ?? 'invalid'), 'message' => (string) ($result['message'] ?? '')] + (is_string($result['list'] ?? null) ? ['list' => $result['list']] : []);
            } elseif ($past->getOutcome() === CourseOfflineAction::CONFLICT) {
                $this->conflicted[] = ['id' => $id, 'count' => (int) ($result['conflicts'] ?? 1)];
            } else {
                $this->applied[] = $id;
            }

            return $user;
        }
        $at = self::ms($row['at'] ?? null);
        $this->catalog->reset();
        // L'action et son accuse de reception sont ecrits ensemble ou pas du tout: si PHP s'arrete entre les deux
        // (delai depasse), l'appareil la renvoie et elle n'est faite qu'une fois (jamais deux listes, deux produits).
        $connection = $this->entityManager->getConnection();
        $this->begin();
        $late = $this->actions->knownAmong($user, [$id]);
        if ($late !== []) {
            // Le meme envoi, traite en meme temps par une autre requete.
            $connection->commit();
            $known += $late;

            return $this->action($user, $row, $known);
        }
        try {
            [$outcome, $state, $known[$id]] = $this->perform($user, $row, $id, $op, $at);
            $connection->commit();
        } catch (\Throwable $error) {
            unset($known[$id]);
            $user = $this->recover($user, $error);
            [$kind, $label] = match (strstr($op, '.', true)) {
                'list' => [CourseOfflineConflict::TARGET_LIST, 'Liste de courses'],
                'type' => [CourseOfflineConflict::TARGET_TYPE, 'Fiche du catalogue'],
                'shelf' => [CourseOfflineConflict::TARGET_SHELF, 'Prix vu en rayon'],
                default => [CourseOfflineConflict::TARGET_PRODUCT, 'Article'],
            };
            $this->failed($user, $row, $kind, mb_substr(self::text($row['label'] ?? '') ?: (self::text($row['name'] ?? '') ?: $label), 0, 200));

            return $user;
        }
        $map = $outcome['map'] ?? [];
        foreach ($map as $from => $to) {
            $this->idMap[$from] = $to;
        }
        $conflicts = $outcome['conflicts'] ?? 0;
        $refused = $outcome['refused'] ?? null;
        if ($refused !== null) {
            $this->rejected[] = ['id' => $id] + $refused;
        } elseif ($state === CourseOfflineAction::CONFLICT) {
            $this->conflicted[] = ['id' => $id, 'count' => $conflicts];
        } else {
            $this->applied[] = $id;
        }

        return $user;
    }

    /**
     * Fait une action et note son accuse de reception (dans la transaction ouverte par action()).
     *
     * @param array<string, mixed> $row
     * @return array{0: array<string, mixed>, 1: string, 2: CourseOfflineAction} ce que l'action a donne, son issue et son accuse
     */
    private function perform(User $user, array $row, string $id, string $op, int $at): array
    {
        $outcome = match ($op) {
            'list.create' => $this->listCreate($user, $row, $at),
            'list.rename' => $this->listRename($user, $row, $at),
            'list.archive' => $this->listArchive($user, $row, $at),
            'product.create' => $this->productCreate($user, $row, $at),
            'product.edit' => $this->productEdit($user, $row, $at),
            'product.delete' => $this->productDelete($user, $row, $at),
            'type.edit' => $this->typeEdit($user, $row, $at),
            'shelf.price' => $this->shelfPrice($user, $row, $at),
            default => $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, null, 'Action inconnue', 'invalid', 'Cette action n\'a pas été comprise par le serveur.'),
        };
        $map = $outcome['map'] ?? [];
        $conflicts = $outcome['conflicts'] ?? 0;
        $refused = $outcome['refused'] ?? null;
        $state = $refused !== null ? CourseOfflineAction::REJECTED : ($conflicts > 0 ? CourseOfflineAction::CONFLICT : CourseOfflineAction::APPLIED);
        $receipt = (new CourseOfflineAction())
            ->setUser($user)
            ->setActionId($id)
            ->setOp($op)
            ->setMadeAtMs($at)
            ->setOutcome($state)
            ->setResult(array_filter(['map' => $map, 'conflicts' => $conflicts, 'reason' => $refused['reason'] ?? null, 'message' => $refused['message'] ?? null]));
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();

        return [$outcome, $state, $receipt];
    }

    // Actions sur les listes.

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function listCreate(User $user, array $row, int $at): array
    {
        $tempId = is_string($row['tempId'] ?? null) ? $row['tempId'] : '';
        $first = is_string($row['first'] ?? null) && $row['first'] !== '' ? $this->gestures->findOneBy(['user' => $user, 'gestureId' => $row['first'], 'op' => CourseShopListEditor::OP_ADD])?->getShoppingList() : null;
        if ($first !== null) {
            $this->seen($first);

            return ['map' => $tempId !== '' ? [$tempId => $first->getPublicId()] : []];
        }
        $name = self::text($row['name'] ?? '');
        // Sans nom: celui que l'ecran en ligne donne a une liste creee par son premier article.
        $name = $name !== '' ? $name : 'Courses du ' . self::moment($at)->format('d/m/Y');
        $list = new CourseShoppingList();
        $form = $this->forms->create(CourseShoppingListType::class, $list, ['csrf_protection' => false]);
        $form->submit(['name' => mb_substr($name, 0, 120)]);
        if (!$form->isValid()) {
            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_LIST, null, $name, 'invalid', 'Le nom de la liste est obligatoire.');
        }
        $list->setUser($user);
        $this->entityManager->persist($list);
        $this->entityManager->flush();
        $this->seen($list);

        return ['map' => $tempId !== '' ? [$tempId => $list->getPublicId()] : []];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function listRename(User $user, array $row, int $at): array
    {
        $name = mb_substr(self::text($row['name'] ?? ''), 0, 120);
        $list = $this->listOf($user, is_string($row['list'] ?? null) ? $row['list'] : '');
        if ($list === null) {
            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_LIST, null, $name, 'gone', 'Cette liste n\'existe plus : elle n\'a pas pu être renommée.');
        }
        if ($name === '') {
            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_LIST, $list->getPublicId(), $list->getName(), 'invalid', 'Le nom de la liste est obligatoire.');
        }
        if ($list->isArchived()) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_DELETED, $row, $at, CourseOfflineConflict::TARGET_LIST, $list->getPublicId(), $list->getName(), 'name', 'Renommer en « ' . $name . ' »', 'Liste archivée', null, []);

            return ['conflicts' => 1];
        }
        $base = is_array($row['base'] ?? null) ? self::text($row['base']['name'] ?? '') : null;
        if ($list->getName() !== $name && ($base === null || $base !== $list->getName())) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_FIELD, $row, $at, CourseOfflineConflict::TARGET_LIST, $list->getPublicId(), $list->getName(), 'name', $name, $list->getName(), null, ['name' => $name]);

            return ['conflicts' => 1];
        }
        if ($list->getName() !== $name) {
            $list->setName($name)->touch();
            $this->entityManager->flush();
        }

        return [];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function listArchive(User $user, array $row, int $at): array
    {
        $ref = is_string($row['list'] ?? null) ? $row['list'] : '';
        $list = $this->listOf($user, $ref);
        if ($list === null || $list->isArchived()) {
            // Liste deja supprimee ou archivee: aucune action necessaire.
            return [];
        }
        $base = is_array($row['base'] ?? null) && is_numeric($row['base']['version'] ?? null) ? (int) $row['base']['version'] : null;
        $first = $this->versions[$list->getPublicId()] ?? $list->getVersion();
        // Creee dans ce lot, elle n'a pu changer nulle part ailleurs. Son compteur peut aussi avoir avance par les
        // gestes de cet appareil (deja recus, mais dont la reponse s'est perdue): si elle est exactement celle que
        // l'appareil affichait au moment de l'archivage, aucun autre changement n'a eu lieu.
        if (!isset($this->idMap[$ref]) && $base !== null && $base !== $first && !CourseListAsShown::same($list, $row['base'], $this->idMap)) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_EDITED, $row, $at, CourseOfflineConflict::TARGET_LIST, $list->getPublicId(), $list->getName(), null, 'Archiver cette liste', FrenchCount::format('Liste modifiée entre-temps depuis un autre appareil (%d ligne(s) aujourd\'hui)', $list->getItems()->count()), null, []);

            return ['conflicts' => 1];
        }
        $list->archive();
        $this->entityManager->flush();

        return [];
    }

    // Actions sur le catalogue.

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function productCreate(User $user, array $row, int $at): array
    {
        $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
        $tempId = is_string($row['tempId'] ?? null) ? $row['tempId'] : '';
        $product = $this->fields->createProduct($user, $fields);
        if (is_string($product)) {
            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, null, self::text($fields['name'] ?? '') ?: 'Nouvel article', 'invalid', $product, $this->summary($user, CourseOfflineFields::PRODUCT, $fields));
        }

        return ['map' => $tempId !== '' ? [$tempId => $product->getPublicId()] : []];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function productEdit(User $user, array $row, int $at): array
    {
        $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
        $base = is_array($row['base'] ?? null) ? $row['base'] : [];
        $product = $this->productOf($user, $row['target'] ?? null);
        $mine = $this->summary($user, CourseOfflineFields::PRODUCT, $fields);
        if ($product === null) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_DELETED, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, null, self::text($base['name'] ?? '') ?: 'Article', null, $mine, 'Article supprimé définitivement', null, []);

            return ['conflicts' => 1];
        }
        $label = $this->fields->productLabel($product);
        $id = $product->getPublicId();
        if ($product->isArchived()) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_DELETED, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, $id, $label, null, $mine, $this->merged->article($user, $product)['moved'] ?? 'Article archivé', null, $fields);

            return ['conflicts' => 1];
        }
        $current = $this->fields->productValues($product);
        $accepted = [];
        $conflicts = 0;
        foreach (CourseOfflineFields::touched(CourseOfflineFields::PRODUCT, $fields) as $setting) {
            $names = CourseOfflineFields::PRODUCT[$setting];
            $wanted = CourseOfflineFields::pick($names, $fields, $base + $current);
            if (CourseOfflineFields::same($names, $wanted, $current)) {
                continue;
            }
            if ($setting === 'family' && $product->getGroup() !== null && !$product->getGroup()->isArchived()) {
                // La famille d'un article qui a un type est celle du type: elle ne se regle pas sur l'article.
                $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, $id, $label, $setting, $this->fields->text($user, $setting, $wanted), $this->fields->text($user, $setting, $current), 'Cet article a maintenant un type de produit : sa famille est celle du type, elle se règle sur la fiche du type.', []);
                ++$conflicts;
                continue;
            }
            if (array_intersect($names, array_keys($base)) === [] || !CourseOfflineFields::same($names, $base, $current)) {
                $this->conflicts->record($user, CourseOfflineConflict::KIND_FIELD, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, $id, $label, $setting, $this->fields->text($user, $setting, $wanted), $this->fields->text($user, $setting, $current), null, $wanted);
                ++$conflicts;
                continue;
            }
            $accepted += $wanted;
        }
        if ($accepted !== []) {
            $notices = [];
            $error = $this->fields->applyProduct($user, $product, $accepted, $notices);
            $this->conflicts->notice($user, $row, $at, $id, $label, $this->summary($user, CourseOfflineFields::PRODUCT, $accepted), $error === null ? $notices : []);
            if ($error !== null) {
                return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, $id, $label, 'invalid', $error, $this->summary($user, CourseOfflineFields::PRODUCT, $accepted)) + ['conflicts' => $conflicts];
            }
        }

        return ['conflicts' => $conflicts];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function productDelete(User $user, array $row, int $at): array
    {
        $base = is_array($row['base'] ?? null) ? $row['base'] : [];
        $product = $this->productOf($user, $row['target'] ?? null);
        if ($product === null || $product->isArchived()) {
            // Deja supprime ou archive: aucune action necessaire.
            return [];
        }
        $current = $this->fields->productValues($product);
        $changed = [];
        foreach (CourseOfflineFields::touched(CourseOfflineFields::PRODUCT, $base) as $setting) {
            $names = CourseOfflineFields::PRODUCT[$setting];
            if (!CourseOfflineFields::same($names, CourseOfflineFields::pick($names, $base, $current), $current)) {
                $changed[] = CourseOfflineFields::LABELS[$setting] . ' : ' . $this->fields->text($user, $setting, $current);
            }
        }
        if ($changed !== []) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_EDITED, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, $product->getPublicId(), $this->fields->productLabel($product), null, 'Supprimer cet article', 'Article modifié entre-temps — ' . implode(' ; ', $changed), null, []);

            return ['conflicts' => 1];
        }
        $this->productManager->remove($user, $product);
        $this->entityManager->flush();

        return [];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function typeEdit(User $user, array $row, int $at): array
    {
        $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
        $base = is_array($row['base'] ?? null) ? $row['base'] : [];
        $key = is_string($row['target'] ?? null) ? $row['target'] : '';
        // La cle d'un article cree sans reseau (« p » + identifiant provisoire), ou d'une fiche qui a change de type
        // dans ce lot.
        if (isset($this->idMap[$key])) {
            $key = $this->idMap[$key];
        } elseif (str_starts_with($key, 'p') && isset($this->idMap[substr($key, 1)])) {
            $product = $this->products->findOneForUserByPublicId($user, $this->idMap[substr($key, 1)]);
            $key = $product !== null ? $this->catalog->keyOf($product) : $key;
        }
        $current = $this->fields->typeValues($user, $key);
        $mine = $this->summary($user, CourseOfflineFields::TYPE, $fields);
        if ($current === null) {
            $this->conflicts->record($user, CourseOfflineConflict::KIND_DELETED, $row, $at, CourseOfflineConflict::TARGET_TYPE, null, self::text($base['name'] ?? '') ?: 'Fiche du catalogue', null, $mine, 'Cette fiche n\'existe plus (type supprimé, archivé ou réuni à un autre)', null, []);

            return ['conflicts' => 1];
        }
        $label = $current['label'];
        $accepted = [];
        $conflicts = 0;
        foreach (CourseOfflineFields::touched(CourseOfflineFields::TYPE, $fields) as $setting) {
            $names = CourseOfflineFields::TYPE[$setting];
            $wanted = CourseOfflineFields::pick($names, $fields, $base + $current);
            if (CourseOfflineFields::same($names, $wanted, $current)) {
                continue;
            }
            if (array_intersect($names, array_keys($base)) === [] || !CourseOfflineFields::same($names, $base, $current)) {
                $this->conflicts->record($user, CourseOfflineConflict::KIND_FIELD, $row, $at, CourseOfflineConflict::TARGET_TYPE, $key, $label, $setting, $this->fields->text($user, $setting, $wanted), $this->fields->text($user, $setting, $current), null, $wanted);
                ++$conflicts;
                continue;
            }
            $accepted += $wanted;
        }
        $map = [];
        if ($accepted !== []) {
            $result = $this->fields->applyType($user, $key, $accepted);
            if ($result['error'] !== null || !$result['found']) {
                return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_TYPE, $key, $label, 'invalid', $result['error'] ?? 'Cette fiche n\'existe plus.', $this->summary($user, CourseOfflineFields::TYPE, $accepted)) + ['conflicts' => $conflicts];
            }
            if ($result['key'] !== null && $result['key'] !== $key) {
                // Les articles ont rejoint un autre type: les actions suivantes sur cette fiche suivent.
                $map[$key] = $result['key'];
                if (is_string($row['target'] ?? null) && $row['target'] !== $key) {
                    $map[$row['target']] = $result['key'];
                }
            }
        }

        return ['conflicts' => $conflicts, 'map' => $map];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shelfPrice(User $user, array $row, int $at): array
    {
        $product = $this->productOf($user, $row['product'] ?? null);
        $mine = 'Prix vu en rayon : ' . FrenchNumber::withSymbol(self::text($row['price'] ?? ''));
        ['product' => $kept, 'moved' => $moved, 'own' => $own, 'problem' => $problem] = $this->merged->article($user, $product);
        ['store' => $store, 'moved' => $storeMoved, 'problem' => $storeProblem] = $this->merged->store($user, $row['store'] ?? null);
        if ($kept === null || $store === null) {
            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_SHELF, $product?->getPublicId(), $product !== null ? $this->fields->productLabel($product) : (self::text($row['label'] ?? '') ?: 'Article'), 'gone', ($problem ?? $storeProblem) . ' : le prix noté en rayon n\'a pas été enregistré.', $mine);
        }
        $product = $kept;
        $row['store'] = $store->getPublicId();
        $newer = !filter_var($row['promo'] ?? false, FILTER_VALIDATE_BOOL) ? $this->shelf->notedAfter($user, $product, $row['store'], self::moment($at), $own, $row) : null;
        if ($newer !== null) {
            // Un prix note plus tard le meme jour (en ligne, ou depuis un autre appareil) n'est pas remplace par un
            // plus ancien.
            $price = CourseShelfPrices::price(self::text($row['price'] ?? '')) ?? 0.0;
            if (abs($price - $newer->getUnitPrice()) < 0.005) {
                return [];
            }

            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_SHELF, $product->getPublicId(), $this->fields->productLabel($product), 'conflict', sprintf(
                'Un prix plus récent a déjà été noté pour cet article dans ce magasin (%s le %s) : celui que vous aviez noté sans réseau le %s ne l\'a pas remplacé.',
                CourseUnits::amount($newer->getUnitPrice(), $newer->getUnit()),
                $newer->getRecordedAt()->format('d/m/Y à H:i'),
                self::moment($at)->format('d/m/Y à H:i'),
            ), $mine);
        }
        $result = $this->shelf->submit($user, $product, $row, self::moment($at), $own);
        if ($result['error'] !== null) {
            return $this->refuse($user, $row, $at, CourseOfflineConflict::TARGET_SHELF, $product->getPublicId(), $this->fields->productLabel($product), 'invalid', $result['error'], $mine);
        }
        $said = CourseMergedArticle::said($moved, $storeMoved);
        if ($said !== null) {
            $content = CourseMergedArticle::contentText($own);
            $this->conflicts->record($user, CourseOfflineConflict::KIND_NOTICE, $row, $at, CourseOfflineConflict::TARGET_SHELF, $product->getPublicId(), $this->fields->productLabel($product), null, $mine, null, $said . ' : le prix y a été enregistré' . ($content !== '' && self::text($row['contentEach'] ?? '') === '' ? ', avec le contenu de l\'article où vous l\'aviez noté (' . $content . ').' : '.'), []);
        }
        $this->catalog->reset();

        return [];
    }

    // Outils.

    /**
     * Note une action refusee: elle reste affichee sur l'ecran « Conflits » jusqu'a ce qu'elle soit marquee comme lue.
     *
     * @param array<string, mixed> $row
     * @return array{refused: array{reason: string, message: string}}
     */
    private function refuse(User $user, array $row, int $at, string $targetKind, ?string $targetId, string $label, string $reason, string $message, ?string $mine = null): array
    {
        $this->conflicts->record($user, CourseOfflineConflict::KIND_REJECTED, $row, $at, $targetKind, $targetId, $label, null, $mine, null, $message, []);

        return ['refused' => ['reason' => $reason, 'message' => $message]];
    }

    /**
     * La modification demandee, en une phrase: « Marque : Barilla ; Précision : complètes ».
     *
     * @param array<string, list<string>> $map
     * @param array<string, mixed>        $fields
     */
    private function summary(User $user, array $map, array $fields): string
    {
        $parts = [];
        foreach (CourseOfflineFields::touched($map, $fields) as $setting) {
            $parts[] = CourseOfflineFields::LABELS[$setting] . ' : ' . $this->fields->text($user, $setting, $fields);
        }

        return implode(' ; ', $parts);
    }

    /**
     * L'identifiant reel d'une liste ou d'un produit cree sans reseau dans un envoi precedent: l'appareil peut encore
     * le designer par son identifiant provisoire (ecran pas encore a jour, second onglet).
     *
     * Les accuses de reception gardent la correspondance (30 jours).
     */
    private function stored(User $user, string $ref): ?string
    {
        if ($ref === '' || preg_match(self::ULID, $ref) === 1) {
            return null;
        }
        if ($this->stored === null) {
            $this->stored = [];
            foreach ($this->actions->findBy(['user' => $user, 'op' => ['list.create', 'product.create']], ['id' => 'ASC']) as $past) {
                $map = $past->getResult()['map'] ?? [];
                foreach (is_array($map) ? $map : [] as $from => $to) {
                    $this->stored[(string) $from] = (string) $to;
                }
            }
        }

        return $this->stored[$ref] ?? null;
    }

    private function listOf(User $user, string $ref): ?CourseShoppingList
    {
        $id = $this->idMap[$ref] ?? $this->stored($user, $ref) ?? $ref;
        if ($id !== $ref && !isset($this->idMap[$ref])) {
            // L'appareil recoit (de nouveau) le vrai identifiant.
            $this->idMap[$ref] = $id;
        }
        if (isset($this->lists[$id])) {
            return $this->lists[$id];
        }
        $list = preg_match(self::ULID, $id) === 1 ? $this->listRepository->findOneForUserByPublicId($user, $id) : null;
        if ($list !== null) {
            $this->seen($list);
        }

        return $list;
    }

    /**
     * Ouvre une transaction qui a deja la place d'ecriture, et relit les listes de ce lot: aucune autre requete ne les
     * change avant la fin.
     */
    private function begin(): void
    {
        WriteTransaction::begin($this->entityManager->getConnection());
        foreach ($this->lists as $id => $list) {
            $version = $list->getVersion();
            $this->listRepository->reread($list);
            if ($list->getVersion() !== $version) {
                // Changee par une autre requete depuis le debut du lot (listArchive()).
                $this->versions[$id] = $list->getVersion();
            }
        }
    }

    private function seen(CourseShoppingList $list): void
    {
        $this->lists[$list->getPublicId()] = $list;
        $this->versions[$list->getPublicId()] ??= $list->getVersion();
    }

    private function productOf(User $user, mixed $ref): ?CourseProduct
    {
        $id = is_string($ref) ? ($this->idMap[$ref] ?? $this->stored($user, $ref) ?? $ref) : '';
        if (is_string($ref) && $id !== $ref && !isset($this->idMap[$ref])) {
            $this->idMap[$ref] = $id;
        }

        return preg_match(self::ULID, $id) === 1 ? $this->products->findOneForUserByPublicId($user, $id) : null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
