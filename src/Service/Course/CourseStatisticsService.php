<?php

namespace App\Service\Course;

use App\Entity\User;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use App\Service\BankPayPeriods;

/**
 * Resume des Courses pour le tableau de bord principal (App\Service\HomeDashboardService) et l'ecran « Dépenses » du
 * module (l'accueil du module est « Mes courses »).
 *
 * Agregation en PHP sur les tickets confirmes de la periode courante, comme
 * App\Service\BankStatisticsService::dashboard().
 *
 * La periode est la periode de paie de la Banque (App\Service\BankPayPeriods, du salaire a la veille du suivant) plutot
 * que le mois civil, pour porter sur les memes jours que les chiffres de la Banque. Repli sur le mois civil sans
 * salaire ni revenu mensuel. Le « Budget courses » (CourseBudgetStatus) lit la meme source: les deux chiffres portent
 * toujours sur les memes jours, periodes passees comprises.
 */
final class CourseStatisticsService
{
    public function __construct(
        private readonly CourseReceiptRepository $receiptRepository,
        private readonly BankEncryptionService $encryption,
        private readonly BankPayPeriods $periods,
        private readonly CourseReceiptPaymentRepository $paymentRepository,
        private readonly CourseReceiptLineRepository $lineRepository,
    ) {
    }

    /** @param ?string $key periode passee a montrer (AAAA-MM, cle de BankPayPeriods); null: celle en cours */
    public function dashboard(User $user, ?string $key = null): array
    {
        $now = $this->periods->forDate($user, new \DateTimeImmutable('today'));
        $period = $key === null || $key >= $now['key'] ? $now : $this->periods->forKey($user, $key);
        $current = $period['key'] === $now['key'];
        [$periodStart, $periodEnd] = [$period['start'], $period['end']];
        $periodLabel = $current && !$this->periods->followsSalary($user)
            ? 'Ce mois-ci'
            : sprintf('Période du %s au %s', $periodStart->format($current ? 'd/m' : 'd/m/Y'), $periodEnd->format($current ? 'd/m' : 'd/m/Y'));
        $first = $this->receiptRepository->firstConfirmedDate($user);

        $periodReceipts = $this->receiptRepository->findConfirmedForUserPeriod($user, $periodStart, $periodEnd);

        $periodSpend = 0.0;
        $byStore = [];
        foreach ($periodReceipts as $receipt) {
            $periodSpend += $receipt->getTotalAmount();
            $store = $receipt->getStore();
            $storeName = $store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : 'Magasin inconnu';
            $byStore[$storeName] = ($byStore[$storeName] ?? 0.0) + $receipt->getTotalAmount();
        }
        arsort($byStore);

        $pendingReceipts = $this->receiptRepository->findPendingReviewForUser($user);

        return [
            'periodSpend' => round($periodSpend, 2),
            // Les consignes payees, comprises dans cette depense. Une consigne rendue (montant negatif) ne s'en
            // retranche pas.
            'periodDeposits' => $this->lineRepository->sumPaidDeposits($user, $periodReceipts),
            // La part de cette depense qu'aucune operation de la Banque ne porte: elle explique l'ecart avec le
            // total « Courses » de la Banque, qui n'additionne que des operations.
            'periodOutsideBank' => $this->paymentRepository->sumOutsideBank($user, $periodReceipts),
            'periodReceiptCount' => count($periodReceipts),
            'periodLabel' => $periodLabel,
            'periodKey' => $period['key'],
            'periodCurrent' => $current,
            // Periodes voisines: rien avant le premier ticket confirme, rien apres la periode en cours.
            'previousKey' => $first !== null && $first < $periodStart ? BankPayPeriods::shift($period['key'], -1) : null,
            'nextKey' => $current ? null : BankPayPeriods::shift($period['key'], 1),
            'pendingReviewCount' => count($pendingReceipts),
            'storeBreakdown' => array_map(static fn ($name, $amount) => ['store' => $name, 'amount' => round($amount, 2)], array_keys($byStore), array_values($byStore)),
            'recentReceipts' => $this->receiptRepository->findConfirmedForUser($user, 5),
        ];
    }

    /**
     * Les tickets confirmes ranges par periode de paie, pour la liste des tickets: les memes periodes, les memes
     * tickets et la meme somme (total de chaque ticket, hors Banque compris) que la « Dépense de la période » de
     * dashboard().
     *
     * @param iterable<\App\Entity\CourseReceipt> $receipts tous les tickets confirmes du compte
     *
     * @return array{of: array<string, string>, list: array<string, array{label: string, count: int, total: float}>} of: identifiant public d'un ticket => cle de sa periode
     */
    public function receiptPeriods(User $user, iterable $receipts): array
    {
        $word = $this->periods->followsSalary($user) ? 'Paie du' : 'Du';
        $of = [];
        $list = [];
        $period = null;
        foreach ($receipts as $receipt) {
            $date = $receipt->getPurchaseDate();
            if ($date !== null && ($period === null || $date->format('Y-m-d') < $period['start']->format('Y-m-d') || $date->format('Y-m-d') > $period['end']->format('Y-m-d'))) {
                $period = $this->periods->forDate($user, $date);
            }
            $key = $date !== null && $period !== null ? $period['key'] : 'sans-date';
            $list[$key] ??= ['label' => $date !== null && $period !== null ? sprintf('%s %s au %s', $word, $period['start']->format($period['start']->format('Y') === $period['end']->format('Y') ? 'd/m' : 'd/m/Y'), $period['end']->format('d/m/Y')) : 'Sans date', 'count' => 0, 'total' => 0.0];
            ++$list[$key]['count'];
            $list[$key]['total'] = round($list[$key]['total'] + $receipt->getTotalAmount(), 2);
            $of[$receipt->getPublicId()] = $key;
        }

        return ['of' => $of, 'list' => $list];
    }

    public function followsSalary(User $user): bool
    {
        return $this->periods->followsSalary($user);
    }
}
