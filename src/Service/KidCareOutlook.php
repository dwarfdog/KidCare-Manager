<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\MonthlyPayment;
use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyRepository;

/**
 * Ce qui est attendu pour chaque mois de garde: realise, encore prevu, reliquats, deja verse, reste a verser.
 * Une seule source pour le bandeau du planning, l'accueil et la tresorerie a venir de la banque.
 */
final class KidCareOutlook
{
    public function __construct(
        private readonly NannyRepository $nannies,
        private readonly NannyAssignmentRepository $assignments,
        private readonly CareRepository $cares,
        private readonly MonthlyPaymentRepository $payments,
        private readonly MonthlyPaymentAdjustmentRepository $adjustments,
        private readonly KidCarePaymentLedger $ledger,
    ) {
    }

    /**
     * Chiffres d'un mois (AAAA-MM) pour une nounou.
     *
     * - realized: gardes facturables (realisees, ou annulees mais remunerees);
     * - planned: gardes encore prevues, estimees au tarif en vigueur a leur date;
     * - adjustment: reliquats recus des mois precedents;
     * - expected: realized + planned + adjustment;
     * - remaining: expected moins ce qui est deja verse (0 quand le mois est solde).
     *
     * @return array{month: string, realized: array{count: int, hours: float, meals: int, amount: float}, planned: array{count: int, hours: float, amount: float}, adjustment: float, expected: float, paid: float, remaining: float, settled: bool, payment: ?MonthlyPayment}
     */
    public function month(User $user, Nanny $nanny, string $month): array
    {
        $first = \DateTimeImmutable::createFromFormat('!Y-m', $month);
        if ($first === false) {
            throw new \InvalidArgumentException('Mois invalide.');
        }
        $realized = ['count' => 0, 'hours' => 0.0, 'meals' => 0, 'amount' => 0.0];
        $planned = ['count' => 0, 'hours' => 0.0, 'amount' => 0.0];
        $billable = [];
        $upcoming = [];
        foreach ($this->cares->findBetween($user, $nanny, $first, $first->modify('last day of this month')) as $care) {
            if ($care->isBillable()) {
                ++$realized['count'];
                $realized['hours'] += $care->getHoursCount();
                $realized['meals'] += $care->getMealsCount();
                $billable[] = $care;
            } elseif ($care->isPlanned()) {
                ++$planned['count'];
                $planned['hours'] += $care->getHoursCount();
                $upcoming[] = $care;
            }
        }
        // Memes sommes que le paiement: additionnees exactement, arrondies une seule fois.
        $realized['amount'] = round($this->ledger->total($user, $billable), 2);
        $planned['amount'] = $upcoming === [] ? 0.0 : round($this->ledger->total($user, array_merge($billable, $upcoming), false) - $realized['amount'], 2);
        $realized['hours'] = round($realized['hours'], 2);
        $planned['hours'] = round($planned['hours'], 2);

        $payment = $this->payments->findOneFor($user, $nanny, $month);
        $adjustment = $payment?->getAdjustmentAmount() ?? 0.0;
        $paid = $payment?->getPaidAmount() ?? 0.0;
        $settled = $payment !== null && $payment->isPaid();
        $expected = round($realized['amount'] + $planned['amount'] + $adjustment, 2);

        return [
            'month' => $month,
            'realized' => $realized,
            'planned' => $planned,
            'adjustment' => $adjustment,
            'expected' => $expected,
            'paid' => $paid,
            'remaining' => $settled ? 0.0 : round($expected - $paid, 2),
            'settled' => $settled,
            'payment' => $payment,
        ];
    }

    /**
     * Ce qui reste a verser, mois par mois, pour chaque nounou rattachee: les mois non soldes, le mois en
     * cours et les mois suivants qui ont deja des gardes. Un reliquat en attente est compte sur le premier
     * mois qui suit son mois d'origine, la ou il sera reporte.
     *
     * Le paiement d'un mois est attendu le jour regle sur la fiche de la nounou, le mois suivant; une date
     * deja passee est ramenee a aujourd'hui (paiement en retard). Sans jour regle, la date est inconnue.
     *
     * @return list<array{nanny: Nanny, month: string, amount: float, date: ?\DateTimeImmutable, late: bool, account: ?BankAccount, figures: array<string, mixed>}>
     */
    public function expectedPayments(User $user, ?\DateTimeImmutable $today = null, ?\DateTimeImmutable $until = null): array
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $current = $today->format('Y-m');
        // Le paiement d'un mois tombe le mois suivant: inutile de regarder plus loin que le mois d'avant la limite.
        $lastMonth = max($current, min(($until ?? $today->modify('+2 months'))->modify('first day of last month')->format('Y-m'), $today->modify('first day of this month')->modify('+12 months')->format('Y-m')));
        $rows = [];
        foreach ($this->nannies->findAssignedToUser($user) as $nanny) {
            $assignment = $this->assignments->findActive($user, $nanny);
            $months = [];
            foreach ($this->payments->findFiltered($user, $nanny->getPublicId(), false) as $payment) {
                $months[(string) $payment->getMonth()] = true;
            }
            for ($cursor = $today->modify('first day of this month'); $cursor->format('Y-m') <= $lastMonth; $cursor = $cursor->modify('+1 month')) {
                $months[$cursor->format('Y-m')] = true;
            }
            ksort($months);
            $pending = $this->adjustments->findPending($user, $nanny->getPublicId());
            foreach (array_keys($months) as $month) {
                if ($month > $lastMonth) {
                    break;
                }
                $figures = $this->month($user, $nanny, $month);
                if ($figures['settled']) {
                    continue;
                }
                $amount = $figures['remaining'];
                foreach ($pending as $index => $adjustment) {
                    if ($adjustment->getOriginMonth() === null || $adjustment->getOriginMonth() < $month) {
                        $amount += $adjustment->getAmount();
                        $figures['adjustment'] += $adjustment->getAmount();
                        $figures['expected'] += $adjustment->getAmount();
                        unset($pending[$index]);
                    }
                }
                $amount = round($amount, 2);
                if ($amount <= 0.0) {
                    continue;
                }
                $figures['remaining'] = $amount;
                $figures['expected'] = round($figures['expected'], 2);
                $date = null;
                $late = false;
                if ($assignment?->getPaymentDay() !== null) {
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01')->modify('+1 month')->modify('+' . ($assignment->getPaymentDay() - 1) . ' days');
                    if ($date < $today) {
                        $date = $today;
                        $late = true;
                    }
                }
                $rows[] = ['nanny' => $nanny, 'month' => $month, 'amount' => $amount, 'date' => $date, 'late' => $late, 'account' => $assignment?->getPaymentAccount(), 'figures' => $figures];
            }
        }

        return $rows;
    }

    /**
     * Bloc de l'accueil: par nounou, le mois en cours et les mois termines qui restent a solder.
     *
     * @return list<array{nanny: Nanny, current: array<string, mixed>, overdue: list<array<string, mixed>>, overdueAmount: float}>
     */
    public function home(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $current = $today->format('Y-m');
        $blocks = [];
        foreach ($this->nannies->findAssignedToUser($user) as $nanny) {
            $blocks[$nanny->getPublicId()] = ['nanny' => $nanny, 'current' => $this->month($user, $nanny, $current), 'overdue' => [], 'overdueAmount' => 0.0];
        }
        foreach ($this->expectedPayments($user, $today, $today) as $row) {
            if ($row['month'] < $current) {
                $blocks[$row['nanny']->getPublicId()]['overdue'][] = $row;
                $blocks[$row['nanny']->getPublicId()]['overdueAmount'] = round($blocks[$row['nanny']->getPublicId()]['overdueAmount'] + $row['amount'], 2);
            }
        }

        return array_values($blocks);
    }
}
