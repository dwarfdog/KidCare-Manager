<?php

namespace App\Service\Course;

use App\Entity\CourseOfflineAction;
use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseOfflineActionRepository;
use App\Repository\CourseShopGestureRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rejoue sur une liste les gestes faits sans reseau, envoyes en lot a la reconnexion.
 *
 *  - Un geste deja recu (meme identifiant, quelle que soit la liste) n'est pas refait: un envoi rejoue apres une
 *    coupure n'ajoute rien deux fois.
 *  - Entre deux appareils du meme compte, le geste le plus recent l'emporte: un geste plus ancien que le
 *    dernier geste de meme nature (nature()) recu sur la meme ligne est refuse (« conflict »). Un ajout, lui, s'ajoute
 *    toujours a la quantite de la ligne.
 *  - Les boutons « + » et « − » envoient une difference (« delta »): elle s'ajoute a la quantite du moment, quels que soient
 *    les ajouts et les differences recus d'ailleurs. Une quantite exacte ou une unite choisie plus tard l'emporte sur elle.
 *    Sur une ligne cochee entre-temps, « + » et « − » se compensent (CourseShopListEditor::step()).
 *  - Un geste applique autrement que demande a un message (« notes »), garde avec lui: renvoye, il rend le meme.
 *  - Une coche vaut toujours pour la quantite que l'ecran montrait (« shown », joint a la coche): la ligne garde cette part,
 *    prise, et le reste va sur une ligne a prendre. La liste en demande moins: la ligne est prise, avec sa quantite.
 *  - Un produit ajoute sans reseau rejoint la ligne qui le porte deja. Les gestes faits ensuite, sur un ecran qui ne montre
 *    que cet ajout, le disent (« own »: l'ajout, et la quantite de l'ecran): ils ne touchent que cette part. Retiree, le
 *    reste de la ligne demeure; quantite changee, la difference s'applique; autre unite ou autre article, la part va sur
 *    une ligne a elle.
 *  - Un retrait (« Retirer », ou « − » sur la quantite la plus petite) dit la quantite de l'ecran (« shown »): elle seule
 *    s'en va, comme une difference, et ce que la ligne demande de plus demeure (CourseShopListEditor::less()).
 *  - Un retrait qui prend toute la ligne se compare a tous les changements de la ligne: fait avant le dernier d'entre eux (quantite, unite,
 *    coche, article, ajout du meme produit...), il est refuse, la ligne reste, et l'ecran l'indique.
 *  - Une ligne retiree reste retiree: un geste recu ensuite, meme fait plus tard, est refuse (« missing »), et l'ecran
 *    le dit en nommant la ligne (« label », joint au geste par l'appareil).
 *  - Une ligne decochee se reunit a celle du meme produit que l'ecran montrait aussi a prendre (« with », joint au geste):
 *    la ligne decochee reste, avec les deux quantites. Une ligne que l'ecran ne montrait pas reste a part.
 *  - Tout refus nomme la ligne. « refusals » porte ce que l'ecran « Conflits » en garde; un retrait deja fait n'y est pas:
 *    la liste est telle que demande.
 *  - Dans un envoi, l'ordre est celui de la file de l'appareil (CourseDeviceClock::inOrder()).
 *
 * Les gestes sont gardes 30 jours.
 */
final class CourseShopSync
{
    public const KEEP_DAYS = 30;
    public const MAX_GESTURES = 500;
    /** Noms cites au plus dans un message. */
    private const NAMES = 20;

    public function __construct(
        private readonly CourseShopListEditor $editor,
        private readonly CourseShopGestureRepository $gestures,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseListLineMerger $lines,
        private readonly CourseOfflineActionRepository $receipts,
    ) {
    }

    /**
     * @param array<int, mixed> $gestures chacun: id, at (ISO 8601), op, item, tempId, key, label, quantity, unit, article, store, shown, name, with, delta, checked, own
     * @return array{applied: list<string>, rejected: list<array{id: string, reason: string, message: string}>, refusals: list<array{gesture: array<string, mixed>, reason: string, message: string, label: string}>, notes: list<array{id: string, reason: string, message: string}>, idMap: array<string, string>, checks: list<array{item: string, store: string}>} notes: gestes appliques, mais pas exactement comme demande
     */
    public function sync(User $user, CourseShoppingList $list, array $gestures): array
    {
        $applied = [];
        $rejected = [];
        $notes = [];
        $idMap = [];
        $checks = [];
        $refusals = [];
        // $label: le nom de la ligne; null: rien a garder pour l'ecran « Conflits ».
        $reject = static function (array $gesture, string $id, string $reason, string $message, ?string $label) use (&$rejected, &$refusals): void {
            $rejected[] = ['id' => $id, 'reason' => $reason, 'message' => $message];
            if ($label !== null) {
                $refusals[] = ['gesture' => $gesture, 'reason' => $reason, 'message' => $message, 'label' => $label];
            }
        };

        $rows = [];
        foreach (CourseDeviceClock::inOrder(array_values(array_filter(array_slice(array_values($gestures), 0, self::MAX_GESTURES), 'is_array'))) as $gesture) {
            $rows[] = ['at' => CourseDeviceClock::ms($gesture['at']), 'data' => $gesture];
        }
        $again = [];
        foreach ($rows as $row) {
            if (is_string($row['data']['id'] ?? null)) {
                $again[trim($row['data']['id'])] ??= $row['at'];
            }
        }

        // Ce qui a deja ete recu: par identifiant (rejeu), et le dernier geste de chaque nature par ligne (conflit).
        $known = [];
        $latest = [];
        $removed = [];
        // Ligne cochee => ligne de son reste. Et les gestes de chaque ligne, dans l'ordre ou ils sont arrives.
        $rests = [];
        $order = [];
        $logged = [];
        foreach ($this->gestures->findBy(['user' => $user, 'shoppingList' => $list], ['id' => 'ASC']) as $past) {
            $known[$past->getGestureId()] = $past->getItemPublicId();
            $logged[$past->getGestureId()] = $past;
            if (str_starts_with($past->getGestureId(), CourseShopListEditor::PART)) {
                $rests[substr($past->getGestureId(), strlen(CourseShopListEditor::PART), 26)] = (string) $past->getItemPublicId();
            }
            // Recu en ligne, renvoye par la file: l'heure notee a la premiere reception compte aussi le temps
            // d'acheminement, et un geste fait juste apres paraitrait plus ancien. La plus petite des deux heures est
            // retenue.
            if (isset($again[$past->getGestureId()]) && $again[$past->getGestureId()] < $past->getMadeAtMs()) {
                $past->setMadeAtMs($again[$past->getGestureId()]);
            }
            $item = (string) $past->getItemPublicId();
            $nature = self::nature($past->getOp());
            $latest[$item][$nature] = max($latest[$item][$nature] ?? 0, $past->getMadeAtMs());
            $order[$item][] = [$past->getGestureId(), $past->getOp(), $past->getMadeAtMs()];
            if ($past->getOp() === CourseShopListEditor::OP_REMOVE) {
                $removed[$item] = true;
            }
        }

        // Note un geste, et ce que les suivants de cet envoi ont a en savoir.
        $log = function (string $itemId, string $op, int $at, ?string $id = null) use ($user, $list, &$known, &$logged, &$latest, &$order, &$removed): void {
            $gesture = $this->editor->log($user, $list, $itemId, $op, $at, $id);
            $known[$gesture->getGestureId()] = $itemId;
            $logged[$gesture->getGestureId()] = $gesture;
            $latest[$itemId][self::nature($op)] = max($latest[$itemId][self::nature($op)] ?? 0, $at);
            $order[$itemId][] = [$gesture->getGestureId(), $op, $at];
            if ($op === CourseShopListEditor::OP_REMOVE) {
                $removed[$itemId] = true;
            }
        };
        // Des ajouts passent d'une ligne a une autre. $only: seulement celui-ci.
        $follow = static function (string $from, string $to, ?string $only = null) use (&$known, &$logged): void {
            foreach ($logged as $gestureId => $gesture) {
                if ($gesture->getOp() === CourseShopListEditor::OP_ADD && $gesture->getItemPublicId() === $from && ($only === null || $only === (string) $gestureId)) {
                    $gesture->setItemPublicId($to);
                    $known[$gestureId] = $to;
                }
            }
        };

        // Un identifiant ne sert qu'une fois par compte: un geste deja recu sur une autre liste l'est aussi.
        $others = array_map('strval', array_keys(array_diff_key($again, $known)));
        foreach ($others !== [] ? $this->gestures->findBy(['user' => $user, 'gestureId' => $others]) : [] as $past) {
            $known[$past->getGestureId()] = $past->getItemPublicId();
        }

        // Liste archivee: un seul message, qui nomme tout ce qui n'y a pas ete fait.
        $archived = $list->isArchived() ? sprintf('La liste « %s » est archivée : ce qui y a été fait sans réseau n\'a pas été appliqué%s.', $list->getName(), $this->named($user, array_column(array_filter($rows, static fn (array $row): bool => !is_string($row['data']['id'] ?? null) || !array_key_exists(trim($row['data']['id']), $known)), 'data'), $list)) : '';

        // Ce que la premiere reponse disait des gestes deja recus: elle a pu se perdre.
        $said = $this->notesOf($user, array_map('strval', array_keys(array_intersect_key($again, $known))));
        // Ligne cochee => geste dont le message dit la ligne du reste.
        $added = [];
        $new = [];

        $changed = false;
        // Ligne => unite que cet envoi lui a choisie: la quantite qui suit est dans cette unite.
        $units = [];
        // Quantites a refuser avec leur changement d'unite: identifiant => message.
        $withUnit = [];
        foreach ($rows as $index => $row) {
            $data = $row['data'];
            $id = is_string($data['id'] ?? null) ? trim($data['id']) : '';
            $op = is_string($data['op'] ?? null) ? $data['op'] : '';
            $tempId = is_string($data['tempId'] ?? null) ? $data['tempId'] : '';
            if ($id === '' || strlen($id) > 40 || !in_array($op, CourseShopListEditor::OPS, true)) {
                $name = $this->editor->gestureName($user, $data, $this->editor->find($list, is_string($data['item'] ?? null) ? $data['item'] : ''));
                $reject($data, $id, 'invalid', $name !== '' ? CourseShopListEditor::unchanged('', $name) : 'Ce geste n\'a pas été compris.', $name);
                continue;
            }
            if (array_key_exists($id, $known)) {
                // Deja recu: rien n'est refait.
                $applied[] = $id;
                if ($op === CourseShopListEditor::OP_ADD && $tempId !== '' && $known[$id] !== null) {
                    $idMap[$tempId] = $known[$id];
                }
                $line = $op === CourseShopListEditor::OP_ADD && $known[$id] !== null ? $this->editor->find($list, $known[$id]) : null;
                $note = $said[$id] ?? $new[$id]['note'] ?? ($line !== null ? $this->editor->articleNote($user, $line, $data) : null);
                if ($note !== null) {
                    $notes[$id] = ['id' => $id] + $note;
                }
                continue;
            }
            if ($list->isArchived()) {
                $reject($data, $id, 'archived', $archived, $list->getName());
                continue;
            }

            if ($op === CourseShopListEditor::OP_ADD) {
                $result = $this->editor->add($user, $list, $data);
                if ($result['item'] === null) {
                    $reject($data, $id, 'invalid', (string) $result['error'], $this->editor->gestureName($user, $data));
                    continue;
                }
                if ($result['note'] !== null) {
                    $new[$id] = ['op' => $op, 'at' => $row['at'], 'note' => $result['note']];
                }
                $itemId = $result['item']->getPublicId();
                if ($tempId !== '') {
                    $idMap[$tempId] = $itemId;
                }
            } else {
                $itemId = is_string($data['item'] ?? null) ? $data['item'] : '';
                $itemId = $idMap[$itemId] ?? $itemId;
                $own = self::own($data);
                if ($own !== null) {
                    // La part de cet ajout: sa ligne, ou celle du reste quand la ligne a ete cochee ailleurs sans elle.
                    $itemId = $known[$own['add']] ?? $itemId;
                    $rest = isset($rests[$itemId]) && !$own['checked'] && $this->editor->find($list, $itemId)?->isChecked() === true ? $this->editor->find($list, $rests[$itemId]) : null;
                    if ($rest !== null && !$rest->isChecked()) {
                        // Elle y reste: une decoche, ensuite, defait la coche de cette part, pas celle de l'autre ligne.
                        $follow($itemId, $rests[$itemId], $own['add']);
                        $itemId = $rests[$itemId];
                    }
                }
                $item = $this->editor->find($list, $itemId);
                if ($item === null) {
                    $name = $this->editor->gestureName($user, $data);
                    $reject($data, $id, 'missing', self::missing($name, $op, isset($removed[$itemId])), $op !== CourseShopListEditor::OP_REMOVE ? $name : null);
                    continue;
                }
                $ticks = in_array($op, [CourseShopListEditor::OP_CHECK, CourseShopListEditor::OP_UNCHECK], true);
                $next = null;
                if ($op === CourseShopListEditor::OP_UNIT) {
                    $units[$itemId] = $data['unit'] ?? null;
                    // La quantite choisie avec l'unite est le geste suivant, fait a la meme heure.
                    $next = $rows[$index + 1] ?? null;
                    $next = $next !== null && $next['at'] === $row['at'] && ($next['data']['op'] ?? null) === CourseShopListEditor::OP_QUANTITY && isset($next['data']['unit']) && ($next['data']['item'] ?? null) === ($data['item'] ?? null) ? $next['data'] : null;
                }
                // Retrait de la quantite de l'ecran: une difference, quand la ligne demande plus.
                $shown = self::shown($data);
                $restId = $shown !== null ? CourseShopListEditor::parts($logged, $itemId)['rest'] : null;
                $less = $shown !== null ? CourseShopListEditor::less($item, $shown, ($data['checked'] ?? false) === true, $restId !== null ? $this->editor->find($list, $restId) : null) : 0.0;
                $partly = $less !== null && $less < 0;
                if ($op === CourseShopListEditor::OP_REMOVE && $own === null && !$partly && ($latest[$itemId] ?? []) !== [] && max($latest[$itemId]) > $row['at']) {
                    $reject($data, $id, 'conflict', self::stays($this->editor->name($item)), $this->editor->name($item));
                    continue;
                }
                $passed = match (true) {
                    $own !== null && !$ticks => self::overtaken($order[$itemId] ?? [], $own['add'], $row['at'], $op),
                    $op === CourseShopListEditor::OP_STEP || $partly => self::overtaken($order[$itemId] ?? [], '', $row['at'], CourseShopListEditor::OP_STEP),
                    default => ($latest[$itemId][self::nature($op)] ?? 0) > $row['at'],
                };
                if ($passed && ($own === null || $ticks) && $this->alreadyThere($item, $data, $row['at'], $order[$itemId] ?? [], $units[$itemId] ?? null, $this->editor->find($list, (string) CourseShopListEditor::parts($logged, $itemId)['rest'])) && ($next === null || CourseShopListEditor::quantity($next['quantity'] ?? 1) === $item->getDesiredQuantity())) {
                    // Rien a changer, rien a dire.
                    $log($itemId, $op, $row['at'], $id);
                    $applied[] = $id;
                    continue;
                }
                if ($passed) {
                    $reject($data, $id, 'conflict', $partly ? self::stays($this->editor->name($item)) : sprintf('« %s » a été modifié plus récemment depuis un autre appareil : votre modification n\'a pas été appliquée.', $this->editor->name($item)), $this->editor->name($item));
                    continue;
                }
                $stale = $withUnit[$id] ?? null;
                if ($own === null && $op === CourseShopListEditor::OP_UNIT) {
                    $stale = $this->staleUnit($item, $data['unit'] ?? null, $next['quantity'] ?? null, $data['shown'] ?? null);
                    if ($stale !== null && is_string($next['id'] ?? null)) {
                        $withUnit[trim($next['id'])] = $stale;
                    }
                }
                $stale ??= match (true) {
                    $op === CourseShopListEditor::OP_CHECK => $this->staleTick($item, $data['shown'] ?? null),
                    $shown !== null && $less === 0.0 && is_bool($data['checked'] ?? null) => $this->staleRemoval($item, $data['checked']),
                    default => null,
                };
                if ($stale !== null) {
                    $reject($data, $id, 'conflict', $stale, $this->editor->name($item));
                    continue;
                }
                if ($less === null) {
                    $reject($data, $id, 'conflict', self::otherUnit($this->editor->name($item)), $this->editor->name($item));
                    continue;
                }
                $share = $own !== null && !$ticks ? CourseUnits::convert($own['quantity'], $own['unit'], $item->getUnit()) : null;
                $delta = match (true) {
                    $partly => $less,
                    $op === CourseShopListEditor::OP_STEP => CourseShopListEditor::delta($item, $data['delta'] ?? null, $data['unit'] ?? null),
                    $share !== null && $op === CourseShopListEditor::OP_QUANTITY => CourseShopListEditor::delta($item, CourseShopListEditor::quantity($data['quantity'] ?? 1) - $own['quantity'], $own['unit']) ?? 0.0,
                    $share !== null && $op === CourseShopListEditor::OP_REMOVE && $share < $item->getDesiredQuantity() => -$share,
                    default => null,
                };
                if (($own !== null && !$ticks && $share === null) || ($op === CourseShopListEditor::OP_STEP && $delta === null)) {
                    $name = $this->editor->name($item);
                    is_numeric($data['delta'] ?? 0)
                        ? $reject($data, $id, 'conflict', self::otherUnit($name), $name)
                        : $reject($data, $id, 'invalid', CourseShopListEditor::unchanged($op, $name), $name);
                    continue;
                }
                if ($delta !== null) {
                    // Une difference: la part retiree ou changee d'un ajout, ou un « + » ou un « − ».
                    $parts = CourseShopListEditor::parts($logged, $itemId);
                    $result = $this->editor->step($list, $item, $delta, $own['checked'] ?? ($data['checked'] ?? false) === true, $op === CourseShopListEditor::OP_STEP, $parts['rest'] !== null ? $this->editor->find($list, $parts['rest']) : null, $parts['withdrawn']);
                    if ($result['gone'] !== null) {
                        $follow($result['gone']->getPublicId(), $itemId);
                        $log($result['gone']->getPublicId(), CourseShopListEditor::OP_REMOVE, $row['at']);
                    }
                    foreach ($result['logs'] as [$lineId, $logOp, $logId]) {
                        // La part d'un ajout retiree n'est pas rendue par un « + ».
                        if ($own === null || $op !== CourseShopListEditor::OP_REMOVE || $logOp !== CourseShopListEditor::OP_STEP) {
                            $log($lineId, $logOp, $row['at'], $logId);
                        }
                    }
                    if (isset($added[$itemId]) && ($result['rest'] ?? $result['gone']) !== null) {
                        // Un seul message par ligne: la quantite a prendre a la fin de cet envoi.
                        $earlier = $added[$itemId];
                        unset($new[$earlier], $added[$itemId]);
                        if ($result['note'] === null && $result['rest'] !== null) {
                            $new[$earlier] = ['op' => $op, 'at' => $row['at'], 'note' => $this->editor->addedNote($item, $result['rest'])];
                            $added[$itemId] = $earlier;
                        }
                    }
                    if ($shown !== null && $result['note'] === null) {
                        $new[$id] = ['op' => $op, 'at' => $row['at'], 'note' => $this->editor->lessNote($result['rest'] ?? $item, $shown)];
                    }
                    if ($result['note'] !== null) {
                        $new[$id] = ['op' => $op, 'at' => $row['at'], 'note' => $result['note']];
                        if ($result['rest'] !== null) {
                            $added[$itemId] = $id;
                        }
                    }
                    $log($itemId, CourseShopListEditor::OP_STEP, $row['at'], $id);
                    $applied[] = $id;
                    $changed = true;
                    continue;
                }
                $whole = null;
                if ($share !== null && $op !== CourseShopListEditor::OP_REMOVE && $share < $item->getDesiredQuantity()) {
                    // Autre unite, autre article ou autre type pour cette seule part: elle a sa ligne.
                    $whole = $item;
                    $item = $this->editor->detach($list, $whole, $share);
                }
                $since = $latest[$itemId][CourseShopListEditor::OP_QUANTITY] ?? 0;
                $kept = $op === CourseShopListEditor::OP_CHECK ? $this->editor->keepShown($user, $list, $item, $data['shown'] ?? null, $since) : null;
                if ($kept !== null) {
                    $restId = $kept['rest']->getPublicId();
                    $rests[$itemId] = $restId;
                    $logged[$kept['gesture']->getGestureId()] = $kept['gesture'];
                    $latest[$restId][CourseShopListEditor::OP_QUANTITY] = max($latest[$restId][CourseShopListEditor::OP_QUANTITY] ?? 0, $since);
                    $new[$id] = ['op' => $op, 'at' => $row['at'], 'note' => $kept['note']];
                }
                $done = $this->editor->change($user, $list, $item, match ($op) {
                    CourseShopListEditor::OP_CHECK => ['checked' => true],
                    CourseShopListEditor::OP_UNCHECK => ['checked' => false],
                    CourseShopListEditor::OP_QUANTITY => ['quantity' => $data['quantity'] ?? 1],
                    CourseShopListEditor::OP_UNIT => ['unit' => $data['unit'] ?? null],
                    CourseShopListEditor::OP_ARTICLE => ['article' => $data['article'] ?? ''],
                    CourseShopListEditor::OP_TYPE => ['type' => $data['type'] ?? null],
                    default => ['remove' => true],
                });
                if ($done === []) {
                    if ($whole !== null) {
                        $whole->setDesiredQuantity(round($whole->getDesiredQuantity() + $item->getDesiredQuantity(), 3));
                        $list->removeItem($item);
                    }
                    $reject($data, $id, 'invalid', CourseShopListEditor::unchanged($op, $this->editor->name($item)), $this->editor->name($item));
                    continue;
                }
                if ($whole !== null) {
                    $follow($itemId, $item->getPublicId(), $own['add'] ?? '');
                    $itemId = $item->getPublicId();
                    if (isset($idMap[$data['item'] ?? ''])) {
                        $idMap[$data['item']] = $itemId;
                    }
                }
                // La ligne que l'ecran montrait aussi a prendre, et celle du reste d'une coche: elle est defaite.
                $twins = $op === CourseShopListEditor::OP_UNCHECK ? array_unique([is_string($data['with'] ?? null) ? ($idMap[$data['with']] ?? $data['with']) : '', $rests[$itemId] ?? '']) : [];
                foreach ($twins as $twinId) {
                    $twin = $this->editor->find($list, $twinId);
                    if ($twin !== null && $this->editor->rejoin($list, $item, $twin)) {
                        // A l'heure du geste: ceux que l'appareil fait ensuite sur la ligne reunie ne sont pas plus anciens.
                        $follow($twinId, $itemId);
                        $log($twinId, CourseShopListEditor::OP_REMOVE, $row['at']);
                        $log($itemId, CourseShopListEditor::OP_ADD, $row['at']);
                    }
                }
                if ($op === CourseShopListEditor::OP_CHECK && is_string($data['store'] ?? null) && $data['store'] !== '') {
                    $checks[] = ['item' => $itemId, 'store' => $data['store']];
                }
            }
            $log($itemId, $op, $row['at'], $id);
            $applied[] = $id;
            $changed = true;
            if ($op === CourseShopListEditor::OP_TYPE) {
                // La liste portait peut-etre deja le type choisi: une seule ligne.
                $this->lines->merge($user, $item->getGroup() ?? $item->getProduct());
                // Les ajouts d'une ligne reunie ont suivi (CourseListLineMerger).
                foreach ($logged as $gestureId => $gesture) {
                    $known[$gestureId] = $gesture->getItemPublicId();
                }
            }
        }

        foreach ($new as $id => $one) {
            $notes[$id] = ['id' => (string) $id] + $one['note'];
            $this->keepNote($user, (string) $id, $one['op'], $one['at'], $one['note']);
        }
        if ($changed) {
            $list->touch();
        }
        $this->entityManager->flush();
        $this->purge($user);

        return ['applied' => $applied, 'rejected' => $rejected, 'refusals' => $refusals, 'notes' => array_values($notes), 'idMap' => $idMap, 'checks' => $checks];
    }

    /**
     * Garde ce que la reponse dit d'un geste applique autrement que demande: renvoye parce que cette reponse s'est perdue,
     * il la recoit de nouveau. A l'appelant de faire le flush.
     *
     * @param array{reason: string, message: string} $note
     */
    public function keepNote(User $user, string $id, string $op, int $at, array $note): void
    {
        if ($this->receipts->knownAmong($user, [$id]) !== []) {
            return;
        }
        $this->entityManager->persist((new CourseOfflineAction())
            ->setUser($user)
            ->setActionId($id)
            ->setOp($op)
            ->setMadeAtMs($at)
            ->setOutcome(CourseOfflineAction::APPLIED)
            ->setResult(['reason' => $note['reason'], 'message' => $note['message']]));
    }

    /**
     * Les messages gardes de ces gestes (keepNote()).
     *
     * @param list<string> $ids
     *
     * @return array<string, array{reason: string, message: string}> par identifiant de geste
     */
    public function notesOf(User $user, array $ids): array
    {
        $notes = [];
        foreach ($ids !== [] ? $this->receipts->knownAmong($user, $ids) : [] as $id => $receipt) {
            $result = $receipt->getResult();
            if ($receipt->getOutcome() === CourseOfflineAction::APPLIED && is_string($result['message'] ?? null)) {
                $notes[$id] = ['reason' => is_string($result['reason'] ?? null) ? $result['reason'] : '', 'message' => $result['message']];
            }
        }

        return $notes;
    }

    /**
     * Ce qu'un geste dit de la part que son appareil a ajoutee: l'identifiant de l'ajout, et ce que l'ecran montrait de la
     * ligne avant ce geste. Null: l'ecran montrait la ligne du serveur.
     *
     * @param array<string, mixed> $data
     *
     * @return array{add: string, quantity: float, unit: string, checked: bool}|null
     */
    private static function own(array $data): ?array
    {
        $own = $data['own'] ?? null;
        if (!is_array($own) || !is_string($own['add'] ?? null) || !is_numeric($own['quantity'] ?? null) || (float) $own['quantity'] <= 0 || !in_array($own['unit'] ?? null, CourseProduct::UNITS, true)) {
            return null;
        }

        return ['add' => $own['add'], 'quantity' => (float) $own['quantity'], 'unit' => $own['unit'], 'checked' => ($own['checked'] ?? false) === true];
    }

    /**
     * La quantite que l'ecran montrait au moment d'un retrait; null: un autre geste, un retrait qui ne la dit pas, ou celui
     * d'une part (own()).
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null { quantity, unit }
     */
    private static function shown(array $data): ?array
    {
        return ($data['op'] ?? null) === CourseShopListEditor::OP_REMOVE && self::own($data) === null && is_array($data['shown'] ?? null) ? $data['shown'] : null;
    }

    /**
     * Vrai quand un geste qui ne porte que sur une part, ou une difference, vient apres un choix plus recent: quantite
     * exacte ou unite; pour un retrait ou un changement d'article, une coche ou un autre choix d'article aussi.
     *
     * Seuls comptent les choix arrives apres l'ajout ($add) de cette part: ceux d'avant ne la connaissaient pas.
     *
     * @param list<array{0: string, 1: string, 2: int}> $order gestes de la ligne, dans l'ordre d'arrivee: identifiant, op, heure
     */
    private static function overtaken(array $order, string $add, int $at, string $op): bool
    {
        $choices = match ($op) {
            CourseShopListEditor::OP_REMOVE => [CourseShopListEditor::OP_QUANTITY, CourseShopListEditor::OP_UNIT, CourseShopListEditor::OP_CHECK],
            CourseShopListEditor::OP_ARTICLE, CourseShopListEditor::OP_TYPE => [CourseShopListEditor::OP_ARTICLE, CourseShopListEditor::OP_TYPE, CourseShopListEditor::OP_CHECK],
            default => [CourseShopListEditor::OP_QUANTITY, CourseShopListEditor::OP_UNIT],
        };
        $from = array_search($add, array_column($order, 0), true);
        foreach (array_slice($order, $from !== false ? $from + 1 : 0) as [, $past, $made]) {
            if ($made > $at && in_array($past, $choices, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un changement d'unite fait sur un ecran qui ne montrait pas la quantite ou l'unite de la ligne: ce que l'ecran doit
     * dire. Null: il la montrait, il ne dit pas ce qu'il montrait, ou la ligne est deja ce qui est demande.
     *
     * @param mixed $quantity la quantite choisie avec l'unite; null: aucune
     * @param mixed $shown    { quantity, unit } de l'ecran avant le geste
     */
    public function staleUnit(CourseShoppingListItem $item, mixed $unit, mixed $quantity, mixed $shown): ?string
    {
        if (!is_array($shown) || !is_numeric($shown['quantity'] ?? null)
            || ($unit === $item->getUnit() && ($quantity === null || CourseShopListEditor::quantity($quantity) === $item->getDesiredQuantity()))
            || (($shown['unit'] ?? null) === $item->getUnit() && round((float) $shown['quantity'], 3) === round($item->getDesiredQuantity(), 3))) {
            return null;
        }

        return sprintf('« %s » a changé entre-temps, sans que votre écran le montre : votre changement d\'unité n\'a pas été appliqué, la ligne reste à %s.', $this->editor->name($item), CourseUnits::quantity($item->getDesiredQuantity(), $item->getUnit()));
    }

    /**
     * Une coche faite sur un ecran qui montrait une autre sorte d'unite: ce que l'ecran doit dire, ou null.
     *
     * @param mixed $shown { quantity, unit } de l'ecran
     */
    public function staleTick(CourseShoppingListItem $item, mixed $shown): ?string
    {
        if ($item->isChecked() || !is_array($shown) || !in_array($shown['unit'] ?? null, CourseProduct::UNITS, true) || CourseUnits::convert(1.0, $shown['unit'], $item->getUnit()) !== null) {
            return null;
        }

        return sprintf('L\'unité de « %s » a changé entre-temps, sans que votre écran le montre : votre coche n\'a pas été appliquée, la ligne reste à %s à prendre.', $this->editor->name($item), CourseUnits::quantity($item->getDesiredQuantity(), $item->getUnit()));
    }

    /** Le retrait d'une ligne entiere, cochee ou decochee ailleurs sans que l'ecran le montre: ce qu'il doit dire, ou null. */
    public function staleRemoval(CourseShoppingListItem $item, bool $shownChecked): ?string
    {
        if ($item->isChecked() === $shownChecked) {
            return null;
        }

        return sprintf($item->isChecked()
            ? '« %s » a été coché entre-temps, sans que votre écran le montre : il reste dans la liste, coché.'
            : '« %s » a été décoché entre-temps, sans que votre écran le montre : il reste dans la liste, à prendre.', $this->editor->name($item));
    }

    /**
     * Vrai quand la ligne est deja ce qu'un geste demande, par le meme choix fait plus tard ailleurs: meme coche, meme
     * unite, meme quantite exacte, meme article ou meme type.
     *
     * Faux quand l'ecran a coche plus que la ligne cochee, et que le reste est encore a prendre; et quand la quantite n'est
     * la meme que par un ajout ou un « + », ou dans une autre unite.
     *
     * @param array<string, mixed>                         $data
     * @param list<array{0: string, 1: string, 2: int}>    $order gestes de la ligne: identifiant, op, heure
     * @param mixed                                        $unit  l'unite choisie par ce meme envoi, s'il y en a une
     * @param CourseShoppingListItem|null                  $rest  la ligne du reste d'une coche
     */
    private function alreadyThere(CourseShoppingListItem $item, array $data, int $at, array $order, mixed $unit, ?CourseShoppingListItem $rest): bool
    {
        $since = array_column(array_filter($order, static fn (array $past): bool => $past[2] > $at && self::nature($past[1]) === self::nature((string) $data['op'])), 1);
        switch ($data['op']) {
            case CourseShopListEditor::OP_CHECK:
                $shown = is_array($data['shown'] ?? null) && is_numeric($data['shown']['quantity'] ?? null) && in_array($data['shown']['unit'] ?? null, CourseProduct::UNITS, true)
                    ? CourseUnits::convert((float) $data['shown']['quantity'], $data['shown']['unit'], $item->getUnit())
                    : null;

                return $item->isChecked() && ($shown === null || $shown <= $item->getDesiredQuantity() || $rest === null || $rest->isChecked());
            case CourseShopListEditor::OP_UNCHECK:
                return !$item->isChecked();
            case CourseShopListEditor::OP_UNIT:
                return ($data['unit'] ?? null) === $item->getUnit();
            case CourseShopListEditor::OP_QUANTITY:
                return CourseShopListEditor::quantity($data['quantity'] ?? 1) === $item->getDesiredQuantity()
                    && array_diff($since, [CourseShopListEditor::OP_QUANTITY, CourseShopListEditor::OP_UNIT]) === []
                    && ($unit !== null ? $unit === $item->getUnit() : !in_array(CourseShopListEditor::OP_UNIT, $since, true));
            case CourseShopListEditor::OP_ARTICLE:
                return ($data['article'] ?? '') === (string) $item->getProduct()?->getPublicId();
            case CourseShopListEditor::OP_TYPE:
                return ($data['type'] ?? null) === ($item->getGroup() !== null ? 'g' . $item->getGroup()->getPublicId() : 'p' . $item->getProduct()?->getPublicId());
            default:
                return false;
        }
    }

    private static function stays(string $name): string
    {
        return sprintf('« %s » reste dans la liste : votre retrait n\'a pas été appliqué, car cette ligne a été modifiée depuis.', $name);
    }

    public static function otherUnit(string $name): string
    {
        return sprintf('L\'unité de « %s » a changé depuis un autre appareil : votre modification n\'a pas été appliquée.', $name);
    }

    /**
     * Ce que ces gestes visaient, entre parentheses: « (Café moulu, Coquillettes et 3 autres) ». Vide: rien n'est connu.
     *
     * @param list<array<string, mixed>> $gestures
     */
    public function named(User $user, array $gestures, ?CourseShoppingList $list = null): string
    {
        $names = array_values(array_unique(array_filter(array_map(function (array $gesture) use ($user, $list): string {
            $item = $list !== null && is_string($gesture['item'] ?? null) ? $this->editor->find($list, $gesture['item']) : null;

            return $this->editor->gestureName($user, $gesture, $item);
        }, $gestures), static fn (string $name): bool => $name !== '')));
        if ($names === []) {
            return '';
        }
        $left = count($names) - self::NAMES;

        return ' (' . implode(', ', array_slice($names, 0, self::NAMES)) . ($left > 0 ? ' et ' . $left . ' autre' . ($left > 1 ? 's' : '') : '') . ')';
    }

    /**
     * Message d'un geste sur une ligne absente de la liste. $label: nom de la ligne sur l'appareil, vide s'il n'est pas
     * joint.
     */
    public static function missing(string $label, string $op, bool $removed): string
    {
        $label = mb_substr(trim($label), 0, 120);
        $line = $label !== '' ? sprintf('La ligne « %s »', $label) : 'Une ligne';
        if ($op === CourseShopListEditor::OP_REMOVE) {
            return $line . ' n\'était déjà plus dans la liste.';
        }

        return $line . ($removed ? ' a été retirée de la liste entre-temps' : ' n\'est plus dans la liste') . ' : votre modification n\'a pas été appliquée.';
    }

    /** Oublie les gestes de plus de 30 jours: au-dela, un appareil ne rejoue pas un geste aussi ancien. */
    public function purge(User $user): void
    {
        $this->entityManager->createQuery('DELETE FROM App\\Entity\\CourseShopGesture g WHERE g.user = :user AND g.receivedAt < :limit')
            ->setParameter('user', $user)
            ->setParameter('limit', new \DateTime('-' . self::KEEP_DAYS . ' days'))
            ->execute();
    }

    /**
     * Le reglage de la ligne qu'un geste ecrit: entre deux gestes de meme nature, le dernier l'emporte.
     *
     * Cocher et decocher: la coche. Quantite, difference, unite et ajout du meme produit: la quantite, qui ne vaut que dans son
     * unite. Article et type de produit: ce que la ligne designe.
     */
    public static function nature(string $op): string
    {
        return match ($op) {
            CourseShopListEditor::OP_UNCHECK => CourseShopListEditor::OP_CHECK,
            CourseShopListEditor::OP_ADD, CourseShopListEditor::OP_STEP, CourseShopListEditor::OP_UNIT => CourseShopListEditor::OP_QUANTITY,
            CourseShopListEditor::OP_TYPE => CourseShopListEditor::OP_ARTICLE,
            default => $op,
        };
    }
}
