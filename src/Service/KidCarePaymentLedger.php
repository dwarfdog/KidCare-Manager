<?php

namespace App\Service;

use App\Entity\Care;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Repository\MonthlyPaymentInstallmentRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyRateRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Comptes d'une nounou, mois par mois: ce qui est du, ce qui est verse, et ce qui est reporte.
 *
 * Du d'un mois = gardes facturables (recalculees a tout moment, meme une fois le mois solde)
 *              + reliquats recus des mois precedents.
 * Regle tenue pour chaque mois solde: du - verse - reporte vers la suite = 0.
 * Tout ecart (versement arrondi, garde corrigee apres coup) devient donc un reliquat porte par le
 * prochain mois non solde; faute d'un tel mois, il reste "en attente" jusqu'a ce qu'il en existe un.
 * Ainsi les versements finissent toujours par correspondre au travail realise.
 */
final class KidCarePaymentLedger
{
    public function __construct(
        private readonly CareRepository $careRepository,
        private readonly MonthlyPaymentRepository $paymentRepository,
        private readonly NannyRateRepository $rateRepository,
        private readonly MonthlyPaymentInstallmentRepository $installmentRepository,
        private readonly MonthlyPaymentAdjustmentRepository $adjustmentRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Recalcule les gardes d'un mois puis remet les comptes de la nounou d'aplomb.
     * Retourne le paiement du mois, ou null s'il n'a plus lieu d'etre (aucune garde, rien de verse ni de recu).
     */
    public function refreshMonth(User $user, ?Nanny $nanny, string $month, ?string $nannySnapshotKey = null, string $kindForNew = MonthlyPaymentAdjustment::KIND_CARE_CHANGE): ?MonthlyPayment
    {
        $this->entityManager->flush();
        $payment = $this->paymentRepository->findOneFor($user, $nanny, $month, $nannySnapshotKey);
        $key = $payment?->getNannySnapshotKey() ?? $nannySnapshotKey ?? $nanny?->getPublicId();
        $cares = $this->careRepository->findForPayment($user, $nanny, $month, $key);

        if ($payment === null && $cares === []) {
            if ($key !== null) {
                $this->sync($user, $key, $kindForNew);
            }

            return null;
        }
        if ($payment === null) {
            $payment = (new MonthlyPayment())->setUser($user);
            $payment->setNanny($nanny);
            $payment->setNannyDisplayName($nanny?->getFullName() ?? $cares[0]->getNannyDisplayName());
            $payment->setNannySnapshotKey($nanny?->getPublicId() ?? $cares[0]->getNannySnapshotKey());
            $payment->setMonth($month);
            $this->entityManager->persist($payment);
            $key = $payment->getNannySnapshotKey();
        }

        $hours = 0.0;
        $meals = 0;
        // Sommes exactes, en dix-millieme d'euro (centiemes d'heure x centimes), arrondies une seule fois:
        // un calcul en nombres flottants ferait basculer certains demi-centimes du mauvais cote.
        $hoursUnits = 0;
        $mealsUnits = 0;
        foreach ($cares as $care) {
            $rate = $this->rateFor($user, $care);
            if ($rate === null) {
                throw new \DomainException(sprintf('Aucun tarif applicable pour %s à la date du %s.', $nanny?->getFullName() ?? $care->getNannyDisplayName(), $care->getDate()->format('d/m/Y')));
            }
            $hours += $care->getHoursCount();
            $meals += $care->getMealsCount();
            $hoursUnits += self::cents($care->getHoursCount()) * self::cents($rate->getHourlyRate());
            $mealsUnits += $care->getMealsCount() * 100 * self::cents($rate->getMealRate());
        }
        $amountHours = self::roundUnits($hoursUnits);
        $amountMeals = self::roundUnits($mealsUnits);
        $payment
            ->setTotalsHours($hours)
            ->setTotalMeals($meals)
            ->setAmountHours($amountHours)
            ->setAmountMeals($amountMeals)
            ->setNannyDisplayName($nanny?->getFullName() ?? $payment->getNannyDisplayName());
        if ($nanny !== null) {
            $payment->setNannySnapshotKey($nanny->getPublicId());
        }
        $this->entityManager->flush();
        if ($key !== null) {
            $this->sync($user, $key, $kindForNew);
        }

        return $this->entityManager->contains($payment) ? $payment : null;
    }

    /**
     * Remet d'aplomb tous les mois d'une nounou: rattache les reliquats en attente, ajuste les reports des
     * mois soldes, retire les mois devenus vides, puis recalcule du et verse de chaque mois.
     */
    public function sync(User $user, string $nannySnapshotKey, string $kindForNew = MonthlyPaymentAdjustment::KIND_CARE_CHANGE): void
    {
        $this->entityManager->flush();
        $payments = $this->paymentRepository->findFiltered($user, $nannySnapshotKey);
        usort($payments, static fn (MonthlyPayment $a, MonthlyPayment $b): int => strcmp((string) $a->getMonth(), (string) $b->getMonth()));
        $adjustments = $this->adjustmentRepository->findForNanny($user, $nannySnapshotKey);
        $paid = [];
        foreach ($payments as $payment) {
            $paid[$payment->getId()] = $this->installmentRepository->sumForPayment($payment);
        }

        // Un mois rouvert ne reporte plus rien: ses reports automatiques tombent.
        foreach ($payments as $payment) {
            if ($payment->isPaid()) {
                continue;
            }
            foreach ($adjustments as $index => $adjustment) {
                if ($adjustment->isAutomatic() && $adjustment->getOriginMonth() === $payment->getMonth()) {
                    $this->entityManager->remove($adjustment);
                    unset($adjustments[$index]);
                }
            }
        }

        $nextOpen = static function (?string $afterMonth) use (&$payments): ?MonthlyPayment {
            foreach ($payments as $candidate) {
                if (!$candidate->isPaid() && ($afterMonth === null || strcmp((string) $candidate->getMonth(), $afterMonth) > 0)) {
                    return $candidate;
                }
            }

            return null;
        };
        // Reliquats en attente: ils rejoignent le premier mois non solde qui suit leur mois d'origine.
        foreach ($adjustments as $adjustment) {
            if ($adjustment->getTargetPayment() === null) {
                $adjustment->setTargetPayment($nextOpen($adjustment->getOriginMonth()));
            }
        }

        $incoming = static function (MonthlyPayment $payment) use (&$adjustments): float {
            $sum = 0.0;
            foreach ($adjustments as $adjustment) {
                if ($adjustment->getTargetPayment() === $payment) {
                    $sum += $adjustment->getAmount();
                }
            }

            return round($sum, 2);
        };
        // Mois soldes, du plus ancien au plus recent: l'ecart entre du, verse et deja reporte part vers la suite.
        foreach ($payments as $payment) {
            if (!$payment->isPaid()) {
                continue;
            }
            $carried = 0.0;
            $open = null;
            foreach ($adjustments as $adjustment) {
                if (!$adjustment->isAutomatic() || $adjustment->getOriginMonth() !== $payment->getMonth()) {
                    continue;
                }
                $carried += $adjustment->getAmount();
                if ($adjustment->getTargetPayment() === null || !$adjustment->getTargetPayment()->isPaid()) {
                    $open = $adjustment;
                }
            }
            $delta = round($payment->getCareAmount() + $incoming($payment) - ($paid[$payment->getId()] ?? 0.0) - $carried, 2);
            if (abs($delta) < 0.005) {
                continue;
            }
            if ($open !== null) {
                $open->setAmount($open->getAmount() + $delta);
                if (abs($open->getAmount()) < 0.005) {
                    $this->entityManager->remove($open);
                    $adjustments = array_filter($adjustments, static fn (MonthlyPaymentAdjustment $a): bool => $a !== $open);
                }
                continue;
            }
            $adjustment = (new MonthlyPaymentAdjustment())
                ->setUser($user)
                ->setNannySnapshotKey($nannySnapshotKey)
                ->setKind($kindForNew)
                ->setOriginMonth($payment->getMonth())
                ->setAmount($delta)
                ->setTargetPayment($nextOpen($payment->getMonth()));
            $this->entityManager->persist($adjustment);
            $adjustments[] = $adjustment;
        }

        foreach ($payments as $payment) {
            $received = $incoming($payment);
            $versed = $paid[$payment->getId()] ?? 0.0;
            // Un mois sans garde, sans versement et sans reliquat n'a plus lieu d'etre.
            if (!$payment->isPaid() && abs($payment->getCareAmount()) < 0.005 && $payment->getTotalsHours() < 0.005 && $payment->getTotalMeals() === 0 && abs($received) < 0.005 && abs($versed) < 0.005 && $this->careRepository->findForPayment($user, $payment->getNanny(), (string) $payment->getMonth(), $payment->getNannySnapshotKey()) === []) {
                $this->entityManager->remove($payment);
                continue;
            }
            $payment->setAdjustmentAmount($received);
            $payment->setTotalAmount($payment->getCareAmount() + $received);
            $payment->setPaidAmount($versed);
        }
        $this->entityManager->flush();
    }

    public function addInstallment(User $user, MonthlyPayment $payment, float $amount, \DateTimeInterface $date, ?string $mode, ?string $note): MonthlyPaymentInstallment
    {
        if ($payment->isPaid()) {
            throw new \DomainException('Ce mois est soldé : rouvrez-le pour y ajouter un versement.');
        }
        if (abs($amount) < 0.005) {
            throw new \InvalidArgumentException('Le montant du versement ne peut pas être nul.');
        }
        $installment = (new MonthlyPaymentInstallment())
            ->setUser($user)
            ->setPayment($payment)
            ->setAmount($amount)
            ->setPaidOn(\DateTime::createFromInterface($date))
            ->setMode($mode)
            ->setNote($note);
        $this->entityManager->persist($installment);
        $this->entityManager->flush();
        $this->sync($user, (string) $payment->getNannySnapshotKey());

        return $installment;
    }

    public function removeInstallment(User $user, MonthlyPaymentInstallment $installment): void
    {
        $payment = $installment->getPayment();
        if ($payment === null || $payment->isPaid()) {
            throw new \DomainException('Ce mois est soldé : rouvrez-le pour retirer un versement.');
        }
        $this->entityManager->remove($installment);
        $this->entityManager->flush();
        $this->sync($user, (string) $payment->getNannySnapshotKey());
    }

    /** Solde le mois: l'ecart eventuel entre du et verse est reporte sur le mois suivant. */
    public function settle(User $user, MonthlyPayment $payment): void
    {
        if ($payment->isPaid()) {
            return;
        }
        $payment->setPaid(true);
        $this->sync($user, (string) $payment->getNannySnapshotKey(), MonthlyPaymentAdjustment::KIND_SETTLEMENT);
    }

    /** Rouvre un mois solde. Refuse si l'un de ses reports est deja pris dans un mois lui-meme solde. */
    public function reopen(User $user, MonthlyPayment $payment): void
    {
        if (!$payment->isPaid()) {
            return;
        }
        foreach ($this->adjustmentRepository->findForNanny($user, (string) $payment->getNannySnapshotKey()) as $adjustment) {
            if ($adjustment->isAutomatic() && $adjustment->getOriginMonth() === $payment->getMonth() && $adjustment->getTargetPayment()?->isPaid()) {
                throw new \DomainException(sprintf('Un reliquat de ce mois est déjà compté dans le mois de %s, lui-même soldé : rouvrez d\'abord ce mois-là.', \App\Twig\KidCareExtension::monthLabel($adjustment->getTargetPayment()->getMonth())));
            }
        }
        $payment->setPaid(false);
        $this->sync($user, (string) $payment->getNannySnapshotKey());
    }

    public function addManualAdjustment(User $user, string $nannySnapshotKey, float $amount, string $label, ?string $originMonth = null, ?MonthlyPayment $target = null): MonthlyPaymentAdjustment
    {
        if (abs($amount) < 0.005) {
            throw new \InvalidArgumentException('Le montant de la régularisation ne peut pas être nul.');
        }
        if (trim($label) === '') {
            throw new \InvalidArgumentException('Indiquez le motif de la régularisation.');
        }
        $adjustment = (new MonthlyPaymentAdjustment())
            ->setUser($user)
            ->setNannySnapshotKey($nannySnapshotKey)
            ->setKind(MonthlyPaymentAdjustment::KIND_MANUAL)
            ->setOriginMonth($originMonth)
            ->setLabel($label)
            ->setAmount($amount)
            ->setTargetPayment($target !== null && !$target->isPaid() ? $target : null);
        $this->entityManager->persist($adjustment);
        $this->entityManager->flush();
        $this->sync($user, $nannySnapshotKey);

        return $adjustment;
    }

    public function removeManualAdjustment(User $user, MonthlyPaymentAdjustment $adjustment): void
    {
        if ($adjustment->isAutomatic()) {
            throw new \DomainException('Ce reliquat est calculé par l\'application : il suit les gardes et les versements.');
        }
        if ($adjustment->getTargetPayment()?->isPaid()) {
            throw new \DomainException('Cette régularisation est comptée dans un mois soldé : rouvrez-le pour la retirer.');
        }
        $key = $adjustment->getNannySnapshotKey();
        $this->entityManager->remove($adjustment);
        $this->entityManager->flush();
        $this->sync($user, $key);
    }

    /** Montant d'une garde si elle est facturable (realisee, ou annulee mais remuneree); 0 sinon. */
    public function careAmount(User $user, Care $care): float
    {
        if (!$care->isBillable()) {
            return 0.0;
        }
        $rate = $this->rateFor($user, $care);

        return $rate === null ? 0.0 : self::amount($care, $rate);
    }

    /** Montant d'une garde comme si elle etait facturable (estimation d'une garde prevue). */
    public function expectedCareAmount(User $user, Care $care): float
    {
        $rate = $this->rateFor($user, $care);

        return $rate === null ? 0.0 : self::amount($care, $rate);
    }

    /**
     * Somme de plusieurs gardes, arrondie une seule fois (comme le total d'un mois). Additionner des montants
     * deja arrondis garde par garde donnerait un resultat different de quelques centimes.
     *
     * @param iterable<Care> $cares
     */
    public function total(User $user, iterable $cares, bool $onlyBillable = true): float
    {
        return self::roundUnits($this->units($user, $cares, $onlyBillable));
    }

    /** Montant exact d'une garde, sans arrondi au centime (3,325 pour 1,33 h a 2,50). */
    public function exactCareAmount(User $user, Care $care): float
    {
        return $this->units($user, [$care], true) / 10000;
    }

    /**
     * Ecart que produirait sur le du d'un mois le remplacement de certaines gardes par d'autres.
     *
     * @param Care[] $removed gardes actuelles du mois qui disparaissent ou changent
     * @param Care[] $added   gardes telles qu'elles seront
     */
    public function monthDelta(User $user, ?Nanny $nanny, string $month, array $removed, array $added, ?string $nannySnapshotKey = null): float
    {
        $current = $this->careRepository->findForPayment($user, $nanny, $month, $nannySnapshotKey ?? $nanny?->getPublicId());
        $before = $this->units($user, $current, true);
        $after = $before - $this->units($user, $removed, true) + $this->units($user, $added, true);

        return round(self::roundUnits($after) - self::roundUnits($before), 2);
    }

    /** @param iterable<Care> $cares */
    private function units(User $user, iterable $cares, bool $onlyBillable): int
    {
        $units = 0;
        foreach ($cares as $care) {
            if ($onlyBillable && !$care->isBillable()) {
                continue;
            }
            $rate = $this->rateFor($user, $care);
            if ($rate !== null) {
                $units += self::cents($care->getHoursCount()) * self::cents($rate->getHourlyRate()) + $care->getMealsCount() * 100 * self::cents($rate->getMealRate());
            }
        }

        return $units;
    }

    public function isSettled(User $user, ?Nanny $nanny, string $month, ?string $nannySnapshotKey = null): bool
    {
        return (bool) $this->paymentRepository->findOneFor($user, $nanny, $month, $nannySnapshotKey)?->isPaid();
    }

    private static function amount(Care $care, \App\Entity\NannyRate $rate): float
    {
        return self::roundUnits(self::cents($care->getHoursCount()) * self::cents($rate->getHourlyRate()) + $care->getMealsCount() * 100 * self::cents($rate->getMealRate()));
    }

    private static function cents(float $value): int
    {
        return (int) round($value * 100);
    }

    /** Dix-milliemes d'euro vers euros, arrondi au centime le plus proche (demi-centime vers le haut). */
    private static function roundUnits(int $units): float
    {
        return ($units < 0 ? -1 : 1) * intdiv(abs($units) + 50, 100) / 100;
    }

    private function rateFor(User $user, Care $care): ?\App\Entity\NannyRate
    {
        if ($care->getNanny() !== null) {
            return $this->rateRepository->findApplicableRate($user, $care->getNanny(), $care->getDate());
        }

        return $care->getNannySnapshotKey() !== null ? $this->rateRepository->findApplicableRateForSnapshot($user, $care->getNannySnapshotKey(), $care->getDate()) : null;
    }
}
