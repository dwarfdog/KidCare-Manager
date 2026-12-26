<?php

namespace App\Service;

use App\Entity\BankAsset;
use App\Entity\BankAssetValuation;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankAssetRepository;
use App\Repository\BankAssetValuationRepository;
use App\Repository\BankReportingRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Patrimoine net: comptes et biens saisis, moins prets et dettes saisies.
 */
final class BankNetWorthService
{
    private const HISTORY_MONTHS = 24;

    public function __construct(
        private readonly BankAccountRepository $accounts,
        private readonly BankAssetRepository $assets,
        private readonly BankAssetValuationRepository $valuations,
        private readonly BankReportingRepository $reporting,
        private readonly BankLoanCalculator $loanCalculator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array{accountAssets: float, manualAssets: float, bankDebts: float, loanDebts: float, manualDebts: float, net: float} */
    public function snapshot(User $user): array
    {
        $sums = $this->reporting->realSumsByAccount($user);
        $accountAssets = 0.0;
        $overdrafts = 0.0;
        foreach ($this->accounts->findActiveForUser($user) as $account) {
            if ($account->isLoan()) {
                continue;
            }
            $balance = $account->getInitialBalance() + ($sums[(int) $account->getId()] ?? 0.0);
            if ($balance >= 0) {
                $accountAssets += $balance;
            } else {
                $overdrafts += abs($balance);
            }
        }
        $loanDebts = (float) $this->loanCalculator->overview($user)['totals']['remaining'];

        $manualAssets = 0.0;
        $manualDebts = 0.0;
        foreach ($this->assets->findActiveForUser($user) as $asset) {
            if ($asset->getType() === BankAsset::TYPE_DEBT) {
                $manualDebts += $asset->getCurrentValue();
            } else {
                $manualAssets += $asset->getCurrentValue();
            }
        }

        return [
            'accountAssets' => round($accountAssets, 2),
            'manualAssets' => round($manualAssets, 2),
            'bankDebts' => round($overdrafts + $loanDebts, 2),
            'loanDebts' => round($loanDebts, 2),
            'manualDebts' => round($manualDebts, 2),
            'net' => round($accountAssets + $manualAssets - $overdrafts - $loanDebts - $manualDebts, 2),
        ];
    }

    public function record(BankAsset $asset, float $value, \DateTimeInterface $date): void
    {
        $latest = null;
        foreach ($asset->getId() !== null ? $this->valuations->findForAsset($asset) : [] as $valuation) {
            if ($latest === null || $valuation->getValuedAt() > $latest) {
                $latest = $valuation->getValuedAt();
            }
        }
        // La valeur courante est celle de l'estimation la plus recente, pas de la derniere saisie.
        if ($latest === null || $date >= $latest) {
            $asset->setCurrentValue($value);
        }
        $this->entityManager->persist((new BankAssetValuation())->setAsset($asset)->setValue($value)->setValuedAt($date));
    }

    /**
     * Patrimoine net en fin de mois sur les 24 derniers mois.
     *
     * Chaque bien garde sa derniere valeur connue tant qu'aucune nouvelle estimation n'est saisie.
     * Les comptes suivent leurs operations realisees. Le capital des prets est celui d'aujourd'hui,
     * augmente des echeances realisees depuis (approximation, sans les interets).
     *
     * @param BankAsset[] $assets
     *
     * @return array{labels: list<string>, values: list<float>}
     */
    public function history(User $user, array $assets): array
    {
        $today = new \DateTimeImmutable('today');
        $firstMonth = $today->modify('first day of this month')->modify('-' . (self::HISTORY_MONTHS - 1) . ' months');
        $firstData = $this->reporting->firstRealMonth($user);
        if ($firstData !== null && $firstData > $firstMonth->format('Y-m')) {
            $firstMonth = new \DateTimeImmutable($firstData . '-01');
        }

        $months = [];
        for ($month = $firstMonth; $month <= $today; $month = $month->modify('+1 month')) {
            $months[] = $month->format('Y-m');
        }
        if ($months === []) {
            return ['labels' => [], 'values' => []];
        }

        // Comptes: solde d'aujourd'hui, puis soldes anterieurs obtenus en retirant les mouvements de chaque mois.
        $sums = $this->reporting->realSumsByAccount($user);
        $monthlyNet = $this->reporting->monthlyNetByAccount($user, $firstMonth, $today);
        $accountsNow = 0.0;
        $netByMonth = array_fill_keys($months, 0.0);
        foreach ($this->accounts->findActiveForUser($user) as $account) {
            if ($account->isLoan()) {
                continue;
            }
            $accountsNow += $account->getInitialBalance() + ($sums[(int) $account->getId()] ?? 0.0);
            foreach ($monthlyNet[(int) $account->getId()] ?? [] as $month => $net) {
                if (isset($netByMonth[$month])) {
                    $netByMonth[$month] += $net;
                }
            }
        }

        // Prets: capital d'aujourd'hui, augmente des echeances realisees apres chaque fin de mois.
        $loans = $this->loanCalculator->overview($user);
        $loansNow = (float) $loans['totals']['remaining'];
        $paidByMonth = array_fill_keys($months, 0.0);
        foreach ($loans[BankLoanCalculator::STATUS_ACTIVE] as $loan) {
            foreach ($loan['realized'] as $installment) {
                $month = $installment->getDate()->format('Y-m');
                if (isset($paidByMonth[$month])) {
                    $paidByMonth[$month] += $installment->getAbsoluteAmount();
                }
            }
        }

        // Biens et dettes saisis: derniere valeur connue a chaque fin de mois.
        $assetSeries = [];
        foreach ($assets as $asset) {
            $points = [];
            foreach ($this->valuations->findForAsset($asset) as $valuation) {
                $points[$valuation->getValuedAt()->format('Y-m-d')] = $valuation->getValue();
            }
            ksort($points);
            $assetSeries[] = ['sign' => $asset->getType() === BankAsset::TYPE_DEBT ? -1 : 1, 'points' => $points];
        }

        $values = [];
        $accountsBalance = $accountsNow;
        $loansRemaining = $loansNow;
        foreach (array_reverse($months) as $month) {
            $monthEnd = (new \DateTimeImmutable($month . '-01'))->modify('last day of this month')->format('Y-m-d');
            $assetsValue = 0.0;
            foreach ($assetSeries as $serie) {
                $known = null;
                foreach ($serie['points'] as $date => $value) {
                    if ($date > $monthEnd) {
                        break;
                    }
                    $known = $value;
                }
                $assetsValue += $serie['sign'] * ($known ?? 0.0);
            }
            $values[$month] = round($accountsBalance + $assetsValue - $loansRemaining, 2);
            // Passage au mois precedent: les mouvements du mois courant sont retires.
            $accountsBalance -= $netByMonth[$month];
            $loansRemaining += $paidByMonth[$month];
        }
        ksort($values);

        return ['labels' => array_keys($values), 'values' => array_values($values)];
    }
}
