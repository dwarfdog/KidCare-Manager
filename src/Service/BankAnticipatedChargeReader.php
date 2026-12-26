<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAnticipatedChargeRepository;
use App\Repository\BankAnticipatedSkipRepository;
use App\Repository\BankTransactionRepository;

/**
 * Lecture des charges anticipees: periodes concernees, etat de chaque periode, suggestions de rattachement, et
 * montants repris par le reste a vivre, les previsions, les graphiques « Évolution » et la capacite d'emprunt.
 *
 * Regles: une charge par periode de paie (BankPayPeriods), reservee par une
 * operation prevue datee de la veille du salaire; « N'aura pas lieu » ecarte une periode (en cours ou a venir); une
 * seule depense rattachee par periode, sur n'importe quel compte courant; une annuelle compte en entier dans la
 * periode du mois choisi (un douzieme par mois dans les tuiles de capacite).
 */
final class BankAnticipatedChargeReader
{
    public const REASON_CATEGORY = 'même catégorie';
    public const REASON_LABEL = 'libellé proche';

    /** Nombre de periodes a venir, en plus de la periode en cours, ou une reservation est enregistree. */
    public const FUTURE_PERIODS = 3;

    public const MONTHS = [1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin', 7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre'];

    public function __construct(
        private readonly BankAnticipatedChargeRepository $chargeRepository,
        private readonly BankAnticipatedSkipRepository $skipRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankPayPeriods $periods,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    public function label(BankAnticipatedCharge $charge): string
    {
        return $this->encryption->decrypt($charge->getEncryptedLabel());
    }

    /** « Mensuelle » ou « Annuelle, en mars ». */
    public function frequencyLabel(BankAnticipatedCharge $charge): string
    {
        return $charge->isYearly() ? 'Annuelle, en ' . (self::MONTHS[(int) $charge->getMonth()] ?? '?') : 'Mensuelle';
    }

    /** @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} */
    public function period(User $user, string $key): array
    {
        return $this->periods->forKey($user, $key);
    }

    /** @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} */
    public function periodOf(User $user, \DateTimeInterface $date): array
    {
        return $this->periods->forDate($user, $date);
    }

    /** @return list<array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}> periode en cours puis les suivantes */
    public function horizon(User $user, \DateTimeImmutable $today): array
    {
        $current = $this->periods->forDate($user, $today)['key'];

        return $this->periods->between($user, $current, BankPayPeriods::shift($current, self::FUTURE_PERIODS));
    }

    public function hasActive(User $user): bool
    {
        return $this->chargeRepository->count(['user' => $user, 'isActive' => true]) > 0;
    }

    public function followsSalary(User $user): bool
    {
        return $this->periods->followsSalary($user);
    }

    /**
     * Vrai quand la charge est attendue dans cette periode. Annuelle: seulement la periode du mois choisi. Dates de
     * debut et de fin: la periode doit les chevaucher.
     *
     * @param array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} $period
     */
    public function applies(BankAnticipatedCharge $charge, array $period): bool
    {
        if ($charge->isYearly() && (int) substr($period['key'], 5, 2) !== $charge->getMonth()) {
            return false;
        }
        if ($period['end']->format('Y-m-d') < $charge->getStartDate()->format('Y-m-d')) {
            return false;
        }

        return $charge->getEndDate() === null || $period['start']->format('Y-m-d') <= $charge->getEndDate()->format('Y-m-d');
    }

    /**
     * Operations liees, rangees par charge puis par periode: reservations d'un cote, depenses rattachees de l'autre.
     *
     * @return array<int, array<string, array{reservations: list<BankTransaction>, expenses: list<BankTransaction>}>>
     */
    public function linkedByCharge(User $user, ?string $from = null, ?string $to = null): array
    {
        $linked = [];
        foreach ($this->transactionRepository->findAnticipatedLinked($user, $from, $to) as $transaction) {
            $chargeId = (int) $transaction->getAnticipatedCharge()?->getId();
            $period = (string) $transaction->getAnticipatedPeriod();
            $linked[$chargeId][$period] ??= ['reservations' => [], 'expenses' => []];
            $linked[$chargeId][$period][$transaction->isAnticipatedReservation() ? 'reservations' : 'expenses'][] = $transaction;
        }

        return $linked;
    }

    /** @return array<int, array<string, true>> */
    public function skippedByCharge(User $user): array
    {
        return $this->skipRepository->periodsByCharge($user);
    }

    /**
     * Page « Charges anticipées »: chaque charge active et l'etat de la periode en cours et des suivantes.
     *
     * @return array{periods: list<array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}>, rows: list<array<string, mixed>>, totals: array{reserved: float, attached: float, monthly: float}, follows_salary: bool, period_basis: string}
     */
    public function overview(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $periods = $this->horizon($user, $today);
        $linked = $this->linkedByCharge($user, $periods[0]['key'], $periods[count($periods) - 1]['key']);
        $skipped = $this->skippedByCharge($user);
        $rows = [];
        $totals = ['reserved' => 0.0, 'attached' => 0.0, 'monthly' => 0.0];
        foreach ($this->chargeRepository->findActiveForUser($user) as $charge) {
            $chargeId = (int) $charge->getId();
            $cells = [];
            foreach ($periods as $index => $period) {
                $entry = $linked[$chargeId][$period['key']] ?? ['reservations' => [], 'expenses' => []];
                if ($entry['expenses'] !== []) {
                    $state = 'attached';
                } elseif (!$this->applies($charge, $period)) {
                    $state = 'none';
                } elseif (isset($skipped[$chargeId][$period['key']])) {
                    $state = 'skipped';
                } else {
                    $state = 'reserved';
                }
                $cells[] = [
                    'period' => $period,
                    'state' => $state,
                    'expense' => $entry['expenses'][0] ?? null,
                    'reservation' => $entry['reservations'][0] ?? null,
                ];
                if ($index === 0) {
                    if ($state === 'attached') {
                        $totals['attached'] += abs($entry['expenses'][0]->getAmount());
                    } elseif ($state === 'reserved') {
                        $totals['reserved'] += $entry['reservations'] !== [] ? abs($entry['reservations'][0]->getAmount()) : $charge->getAmount();
                    }
                }
            }
            // Meme regle que la capacite d'emprunt (monthlyEquivalent): une charge dont la date de fin est passee ne
            // compte plus.
            if ($charge->getEndDate() === null || $charge->getEndDate()->format('Y-m-d') >= $today->format('Y-m-d')) {
                $totals['monthly'] += $charge->isYearly() ? $charge->getAmount() / 12 : $charge->getAmount();
            }
            $rows[] = ['charge' => $charge, 'label' => $this->label($charge), 'frequency_label' => $this->frequencyLabel($charge), 'cells' => $cells];
        }
        usort($rows, static fn (array $left, array $right): int => strnatcasecmp($left['label'], $right['label']));

        return [
            'periods' => $periods,
            'rows' => $rows,
            'totals' => array_map(static fn (float $value): float => round($value, 2), $totals),
            'follows_salary' => $this->periods->followsSalary($user),
            'period_basis' => $this->periods->basis($user),
        ];
    }

    /**
     * Charges auxquelles une depense pourrait etre rattachee: meme categorie ou libelle proche, charge attendue dans la
     * periode de la depense et sans depense deja rattachee. Le rattachement demande toujours une confirmation.
     *
     * @param array<string, mixed>|null $cache rempli au premier appel et reutilise ensuite (apercu d'un import)
     *
     * @return list<array{charge: BankAnticipatedCharge, label: string, period: array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}, reasons: list<string>}>
     */
    public function suggestions(User $user, string $label, ?BankCategory $category, \DateTimeInterface $date, ?BankAccount $account, ?BankTransaction $exclude = null, ?array &$cache = null): array
    {
        if ($account !== null && $account->getType() !== BankAccount::TYPE_CURRENT) {
            return [];
        }
        // $cache: passe par l'apercu d'un import, pour ne lire les charges, leurs libelles et chaque periode qu'une
        // fois.
        $cache ??= [];
        $period = $this->periods->forDate($user, $date);
        $linked = $cache['linked'][$period['key']] ??= $this->linkedByCharge($user, $period['key'], $period['key']);
        $cache['charges'] ??= array_map(
            fn (BankAnticipatedCharge $charge): array => ['charge' => $charge, 'label' => $this->label($charge)],
            $this->chargeRepository->findActiveForUser($user),
        );
        $suggestions = [];
        foreach ($cache['charges'] as ['charge' => $charge, 'label' => $chargeLabel]) {
            if (!$this->applies($charge, $period) || $this->attachedExpense($linked, $charge, $period['key'], $exclude) !== null) {
                continue;
            }
            $reasons = [];
            if ($category !== null && $charge->getCategory() !== null && $charge->getCategory()->getId() === $category->getId()) {
                $reasons[] = self::REASON_CATEGORY;
            }
            if (self::labelsClose($chargeLabel, $label)) {
                $reasons[] = self::REASON_LABEL;
            }
            if ($reasons !== []) {
                $suggestions[] = ['charge' => $charge, 'label' => $chargeLabel, 'period' => $period, 'reasons' => $reasons];
            }
        }

        return $suggestions;
    }

    /**
     * Depense deja rattachee a la charge pour cette periode (hors $exclude), ou null.
     *
     * @param array<int, array<string, array{reservations: list<BankTransaction>, expenses: list<BankTransaction>}>> $linked
     */
    public function attachedExpense(array $linked, BankAnticipatedCharge $charge, string $period, ?BankTransaction $exclude = null): ?BankTransaction
    {
        foreach ($linked[(int) $charge->getId()][$period]['expenses'] ?? [] as $transaction) {
            if ($exclude === null || $transaction !== $exclude) {
                return $transaction;
            }
        }

        return null;
    }

    /**
     * Montant des charges anticipees par mois du graphique « Évolution » (comptes donnes), compte dans le mois de la
     * periode (mois ou elle se termine). Mois passes: depenses rattachees reelles. Mois en cours: rattachees et
     * reservations. Mois a venir: l'operation liee si elle existe, sinon le montant de la charge si elle est attendue
     * et pas ecartee.
     *
     * @param list<string> $months     mois AAAA-MM du graphique
     * @param list<int>    $accountIds comptes courants
     *
     * @return array<string, float> mois => montant positif
     */
    public function monthlyAmounts(User $user, array $months, string $currentKey, array $accountIds): array
    {
        $amounts = array_fill_keys($months, 0.0);
        if ($months === [] || $accountIds === []) {
            return $amounts;
        }
        $covered = [];
        foreach ($this->transactionRepository->findAnticipatedLinked($user, $months[0], $months[count($months) - 1]) as $transaction) {
            $key = (string) $transaction->getAnticipatedPeriod();
            if (!isset($amounts[$key]) || !in_array((int) $transaction->getAccount()?->getId(), $accountIds, true) || $transaction->isTransfer()) {
                continue;
            }
            if ($key < $currentKey && !$transaction->isReal()) {
                continue;
            }
            $amounts[$key] += -$transaction->getAmount();
            $covered[(int) $transaction->getAnticipatedCharge()?->getId()][$key] = true;
        }

        $skipped = $this->skippedByCharge($user);
        $future = array_values(array_filter($months, static fn (string $key): bool => $key > $currentKey));
        if ($future !== []) {
            $periods = [];
            foreach ($this->chargeRepository->findActiveForUser($user) as $charge) {
                if (!in_array((int) $charge->getAccount()?->getId(), $accountIds, true)) {
                    continue;
                }
                $chargeId = (int) $charge->getId();
                foreach ($future as $key) {
                    if (isset($covered[$chargeId][$key]) || isset($skipped[$chargeId][$key])) {
                        continue;
                    }
                    $periods[$key] ??= $this->periods->forKey($user, $key);
                    if ($this->applies($charge, $periods[$key])) {
                        $amounts[$key] += $charge->getAmount();
                    }
                }
            }
        }

        return array_map(static fn (float $value): float => round($value, 2), $amounts);
    }

    /**
     * Montant mensuel des charges anticipees pas encore terminees, sur les comptes donnes: une annuelle compte pour un
     * douzieme (tuiles de capacite d'emprunt et de la page Prets).
     *
     * @param list<int> $accountIds
     */
    public function monthlyEquivalent(User $user, array $accountIds, \DateTimeImmutable $today): float
    {
        $total = 0.0;
        foreach ($this->chargeRepository->findActiveForUser($user) as $charge) {
            if (!in_array((int) $charge->getAccount()?->getId(), $accountIds, true)) {
                continue;
            }
            if ($charge->getEndDate() !== null && $charge->getEndDate()->format('Y-m-d') < $today->format('Y-m-d')) {
                continue;
            }
            $total += $charge->isYearly() ? $charge->getAmount() / 12 : $charge->getAmount();
        }

        return round($total, 2);
    }

    /**
     * Reservations encore en attente dont la date est passee ou aujourd'hui (dernier jour de la periode, ou date
     * avancee manuellement): elles comptent toujours, par compte.
     *
     * @return list<BankTransaction>
     */
    public function pendingReservations(User $user, \DateTimeImmutable $today): array
    {
        return array_values(array_filter(
            $this->transactionRepository->findAnticipatedReservations($user),
            static fn (BankTransaction $transaction): bool => $transaction->getDate()->format('Y-m-d') <= $today->format('Y-m-d')
                && !$transaction->getAccount()?->isArchived(),
        ));
    }

    /**
     * Reservations des periodes au-dela de celles deja enregistrees, pour les previsions: une par periode attendue,
     * datee de la veille du salaire, entre deux dates incluses.
     *
     * @param array<int, true> $accountIds comptes pris en compte
     *
     * @return list<array{date: \DateTimeImmutable, charge: BankAnticipatedCharge, label: string, amount: float}>
     */
    public function projected(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, array $accountIds): array
    {
        if ($from > $to) {
            return [];
        }
        $charges = array_values(array_filter(
            $this->chargeRepository->findActiveForUser($user),
            static fn (BankAnticipatedCharge $charge): bool => isset($accountIds[(int) $charge->getAccount()?->getId()]) && !$charge->getAccount()?->isArchived(),
        ));
        if ($charges === []) {
            return [];
        }
        $first = $this->periods->forDate($user, $from)['key'];
        $last = $this->periods->forDate($user, $to)['key'];
        $linked = $this->linkedByCharge($user, $first, $last);
        $skipped = $this->skippedByCharge($user);
        $events = [];
        foreach ($this->periods->between($user, $first, $last) as $period) {
            if ($period['end'] < $from || $period['end'] > $to) {
                continue;
            }
            foreach ($charges as $charge) {
                $chargeId = (int) $charge->getId();
                if (isset($linked[$chargeId][$period['key']]) || isset($skipped[$chargeId][$period['key']]) || !$this->applies($charge, $period)) {
                    continue;
                }
                $events[] = ['date' => $period['end'], 'charge' => $charge, 'label' => $this->label($charge), 'amount' => -$charge->getAmount()];
            }
        }

        return $events;
    }

    /**
     * Libelles proches: un mot d'au moins trois lettres en commun, ou deux mots d'au moins quatre lettres qui
     * commencent pareil sur cinq lettres (ou sur toute la longueur du plus court): « Coiffeur » et
     * « COIFFURE DU CENTRE ».
     */
    public static function labelsClose(string $chargeLabel, string $label): bool
    {
        $words = static function (string $text): array {
            $parts = preg_split('/[^\p{L}\p{N}]+/u', BankTransactionFinder::normalize($text)) ?: [];

            return array_values(array_filter($parts, static fn (string $word): bool => mb_strlen($word) >= 3 && preg_match('/\p{L}/u', $word) === 1));
        };
        $left = $words($chargeLabel);
        $right = $words($label);
        foreach ($left as $a) {
            foreach ($right as $b) {
                if ($a === $b) {
                    return true;
                }
                $shortest = min(mb_strlen($a), mb_strlen($b));
                if ($shortest >= 4) {
                    $needed = min(5, $shortest);
                    if (mb_substr($a, 0, $needed) === mb_substr($b, 0, $needed)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
