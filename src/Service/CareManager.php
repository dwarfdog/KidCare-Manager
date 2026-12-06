<?php

namespace App\Service;

use App\Entity\BankHouseholdMember;
use App\Entity\Care;
use App\Entity\Nanny;
use App\Entity\User;
use App\Exception\CareConfirmationRequired;
use App\Repository\CareRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyRateRepository;
use App\Twig\KidCareExtension;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creation, modification, suppression et changement d'etat des gardes.
 *
 * Deux situations demandent l'accord de l'utilisateur (CareConfirmationRequired) avant d'enregistrer:
 * la garde chevauche une autre garde de la nounou, ou elle change le montant d'un mois deja solde
 * (l'ecart part alors en reliquat sur le mois suivant). L'accord est transmis dans $confirmed.
 */
final class CareManager
{
    public function __construct(
        private readonly CareSegmenter $segmenter,
        private readonly NannyRateRepository $rateRepository,
        private readonly MonthlyPaymentCalculator $paymentCalculator,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActivityLogger $activityLogger,
        private readonly CareRepository $careRepository,
        private readonly NannyAssignmentRepository $assignmentRepository,
        private readonly KidCarePaymentLedger $ledger,
        private readonly CareUpcomingAlerts $upcomingAlerts,
    ) {
    }

    /**
     * @param list<string> $confirmed accords deja donnes ("overlap", "settled")
     *
     * @return Care[]
     */
    public function create(User $user, Nanny $nanny, \DateTimeImmutable $start, \DateTimeImmutable $end, int $meals, ?BankHouseholdMember $child = null, array $confirmed = []): array
    {
        $segments = $this->segmenter->split($user, $nanny, $start, $end, $meals);
        $child ??= $this->assignmentRepository->findActive($user, $nanny)?->getDefaultChild();
        foreach ($segments as $segment) {
            $segment->setMember($child);
        }
        $this->assertRates($user, $nanny, $segments);
        $this->assertNoUnconfirmedOverlap($nanny, $segments, null, $confirmed);
        $this->assertSettledImpactConfirmed($user, $nanny, [], $segments, $confirmed);
        foreach ($segments as $segment) {
            $this->entityManager->persist($segment);
        }
        $this->entityManager->flush();
        $this->recalculateSegments($user, $segments);
        $this->activityLogger->record($user, 'care.create', 'Garde créée.', [
            'nanny' => $nanny->getFullName(),
            'segments' => count($segments),
            'start' => $start->format(\DateTimeInterface::ATOM),
            'end' => $end->format(\DateTimeInterface::ATOM),
        ]);
        $this->entityManager->flush();

        return $segments;
    }

    /**
     * @param list<string> $confirmed
     *
     * @return Care[]
     */
    public function replace(Care $care, \DateTimeImmutable $start, \DateTimeImmutable $end, int $meals, array $confirmed = [], ?BankHouseholdMember $child = null, bool $changeChild = false): array
    {
        $user = $care->getUser();
        $nanny = $care->getNanny();
        if ($user === null || $nanny === null) {
            throw new \DomainException('Cette garde historique ne peut plus être modifiée.');
        }
        $oldMonths = [$care->getMonth() . '|' . $nanny->getPublicId() => $nanny];
        $segments = $this->segmenter->split($user, $nanny, $start, $end, $meals);
        foreach ($segments as $segment) {
            $segment->setStatus($care->getStatus(), $care->isStatusLocked())
                ->setRemuneratedOverride($care->isRemuneratedOverride())
                ->setNonRealizationReason($care->getNonRealizationReason())
                ->setNotes($care->getNotes())
                ->setMember($changeChild ? $child : $care->getMember());
        }
        $this->assertRates($user, $nanny, $segments);
        $this->assertNoUnconfirmedOverlap($nanny, $segments, $care, $confirmed);
        $this->assertSettledImpactConfirmed($user, $nanny, [$care], $segments, $confirmed);
        $care->archive();
        $this->upcomingAlerts->follow($care, $segments);
        foreach ($segments as $segment) {
            $this->entityManager->persist($segment);
        }
        $this->entityManager->flush();
        $this->recalculateSegments($user, $segments, $oldMonths);
        $this->activityLogger->record($user, 'care.update', 'Garde modifiée.', [
            'nanny' => $nanny->getFullName(),
            'segments' => count($segments),
            'start' => $start->format(\DateTimeInterface::ATOM),
            'end' => $end->format(\DateTimeInterface::ATOM),
        ]);
        $this->entityManager->flush();

        return $segments;
    }

    /** @param list<string> $confirmed */
    public function delete(Care $care, array $confirmed = []): void
    {
        $user = $care->getUser();
        $nanny = $care->getNanny();
        if ($user === null) {
            throw new \DomainException('Cette garde ne peut pas être supprimée.');
        }
        if ($nanny === null) {
            throw new \DomainException('Cette garde historique ne peut plus être supprimée.');
        }
        $this->assertSettledImpactConfirmed($user, $nanny, [$care], [], $confirmed);
        $monthKey = $care->getMonth() . '|' . $nanny->getPublicId();
        $care->archive();
        $this->upcomingAlerts->forget($care);
        $this->entityManager->flush();
        $this->paymentCalculator->recalculateMany($user, [$monthKey => $nanny]);
        $this->activityLogger->record($user, 'care.delete', 'Garde supprimée.', [
            'nanny' => $nanny->getFullName(),
            'date' => $care->getDate()?->format('Y-m-d'),
        ]);
        $this->entityManager->flush();
    }

    /**
     * Change l'etat d'une garde (prevue, realisee, annulee) et ses precisions.
     *
     * @param list<string> $confirmed
     */
    public function changeStatus(Care $care, string $status, ?string $reason, bool $remunerated, ?string $notes, array $confirmed = []): void
    {
        $user = $care->getUser();
        $nanny = $care->getNanny();
        if ($user === null || $nanny === null) {
            throw new \DomainException('Cette garde historique ne peut plus être modifiée.');
        }
        $after = clone $care;
        $after->setStatus($status, true)
            ->setNonRealizationReason($status === Care::STATUS_CANCELLED ? ($reason ?? Care::REASON_OTHER) : null)
            ->setRemuneratedOverride($status === Care::STATUS_CANCELLED && $remunerated);
        $this->assertSettledImpactConfirmed($user, $nanny, [$care], [$after], $confirmed);
        $care->setStatus($status, true)
            ->setNonRealizationReason($status === Care::STATUS_CANCELLED ? ($reason ?? Care::REASON_OTHER) : null)
            ->setRemuneratedOverride($status === Care::STATUS_CANCELLED && $remunerated)
            ->setNotes($notes);
        if ($status === Care::STATUS_CANCELLED) {
            $this->upcomingAlerts->forget($care);
        }
        $this->entityManager->flush();
        $this->paymentCalculator->recalculate($user, $nanny, (string) $care->getMonth());
        $this->entityManager->flush();
    }

    /** @param Care[] $segments */
    private function assertRates(User $user, Nanny $nanny, array $segments): void
    {
        foreach ($segments as $segment) {
            if ($this->rateRepository->findApplicableRate($user, $nanny, $segment->getDate()) === null) {
                throw new \DomainException(sprintf(
                    'Aucun tarif n\'est configuré pour %s à la date du %s.',
                    $nanny->getFullName(),
                    $segment->getDate()->format('d/m/Y')
                ));
            }
        }
    }

    /**
     * @param Care[]       $segments
     * @param list<string> $confirmed
     */
    private function assertNoUnconfirmedOverlap(Nanny $nanny, array $segments, ?Care $ignored, array $confirmed): void
    {
        if (in_array(CareConfirmationRequired::OVERLAP, $confirmed, true)) {
            return;
        }
        foreach ($segments as $segment) {
            if (!$segment->isCancelled() && $this->careRepository->overlapsNannySchedule($nanny, $segment->getStartDateTime(), $segment->getEndDateTime(), $ignored)) {
                throw new CareConfirmationRequired(CareConfirmationRequired::OVERLAP, sprintf(
                    'Le %s, %s a déjà une garde sur ce créneau (%s - %s). Enregistrer quand même ?',
                    $segment->getDate()->format('d/m/Y'),
                    $nanny->getFullName(),
                    $segment->getStartDateTime()->format('H:i'),
                    $segment->getEndDateTime()->format('H:i'),
                ));
            }
        }
    }

    /**
     * Un mois solde reste modifiable, mais l'utilisateur doit savoir ce que cela entraine: l'ecart de
     * montant part en reliquat sur le prochain mois non solde.
     *
     * @param Care[]       $before gardes telles qu'elles sont aujourd'hui
     * @param Care[]       $after  gardes telles qu'elles seront
     * @param list<string> $confirmed
     */
    private function assertSettledImpactConfirmed(User $user, Nanny $nanny, array $before, array $after, array $confirmed): void
    {
        if (in_array(CareConfirmationRequired::SETTLED, $confirmed, true)) {
            return;
        }
        // Par mois solde: ce que deviendrait son du, les gardes concernees une fois remplacees.
        $changes = [];
        foreach ($before as $care) {
            $changes[(string) $care->getMonth()]['removed'][] = $care;
        }
        foreach ($after as $care) {
            $changes[(string) $care->getMonth()]['added'][] = $care;
        }
        $delta = 0.0;
        $months = [];
        foreach ($changes as $month => $change) {
            if (!$this->ledger->isSettled($user, $nanny, $month)) {
                continue;
            }
            $monthDelta = $this->ledger->monthDelta($user, $nanny, $month, $change['removed'] ?? [], $change['added'] ?? []);
            if (abs($monthDelta) >= 0.005) {
                $delta += $monthDelta;
                $months[$month] = KidCareExtension::monthLabel($month);
            }
        }
        $delta = round($delta, 2);
        if (abs($delta) < 0.005) {
            return;
        }
        ksort($months);
        throw new CareConfirmationRequired(CareConfirmationRequired::SETTLED, sprintf(
            'Le mois de %s est déjà soldé. Cette modification crée un reliquat de %s%s € : il sera %s le prochain mois non soldé.',
            implode(' et de ', $months),
            $delta > 0 ? '+' : '−',
            number_format(abs($delta), 2, ',', ' '),
            $delta > 0 ? 'ajouté sur' : 'déduit sur',
        ));
    }

    /** @param Care[] $segments @param array<string, Nanny|null> $extraMonths */
    private function recalculateSegments(User $user, array $segments, array $extraMonths = []): void
    {
        $months = $extraMonths;
        foreach ($segments as $segment) {
            $nanny = $segment->getNanny();
            $months[$segment->getMonth() . '|' . ($nanny?->getPublicId() ?? 'none')] = $nanny;
        }
        $this->paymentCalculator->recalculateMany($user, $months);
    }
}
