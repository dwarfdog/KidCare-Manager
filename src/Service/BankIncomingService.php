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
 * Pour chaque ligne, un plan propose l'une de ces actions, que l'utilisateur confirme ou change:
 * - "duplicate": la ligne a deja ete integree, elle est ignoree;
 * - "match": une operation deja connue (saisie, recurrence, echeance de pret) lui correspond: elle est
 *   rapprochee, passee en "reelle" a la date de la banque si elle etait prevue, et verifiee;
 * - "create": une nouvelle operation est creee, verifiee d'office puisqu'elle vient de la banque;
 * - "ignore": rien n'est fait (cas par defaut d'une ligne anterieure au solde initial du compte).
 */
final class BankIncomingService
{
    public const ACTION_DUPLICATE = 'duplicate';
    public const ACTION_MATCH = 'match';
    public const ACTION_CREATE = 'create';
    public const ACTION_IGNORE = 'ignore';

    /** Ecart de date tolere entre la banque et une operation realisee, puis une operation prevue. */
    private const REAL_WINDOW_DAYS = 4;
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
    ) {
    }

    /**
     * @param list<BankIncomingLine> $lines
     *
     * Une ligne a creer peut aussi recevoir une proposition de rattachement a une charge anticipee (meme categorie ou
     * libelle proche, une seule ligne par charge et par periode): elle n'est appliquee que si l'aperçu est valide avec
     * la case cochee.
     *
     * @return list<array{index: int, line: BankIncomingLine, hash: string, action: string, candidate: ?BankTransaction, category: ?BankCategory, note: ?string, anticipated: ?array{charge: \App\Entity\BankAnticipatedCharge, label: string, period: array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}, checked: bool}}>
     */
    public function plan(User $user, BankAccount $account, array $lines): array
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
        $incomes = [];
        $withCharges = $account->getType() === BankAccount::TYPE_CURRENT && $this->anticipatedReader->hasActive($user);
        $suggestionCache = [];
        foreach ($lines as $index => $line) {
            // Deux lignes identiques dans un meme releve sont deux operations distinctes: leur rang les distingue.
            $base = $line->externalId !== null ? 'ext|' . $line->externalId : $line->date->format('Y-m-d') . '|' . number_format($line->amount, 2, '.', '') . '|' . BankTransactionFinder::normalize($line->label);
            $rank = $seen[$base] = ($seen[$base] ?? 0) + 1;
            $hash = hash('sha256', $account->getPublicId() . '|' . $base . ($line->externalId !== null ? '' : '|' . $rank));
            $row = ['index' => $index, 'line' => $line, 'hash' => $hash, 'action' => self::ACTION_CREATE, 'candidate' => null, 'category' => null, 'note' => null, 'anticipated' => null];

            if ($this->transactionRepository->findOneByImportHash($user, $account, $hash) !== null) {
                $plan[] = ['action' => self::ACTION_DUPLICATE, 'note' => 'Déjà intégrée lors d\'un import précédent.'] + $row;
                continue;
            }
            if ($line->date > $today) {
                $plan[] = ['action' => self::ACTION_IGNORE, 'note' => 'Datée dans le futur : elle sera reprise quand elle sera passée.'] + $row;
                continue;
            }
            $candidate = $this->candidate($existing, $line, $taken);
            if ($candidate !== null) {
                $taken[spl_object_id($candidate)] = true;
                $plan[] = ['action' => self::ACTION_MATCH, 'candidate' => $candidate] + $row;
                continue;
            }
            if ($line->amount > 0) {
                $incomes[count($plan)] = $line;
            }
            $row['category'] = $this->assistant->suggestCategory($user, $line->label, $line->amount > 0);
            if ($line->date < $start) {
                $row['action'] = self::ACTION_IGNORE;
                $row['note'] = sprintf('Antérieure au solde initial du compte (%s) : la créer fausserait le solde.', $start->format('d/m/Y'));
            } elseif ($withCharges && $line->amount < 0) {
                $pending[count($plan)] = $this->anticipatedReader->suggestions($user, $line->label, $row['category'], $line->date, $account, null, $suggestionCache);
            }
            $plan[] = $row;
        }

        // Ensuite seulement (le montant exact passe d'abord, sur tout le releve), une entree se rapproche de l'occurrence
        // d'un revenu recurrent la plus proche, quel que soit son montant: la banque donne
        // alors le montant et la date, et le salaire verse plus tot ou d'un autre montant ne cree pas de doublon.
        foreach ($incomes as $position => $line) {
            $occurrence = $this->occurrences->closest($existing, $account, $line->date, false, $taken);
            if ($occurrence !== null) {
                $taken[spl_object_id($occurrence)] = true;
                $plan[$position] = ['action' => self::ACTION_MATCH, 'candidate' => $occurrence, 'category' => null, 'note' => null] + $plan[$position];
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

        return $plan;
    }

    /**
     * Applique le plan avec les choix de l'utilisateur.
     *
     * @param list<BankIncomingLine>                                  $lines
     * @param array<int, array{action?: string, category?: ?BankCategory, anticipated?: bool}> $choices rang de la ligne => choix ("anticipated": case cochee)
     *
     * @return array{batch: BankImportBatch, created: int, matched: int, ignored: int, duplicates: int, anticipated: int}
     */
    public function apply(User $user, BankAccount $account, array $lines, array $choices, string $origin, string $source = BankTransaction::SOURCE_IMPORT): array
    {
        $batch = (new BankImportBatch())->setUser($user)->setAccount($account)->setOriginalFilename(mb_substr($origin, 0, 255));
        $this->entityManager->persist($batch);
        $counts = ['created' => 0, 'matched' => 0, 'ignored' => 0, 'duplicates' => 0];
        $now = new \DateTime();
        $attach = [];
        foreach ($this->plan($user, $account, $lines) as $row) {
            $choice = $choices[$row['index']] ?? [];
            $action = $row['action'];
            if ($action !== self::ACTION_DUPLICATE && isset($choice['action']) && in_array($choice['action'], [self::ACTION_CREATE, self::ACTION_MATCH, self::ACTION_IGNORE], true)) {
                // "Rapprocher" n'a de sens que si une operation candidate existe.
                $action = $choice['action'] === self::ACTION_MATCH && $row['candidate'] === null ? self::ACTION_CREATE : $choice['action'];
            }
            $line = $row['line'];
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
        // Rattachements confirmes dans l'aperçu: chaque operation remplace la reservation de sa periode. Une periode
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
     * Operation existante la plus proche de la ligne: meme montant, pas encore rapprochee, date voisine.
     *
     * @param list<BankTransaction> $existing
     * @param array<int, bool>      $taken
     */
    private function candidate(array $existing, BankIncomingLine $line, array $taken): ?BankTransaction
    {
        $best = null;
        $bestGap = null;
        foreach ($existing as $transaction) {
            // La reservation d'une charge anticipee n'est pas une operation a rapprocher: la ligne est proposee au rattachement.
            if (isset($taken[spl_object_id($transaction)]) || $transaction->getImportHash() !== null || $transaction->isAnticipatedReservation() || abs($transaction->getAmount() - $line->amount) >= 0.005) {
                continue;
            }
            $gap = abs((int) $line->date->diff(\DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0))->format('%r%a'));
            $window = $transaction->isReal() ? self::REAL_WINDOW_DAYS : self::PLANNED_WINDOW_DAYS;
            if ($gap <= $window && ($bestGap === null || $gap < $bestGap)) {
                $best = $transaction;
                $bestGap = $gap;
            }
        }

        return $best;
    }

    private function match(User $user, BankTransaction $transaction, BankIncomingLine $line, string $hash, \DateTime $now): void
    {
        $transaction->setImportHash($hash);
        if (!$transaction->isVerified()) {
            // La banque fait foi sur la date (et, pour un revenu recurrent, sur le montant) tant que l'operation n'a pas
            // ete verifiee a la main.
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
