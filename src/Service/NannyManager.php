<?php

namespace App\Service;

use App\Entity\Nanny;
use App\Entity\NannyAssignment;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyRepository;
use Doctrine\ORM\EntityManagerInterface;

final class NannyManager
{
    public function __construct(
        private readonly NannyRepository $nannyRepository,
        private readonly NannyAssignmentRepository $assignmentRepository,
        private readonly CareRepository $careRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActivityLogger $activityLogger,
        private readonly NannyOwnershipService $ownershipService,
    ) {
    }

    public function createAndAttach(User $user, Nanny $nanny): Nanny
    {
        if ($this->nannyRepository->findDuplicateIdentity($nanny) !== null) {
            throw new \DomainException('Une nounou avec la même identité et adresse existe déjà.');
        }

        $nanny->setCreatedBy($user);
        $this->entityManager->persist($nanny);
        $this->attach($user, $nanny);
        $this->activityLogger->record($user, 'nanny.create', 'Nounou créée.', [
            'nanny' => $nanny->getFullName(),
        ]);

        return $nanny;
    }

    public function attach(User $user, Nanny $nanny): NannyAssignment
    {
        $existing = $this->assignmentRepository->findOneBy(['user' => $user, 'nanny' => $nanny]);
        if ($existing !== null) {
            if ($existing->getDetachedAt() !== null) {
                $this->reattach($user, $existing);
            }

            return $existing;
        }

        $assignment = new NannyAssignment();
        $assignment->setUser($user);
        $assignment->setNanny($nanny);
        $this->entityManager->persist($assignment);
        $this->activityLogger->record($user, 'nanny.attach', 'Nounou rattachée.', [
            'nanny' => $nanny->getFullName(),
        ]);

        return $assignment;
    }

    /**
     * Rattache a nouveau une nounou detachee: ses gardes, ses tarifs et ses mois, gardes en memoire sous sa
     * cle, lui sont rendus. Les templates archives au detachement restent archives.
     */
    public function reattach(User $user, NannyAssignment $assignment): void
    {
        $nanny = $assignment->getNanny();
        if ($assignment->getUser() !== $user || $nanny === null || $assignment->getDetachedAt() === null) {
            return;
        }
        $assignment->setDetachedAt(null);
        foreach ([\App\Entity\Care::class, \App\Entity\NannyRate::class, \App\Entity\MonthlyPayment::class] as $class) {
            $this->entityManager->createQuery(sprintf('UPDATE %s e SET e.nanny = :nanny WHERE e.user = :user AND e.nanny IS NULL AND e.nannySnapshotKey = :key', $class))
                ->setParameter('nanny', $nanny)
                ->setParameter('user', $user)
                ->setParameter('key', $nanny->getPublicId())
                ->execute();
        }
        $this->activityLogger->record($user, 'nanny.reattach', 'Nounou rattachée à nouveau.', [
            'nanny' => $nanny->getFullName(),
        ]);
    }

    public function detach(User $user, Nanny $nanny): void
    {
        if ($this->careRepository->hasFutureOrUnpaidCare($user, $nanny)) {
            throw new \DomainException('Détachement bloqué : des gardes futures ou non payées existent encore.');
        }

        $assignment = $this->assignmentRepository->findActive($user, $nanny);
        if ($assignment === null) {
            return;
        }

        foreach ($nanny->getCareTemplates() as $template) {
            if ($template->getUser() === $user && !$template->isArchived()) {
                $template->archive();
            }
        }

        foreach ($nanny->getRates() as $rate) {
            if ($rate->getUser() === $user) {
                $rate->setNannySnapshotKey($nanny->getPublicId());
                $rate->setNanny(null);
            }
        }

        foreach ($nanny->getCares() as $care) {
            if ($care->getUser() === $user) {
                $care->setNannyDisplayName($nanny->getFullName());
                $care->setNannySnapshotKey($nanny->getPublicId());
                $care->setNanny(null);
            }
        }

        foreach ($nanny->getMonthlyPayments() as $payment) {
            if ($payment->getUser() === $user) {
                $payment->setNannyDisplayName($nanny->getFullName());
                $payment->setNannySnapshotKey($nanny->getPublicId());
                $payment->setNanny(null);
            }
        }

        $this->activityLogger->record($user, 'nanny.detach', 'Nounou détachée.', [
            'nanny' => $nanny->getFullName(),
        ]);
        $assignment->setDetachedAt(new \DateTime());
        if ($nanny->getCreatedBy() === $user) {
            $this->ownershipService->transferBeforeAccountDeletion($nanny, $user);
        }
    }
}
