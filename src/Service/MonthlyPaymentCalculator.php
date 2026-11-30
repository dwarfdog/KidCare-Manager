<?php

namespace App\Service;

use App\Entity\MonthlyPayment;
use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyRateRepository;
use Doctrine\ORM\EntityManagerInterface;

final class MonthlyPaymentCalculator
{
    public function __construct(
        private readonly CareRepository $careRepository,
        private readonly MonthlyPaymentRepository $paymentRepository,
        private readonly NannyRateRepository $rateRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CareStatusSynchronizer $statusSynchronizer,
        private readonly KidCarePaymentLedger $ledger,
    ) {
    }

    /** Sert encore aux applications de template, qui ne creent jamais de garde dans un mois solde. */
    public function assertMonthEditable(User $user, ?Nanny $nanny, string $month): void
    {
        $payment = $this->paymentRepository->findOneFor($user, $nanny, $month);
        if ($payment?->isPaid()) {
            throw new \DomainException('Ce mois est déjà soldé.');
        }
    }

    /**
     * Recalcule le mois d'une nounou. Depuis les reliquats, un mois solde se recalcule aussi: l'ecart
     * avec ce qui a ete verse est reporte sur le mois suivant (voir KidCarePaymentLedger).
     * $force est conserve pour les appels existants et n'a plus d'effet.
     */
    public function recalculate(User $user, ?Nanny $nanny, string $month, bool $force = false, ?string $nannySnapshotKey = null): ?MonthlyPayment
    {
        $this->statusSynchronizer->synchronize($user, $nanny);

        return $this->ledger->refreshMonth($user, $nanny, $month, $nannySnapshotKey);
    }

    /** @param array<string, Nanny|null> $months */
    public function recalculateMany(User $user, array $months): void
    {
        foreach ($months as $key => $nanny) {
            [$month] = explode('|', $key, 2);
            $this->recalculate($user, $nanny, $month);
        }
    }
}
