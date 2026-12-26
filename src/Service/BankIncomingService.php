<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankImportBatch;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Integre des lignes venues de la banque (fichier importe ou synchronisation) sans creer de doublon.
 *
 * Pour chaque ligne, un plan propose l'une de ces actions, modifiable avant validation:
 * - "duplicate": la ligne a deja ete integree, elle est ignoree (sauf quand l'annulation de son import a archive son
 *   operation: la ligne est alors traitee comme nouvelle);
 * - "match": une operation deja connue (saisie, recurrence, echeance de pret) lui correspond: elle est rapprochee,
 *   passee en "reelle" a la date de la banque si elle etait prevue, et verifiee;
 * - "create": une nouvelle operation est creee, verifiee d'office puisqu'elle vient de la banque;
 * - "ignore": rien n'est fait (cas par defaut d'une ligne anterieure au solde initial du compte).
 *
 * Chaque ligne porte toutes les operations qui peuvent lui correspondre. Les propositions sont recalculees d'apres les
 * lignes deja choisies (BankStatementMatcher).
 */
final class BankIncomingService
{
    public const ACTION_DUPLICATE = 'duplicate';
    public const ACTION_MATCH = 'match';
    public const ACTION_CREATE = 'create';
    public const ACTION_IGNORE = 'ignore';

    /**
     * Ecart de date tolere entre la banque et une operation realisee, une operation creee par un ticket de courses (sa
     * date est celle de l'achat, la banque ecrit celle du debit), puis une operation prevue.
     */
    private const REAL_WINDOW_DAYS = 4;
    private const RECEIPT_WINDOW_DAYS = 10;
    private const PLANNED_WINDOW_DAYS = 10;

    public function __construct(
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankEncryptionService $encryption,
        private readonly BankEntryAssistant $assistant,
        private readonly BankCategoryRuleMatcher $ruleMatcher,
        private readonly BankImportUndoService $undoService,
        private readonly BankAlertService $alerts,
        private readonly BankAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAnticipatedChargeReader $anticipatedReader,
        private readonly BankAnticipatedChargeManager $anticipatedManager,
        private readonly BankIncomeOccurrenceMatcher $occurrences,
        private readonly BankStatementMatcher $statement,
    ) {
    }

    /**
     * @param list<BankIncomingLine>                                                                              $lines
     * @param array<int, array{action?: string, operation?: string, category?: ?BankCategory, anticipated?: bool}> $choices rang de la ligne => choix deja faits: ces lignes les gardent, les autres sont proposees d'apres ce qui reste
     * @param bool                                                                                               $strict  refuse une operation qui n'est plus possible ou choisie pour deux lignes (sinon la ligne redevient libre)
     *
     * Une ligne a creer peut aussi recevoir une proposition de rattachement a une charge anticipee (meme categorie ou
     * libelle proche, une seule ligne par charge et par periode): elle n'est appliquee que si l'apercu est valide avec
     * la case cochee.
     *
     * @return list<array{index: int, line: BankIncomingLine, hash: string, undone: ?BankTransaction, action: string, candidate: ?BankTransaction, options: list<array{operation: BankTransaction, gap: int, named: bool, free: bool}>, category: ?BankCategory, note: ?string, anticipated: ?array{charge: \App\Entity\BankAnticipatedCharge, label: string, period: array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}, checked: bool}}>
     */
    public function plan(User $user, BankAccount $account, array $lines, array $choices = [], bool $strict = true): array
    {
        if ($account->isLoan() || $account->isArchived()) {
            throw new \InvalidArgumentException('Les opérations ne peuvent pas être intégrées à un prêt ni à un compte archivé.');
        }
        if ($lines === []) {
            return [];
        }
        $dates = array_map(static fn (BankIncomingLine $line): \DateTimeImmutable => $line->date, $lines);
        $existing = $this->transactionRepository->findAroundForAccount(
            $account,
            min($dates)->modify('-' . self::PLANNED_WINDOW_DAYS . ' days'),
            max($dates)->modify('+' . self::PLANNED_WINDOW_DAYS . ' days'),
        );
        $today = new \DateTimeImmutable('today');
        $start = \DateTimeImmutable::createFromInterface($account->getInitialBalanceDate())->setTime(0, 0);
        $taken = [];
        $seen = [];
        $plan = [];
        $pending = [];
        $exact = [];
        $names = $this->statement->names($user, $existing);
        $withCharges = $account->getType() === BankAccount::TYPE_CURRENT && $this->anticipatedReader->hasActive($user);
        $suggestionCache = [];
        foreach ($lines as $index => $line) {
            // Deux lignes identiques dans un meme releve sont deux operations distinctes: leur rang les distingue.
            $base = $line->externalId !== null ? 'ext|' . $line->externalId : $line->date->format('Y-m-d') . '|' . number_format($line->amount, 2, '.', '') . '|' . BankTransactionFinder::normalize($line->label);
            $rank = $seen[$base] = ($seen[$base] ?? 0) + 1;
            $hash = hash('sha256', $account->getPublicId() . '|' . $base . ($line->externalId !== null ? '' : '|' . $rank));
            $known = $this->transactionRepository->findOneByImportHash($user, $account, $hash);
            $undone = $known !== null && $this->undoService->isArchivedByUndo($known) ? $known : null;
            $row = ['index' => $index, 'line' => $line, 'hash' => $hash, 'undone' => $undone, 'action' => self::ACTION_CREATE, 'candidate' => null, 'options' => [], 'category' => null, 'note' => null, 'anticipated' => null];

            if ($known !== null && $undone === null) {
                $plan[] = ['action' => self::ACTION_DUPLICATE, 'note' => 'Déjà intégrée lors d\'un import précédent.'] + $row;
                continue;
            }
            if ($line->date > $today) {
                $plan[] = ['action' => self::ACTION_IGNORE, 'note' => 'Datée dans le futur : elle sera reprise quand elle sera passée.'] + $row;
                continue;
            }
            $exact[$index] = BankStatementMatcher::options($line, $this->sameAmount($existing, $line), $names);
            $row['options'] = $line->amount > 0
                ? BankStatementMatcher::options($line, array_values(array_filter($existing, fn (BankTransaction $transaction): bool => in_array($transaction, array_column($exact[$index], 'operation'), true) || $this->occurrences->fits($transaction, $account, $line->date, false))), $names)
                : $exact[$index];
            $row['category'] = $this->assistant->suggestCategory($user, $line->label, $line->amount > 0);
            if ($line->date < $start) {
                $row['action'] = self::ACTION_IGNORE;
                $row['note'] = sprintf('Antérieure au solde initial du compte (%s) : la créer fausserait le solde.', $start->format('d/m/Y'));
            }
            $plan[] = $row;
        }

        // Les lignes deja choisies gardent leur operation, ou n'en prennent pas.
        $open = [];
        foreach ($plan as $position => $row) {
            $choice = $choices[$row['index']] ?? [];
            if (!isset($exact[$row['index']])) {
                continue;
            }
            if (in_array($choice['action'] ?? null, [self::ACTION_CREATE, self::ACTION_IGNORE], true)) {
                $plan[$position]['action'] = $choice['action'];
                continue;
            }
            $open[$position] = $row['line'];
            if (($choice['action'] ?? null) !== self::ACTION_MATCH || ($choice['operation'] ?? '') === '') {
                continue;
            }
            $chosen = array_values(array_filter(array_column($row['options'], 'operation'), static fn (BankTransaction $operation): bool => $operation->getPublicId() === $choice['operation']))[0] ?? null;
            if ($chosen !== null && !isset($taken[spl_object_id($chosen)])) {
                $taken[spl_object_id($chosen)] = true;
                $plan[$position] = ['action' => self::ACTION_MATCH, 'candidate' => $chosen, 'note' => null] + $row;
                unset($open[$position]);
            } elseif ($strict) {
                throw new BankIncomingChoiceException(sprintf(
                    $chosen !== null
                        ? 'Rien n\'a été intégré : deux lignes du relevé sont rapprochées de la même opération, dont celle du %s (« %s »). Choisissez une opération pour chacune.'
                        : 'Rien n\'a été intégré : l\'opération choisie pour la ligne du %s (« %s ») a changé, ou n\'existe plus. La proposition de cette ligne a été refaite : vérifiez-la.',
                    $row['line']->date->format('d/m/Y'), $row['line']->label,
                ));
            }
        }

        // Le montant exact d'abord, sur tout le releve; ensuite seulement une entree se rapproche de l'occurrence d'un
        // revenu recurrent, quel que soit son montant: la banque donne alors le montant et la date, et le salaire verse
        // plus tot ou d'un autre montant ne cree pas de doublon.
        foreach ([true, false] as $sameAmount) {
            $options = array_map(static fn (int $position): array => array_values(array_filter(
                $sameAmount ? $exact[$plan[$position]['index']] : $plan[$position]['options'],
                static fn (array $option): bool => !isset($taken[spl_object_id($option['operation'])]),
            )), array_combine(array_keys($open), array_keys($open)));
            foreach (BankStatementMatcher::assign($options, $open) as $position => $operation) {
                $taken[spl_object_id($operation)] = true;
                $plan[$position] = ['action' => self::ACTION_MATCH, 'candidate' => $operation, 'note' => null] + $plan[$position];
                unset($open[$position]);
            }
        }
        foreach ($plan as $position => $row) {
            $plan[$position]['options'] = array_map(static fn (array $option): array => $option + ['free' => !isset($taken[spl_object_id($option['operation'])])], $row['options']);
            $line = $row['line'];
            if ($withCharges && $row['action'] === self::ACTION_CREATE && $line->amount < 0 && $line->date >= $start) {
                $pending[$position] = $this->anticipatedReader->suggestions($user, $line->label, $row['category'], $line->date, $account, null, $suggestionCache);
            }
        }

        // Une charge et une periode ne se proposent qu'a une ligne. Les lignes au libelle proche passent d'abord (dans
        // l'ordre du fichier), puis celles de meme categorie seulement. Seul un libelle proche coche la case d'office:
        // une categorie commune ne suffit pas a reconnaitre la depense.
        $proposed = [];
        foreach ([true, false] as $closeLabel) {
            foreach ($pending as $position => $suggestions) {
                if ($plan[$position]['anticipated'] !== null) {
                    continue;
                }
                foreach ($suggestions as $suggestion) {
                    $close = in_array(BankAnticipatedChargeReader::REASON_LABEL, $suggestion['reasons'], true);
                    $key = $suggestion['charge']->getId() . '|' . $suggestion['period']['key'];
                    if ($close === $closeLabel && !isset($proposed[$key])) {
                        $proposed[$key] = true;
                        $plan[$position]['anticipated'] = ['charge' => $suggestion['charge'], 'label' => $suggestion['label'], 'period' => $suggestion['period'], 'checked' => $close];
                        break;
                    }
                }
            }
        }

        // Categorie et case deja choisies: elles ne changent pas la charge proposee.
        foreach ($plan as $position => $row) {
            $choice = $choices[$row['index']] ?? [];
            if (array_key_exists('category', $choice)) {
                $plan[$position]['category'] = $choice['category'];
            }
            if ($row['anticipated'] !== null && isset($choice['anticipated'])) {
                $plan[$position]['anticipated']['checked'] = $choice['anticipated'];
            }
        }

        return $plan;
    }

    /**
     * Applique le plan avec l'action, la categorie et le rattachement retenus pour chaque ligne.
     *
     * @param list<BankIncomingLine>                                                                              $lines
     * @param array<int, array{action?: string, operation?: string, category?: ?BankCategory, anticipated?: bool}> $choices rang de la ligne => choix ("operation": identifiant de l'operation a rapprocher, "anticipated": case cochee)
     *
     * @return array{batch: BankImportBatch, created: int, matched: int, ignored: int, duplicates: int, anticipated: int}
     */
    public function apply(User $user, BankAccount $account, array $lines, array $choices, string $origin, string $source = BankTransaction::SOURCE_IMPORT): array
    {
        $plan = $this->plan($user, $account, $lines, $choices);
        $batch = (new BankImportBatch())->setUser($user)->setAccount($account)->setOriginalFilename(mb_substr($origin, 0, 255));
        $this->entityManager->persist($batch);
        $counts = ['created' => 0, 'matched' => 0, 'ignored' => 0, 'duplicates' => 0];
        // La verification posee par l'import porte l'instant exact du lot: l'annulation la distingue ainsi d'une
        // verification manuelle.
        $now = \DateTime::createFromInterface($batch->getCreatedAt());
        $attach = [];
        foreach ($plan as $row) {
            $choice = $choices[$row['index']] ?? [];
            $action = $row['action'];
            $line = $row['line'];
            if ($row['undone'] !== null && in_array($action, [self::ACTION_MATCH, self::ACTION_CREATE], true)) {
                $this->undoService->release($row['undone']);
            }
            if ($action === self::ACTION_DUPLICATE) {
                ++$counts['duplicates'];
            } elseif ($action === self::ACTION_IGNORE) {
                ++$counts['ignored'];
            } elseif ($action === self::ACTION_MATCH && $row['candidate'] !== null) {
                $this->match($user, $row['candidate'], $line, $row['hash'], $now);
                ++$counts['matched'];
            } else {
                $category = array_key_exists('category', $choice) ? $choice['category'] : $row['category'];
                $transaction = (new BankTransaction())
                    ->setUser($user)
                    ->setAccount($account)
                    ->setCategory($category)
                    ->setDate($line->date)
                    ->setEncryptedLabel($this->encryption->encrypt($line->label) ?? '')
                    ->setSignedAmount($line->amount)
                    ->setStatus(BankTransaction::STATUS_REAL)
                    ->setSource($source)
                    ->setImportHash($row['hash'])
                    ->setImportBatch($batch)
                    ->setMember($account->getDefaultMember());
                if ($category === null) {
                    $this->ruleMatcher->apply($user, $transaction);
                }
                if ($line->amount > 0) {
                    $transaction->setNature($transaction->getCategory()?->resolveIncomeNature() ?? BankTransaction::NATURE_INCOME);
                }
                $transaction->markVerified($now);
                $transaction->setImportedStateHash($this->undoService->fingerprint($transaction));
                $this->entityManager->persist($transaction);
                ++$counts['created'];
                if ($row['anticipated'] !== null && ($choice['anticipated'] ?? false) === true) {
                    $attach[] = [$transaction, $row['anticipated']['charge']];
                }
            }
        }
        // Rattachements confirmes dans l'apercu: chaque operation remplace la reservation de sa periode. Une periode
        // deja servie entre-temps laisse l'operation non rattachee.
        $counts['anticipated'] = 0;
        foreach ($attach as [$transaction, $charge]) {
            try {
                $this->anticipatedManager->link($user, $transaction, $charge);
                ++$counts['anticipated'];
            } catch (\InvalidArgumentException) {
            }
        }
        $batch->setImportedCount($counts['created'])->setSkippedCount($counts['ignored'] + $counts['duplicates'])->setErrorCount(0);
        $this->auditLogger->record($user, 'bank.incoming.apply', 'bank_import_batch', $batch->getPublicId(), $counts + ['source' => $source]);

        return ['batch' => $batch] + $counts;
    }

    /**
     * Operations qui peuvent etre celle de la ligne: meme montant, pas encore rapprochees, date voisine.
     *
     * @param list<BankTransaction> $existing
     *
     * @return list<BankTransaction>
     */
    private function sameAmount(array $existing, BankIncomingLine $line): array
    {
        return array_values(array_filter($existing, static function (BankTransaction $transaction) use ($line): bool {
            // La reservation d'une charge anticipee n'est pas une operation a rapprocher: la ligne est proposee au
            // rattachement.
            if ($transaction->getImportHash() !== null || $transaction->isAnticipatedReservation() || abs($transaction->getAmount() - $line->amount) >= 0.005) {
                return false;
            }

            return BankStatementMatcher::gap($line, $transaction) <= match (true) {
                !$transaction->isReal() => self::PLANNED_WINDOW_DAYS,
                $transaction->getSource() === BankTransaction::SOURCE_COURSES => self::RECEIPT_WINDOW_DAYS,
                default => self::REAL_WINDOW_DAYS,
            };
        }));
    }

    private function match(User $user, BankTransaction $transaction, BankIncomingLine $line, string $hash, \DateTime $now): void
    {
        $transaction->setImportHash($hash);
        if (!$transaction->isVerified()) {
            // La banque fait foi sur la date (et, pour un revenu recurrent, sur le montant) tant que l'operation n'a
            // pas ete verifiee manuellement.
            $amountChanged = abs($transaction->getAmount() - $line->amount) >= 0.005;
            if ($amountChanged) {
                $transaction->setSignedAmount($line->amount);
            }
            if ($amountChanged || $transaction->getDate()->format('Y-m-d') !== $line->date->format('Y-m-d') || !$transaction->isReal()) {
                $transaction->setDate($line->date)->setStatus(BankTransaction::STATUS_REAL);
                if ($transaction->isGenerated()) {
                    $transaction->markManuallyEdited();
                }
                $mirror = $transaction->getMirrorTransaction();
                if ($mirror !== null && !$mirror->isVerified()) {
                    $mirror->setDate($line->date)->setStatus(BankTransaction::STATUS_REAL);
                }
            }
            $transaction->markVerified($now);
            $this->alerts->onTransactionChanged($user, $transaction);
        }
    }
}
