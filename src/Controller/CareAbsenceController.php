<?php

namespace App\Controller;

use App\Service\KidCareContext;
use App\Entity\CareAbsence;
use App\Entity\Nanny;
use App\Repository\CareAbsenceRepository;
use App\Repository\CareRepository;
use App\Repository\NannyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/care/absences', name: 'app_care_absence_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CareAbsenceController extends AbstractController
{
    #[Route('/{publicId}', name: 'index', methods: ['GET', 'POST'])]
    public function index(string $publicId, Request $request, NannyRepository $nannies, CareAbsenceRepository $absences, CareRepository $cares, EntityManagerInterface $entityManager, KidCareContext $context): Response
    {
        $nanny = $this->nanny($publicId, $nannies);
        $context->remember($nanny);
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('care_absence_create_'.$publicId, (string) $request->request->get('_token'))) { throw $this->createAccessDeniedException('Token CSRF invalide.'); }
            try {
                // Journees entieres: du premier jour a 00:00 au dernier jour a 23:59.
                $whole = $request->request->getBoolean('whole_days');
                $startsAt = $this->dateTime((string) $request->request->get('starts_date'), $whole ? '00:00' : (string) $request->request->get('starts_time'));
                $endsAt = $this->dateTime((string) $request->request->get('ends_date'), $whole ? '23:59' : (string) $request->request->get('ends_time'));
                if ($endsAt <= $startsAt) { throw new \InvalidArgumentException('La fin doit être postérieure au début.'); }
                $absence = (new CareAbsence())->setUser($this->getUser())->setNanny($nanny)->setType((string) $request->request->get('type'))
                    ->setStartsAt($startsAt)->setEndsAt($endsAt)->setRemunerated($request->request->getBoolean('remunerated'))->setNotes($request->request->get('notes'));
                $entityManager->persist($absence);
                $entityManager->flush();
                $conflicts = array_filter($cares->findBetween($this->getUser(), $nanny, $startsAt, $endsAt), static fn ($care): bool => !$care->isCancelled() && $care->getStartDateTime() < $endsAt && $care->getEndDateTime() > $startsAt);
                $this->addFlash($conflicts === [] ? 'success' : 'warning', $conflicts === [] ? 'Indisponibilité enregistrée.' : sprintf('Indisponibilité enregistrée. Elle couvre %s : vous pouvez %s d\'un geste, ci-dessous.', count($conflicts) > 1 ? count($conflicts) . ' gardes' : '1 garde', count($conflicts) > 1 ? 'les annuler' : 'l\'annuler'));
                return $this->redirectToRoute('app_care_absence_index', ['publicId' => $publicId]);
            } catch (\InvalidArgumentException|\DomainException $exception) { $this->addFlash('error', $exception->getMessage()); }
        }
        $rows = [];
        foreach ($absences->findActiveFor($this->getUser(), $nanny) as $absence) {
            $rows[] = ['absence' => $absence, 'conflicts' => count(array_filter($cares->findBetween($this->getUser(), $nanny, $absence->getStartsAt(), $absence->getEndsAt()), static fn ($care): bool => !$care->isCancelled() && $care->getStartDateTime() < $absence->getEndsAt() && $care->getEndDateTime() > $absence->getStartsAt()))];
        }
        return $this->render('care/absences.html.twig', ['nanny' => $nanny, 'rows' => $rows, 'types' => CareAbsence::typeLabels()]);
    }

    /**
     * Annule les gardes couvertes par une indisponibilite, avec son motif. Elles restent remunerees si la
     * periode l'est. Une garde d'un mois deja solde n'est pas touchee: elle se traite depuis le planning.
     */
    #[Route('/{nannyId}/{absenceId}/cancel-cares', name: 'cancel_cares', methods: ['POST'])]
    public function cancelCares(string $nannyId, string $absenceId, Request $request, NannyRepository $nannies, CareAbsenceRepository $absences, CareRepository $cares, \App\Service\CareManager $careManager): Response
    {
        $nanny = $this->nanny($nannyId, $nannies);
        if (!$this->isCsrfTokenValid('care_absence_cancel_'.$absenceId, (string) $request->request->get('_token'))) { throw $this->createAccessDeniedException(); }
        $absence = $absences->findOneForUser($this->getUser(), $absenceId);
        if (!$absence || $absence->getNanny() !== $nanny || $absence->isArchived()) { throw $this->createNotFoundException(); }
        $cancelled = 0;
        $kept = 0;
        foreach ($cares->findBetween($this->getUser(), $nanny, $absence->getStartsAt(), $absence->getEndsAt()) as $care) {
            if ($care->isCancelled() || $care->getStartDateTime() >= $absence->getEndsAt() || $care->getEndDateTime() <= $absence->getStartsAt()) {
                continue;
            }
            try {
                $careManager->changeStatus($care, \App\Entity\Care::STATUS_CANCELLED, $absence->getType(), $absence->isRemunerated(), 'Indisponibilité : ' . $absence->getTypeLabel());
                ++$cancelled;
            } catch (\App\Exception\CareConfirmationRequired|\DomainException) {
                ++$kept;
            }
        }
        $this->addFlash($cancelled > 0 ? 'success' : 'warning', sprintf('%s%s.', $cancelled > 1 ? $cancelled . ' gardes annulées' : $cancelled . ' garde annulée', $absence->isRemunerated() ? ($cancelled > 1 ? ' et restant rémunérées' : ' et restant rémunérée') : '') . ($kept > 0 ? sprintf(' %s : mois déjà soldé, à traiter depuis le planning.', $kept > 1 ? $kept . ' gardes laissées telles quelles' : '1 garde laissée telle quelle') : ''));

        return $this->redirectToRoute('app_care_absence_index', ['publicId' => $nannyId]);
    }

    #[Route('/{nannyId}/{absenceId}/archive', name: 'archive', methods: ['POST'])]
    public function archive(string $nannyId, string $absenceId, Request $request, NannyRepository $nannies, CareAbsenceRepository $absences, EntityManagerInterface $entityManager): Response
    {
        $nanny = $this->nanny($nannyId, $nannies);
        if (!$this->isCsrfTokenValid('care_absence_archive_'.$absenceId, (string) $request->request->get('_token'))) { throw $this->createAccessDeniedException(); }
        $absence = $absences->findOneForUser($this->getUser(), $absenceId);
        if (!$absence || $absence->getNanny() !== $nanny) { throw $this->createNotFoundException(); }
        $absence->archive(); $entityManager->flush(); $this->addFlash('warning', 'Indisponibilité archivée pour mémoire.');
        return $this->redirectToRoute('app_care_absence_index', ['publicId' => $nannyId]);
    }

    private function nanny(string $publicId, NannyRepository $repository): Nanny { $nanny = $repository->findOneByPublicId($publicId); if (!$nanny || !$nanny->isAssignedTo($this->getUser())) { throw $this->createNotFoundException(); } return $nanny; }
    private function dateTime(string $day, string $time): \DateTimeImmutable
    {
        $date = preg_match('/^\d{2}:\d{2}$/', $time) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day . ' ' . $time) : false;
        if ($date === false || $date->format('Y-m-d H:i') !== $day . ' ' . $time) {
            throw new \InvalidArgumentException('Date ou heure invalide.');
        }

        return $date;
    }
}
