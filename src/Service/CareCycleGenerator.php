<?php

namespace App\Service;

use App\Entity\NannyAssignment;
use App\Entity\User;
use App\Repository\CareAbsenceRepository;
use App\Repository\CareTemplateRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Semaines fixes: une suite ordonnee de semaines (chacune etant un ou plusieurs templates) qui se repete. Les gardes
 * sont creees quelques semaines a l'avance. Une semaine n'est generee qu'une fois: une garde retiree manuellement ne
 * revient pas. Sont laisses de cote les creneaux deja passes, ceux qui chevauchent une garde existante ou une
 * indisponibilite et, si l'option est cochee, les jours feries et les vacances.
 */
final class CareCycleGenerator
{
    public function __construct(
        private readonly CareTemplateRepository $templates,
        private readonly CareAbsenceRepository $absences,
        private readonly TemplateApplicationService $applications,
        private readonly FrenchHolidayCalendar $holidays,
        private readonly SchoolHolidayProvider $schoolHolidays,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return int nombre de creneaux crees */
    public function generate(User $user, NannyAssignment $assignment, ?\DateTimeImmutable $now = null): int
    {
        $nanny = $assignment->getNanny();
        if ($nanny === null || $assignment->getDetachedAt() !== null || !$assignment->usesCycle()) {
            return 0;
        }
        $now ??= new \DateTimeImmutable();
        $weeks = $assignment->getCycle();
        $first = \DateTimeImmutable::createFromInterface($assignment->getCycleStart())->modify('monday this week')->setTime(0, 0);
        $thisWeek = $now->modify('monday this week')->setTime(0, 0);
        $from = max($first, $thisWeek);
        if ($assignment->getCycleGeneratedUntil() !== null) {
            $from = max($from, \DateTimeImmutable::createFromInterface($assignment->getCycleGeneratedUntil())->modify('+1 week')->setTime(0, 0));
        }
        $to = $thisWeek->modify('+' . ($assignment->getCycleWeeksAhead() - 1) . ' weeks');
        if ($from > $to) {
            return 0;
        }

        $absences = $this->absences->findBetween($user, $nanny, $from, $to->modify('+7 days'));
        $skipHolidays = $assignment->isCycleSkipHolidays();
        $skip = function (\DateTimeImmutable $start, \DateTimeImmutable $end) use ($absences, $skipHolidays, $user): ?string {
            foreach ($absences as $absence) {
                if ($start < $absence->getEndsAt() && $end > $absence->getStartsAt()) {
                    return 'Indisponibilité : ' . $absence->getTypeLabel() . '.';
                }
            }
            if ($skipHolidays) {
                $day = $this->holidays->between($start, $start, $user->isAlsaceMoselle());
                if ($day !== []) {
                    return 'Jour férié : ' . reset($day) . '.';
                }
                if ($this->schoolHolidays->isHoliday($user->getSchoolZone(), $start)) {
                    return 'Vacances scolaires.';
                }
            }

            return null;
        };

        $created = 0;
        for ($monday = $from; $monday <= $to; $monday = $monday->modify('+1 week')) {
            $index = intdiv((int) $first->diff($monday)->days, 7) % count($weeks);
            foreach ($weeks[$index] as $templateId) {
                $template = $this->templates->findOneForUserByPublicId($user, $templateId);
                if ($template === null || $template->getNanny() !== $nanny) {
                    continue;
                }
                $created += count($this->applications->apply($user, $template, $monday, ['skip' => $skip, 'notBefore' => $now])['accepted']);
            }
        }
        $assignment->setCycleGeneratedUntil(\DateTime::createFromImmutable($to));
        $this->entityManager->flush();

        return $created;
    }

    /** Numero (a partir de 1) de la semaine du cycle qui tombe a une date; null si le cycle n'a pas commence. */
    public function weekNumber(NannyAssignment $assignment, \DateTimeInterface $date): ?int
    {
        if (!$assignment->usesCycle()) {
            return null;
        }
        $first = \DateTimeImmutable::createFromInterface($assignment->getCycleStart())->modify('monday this week')->setTime(0, 0);
        $monday = \DateTimeImmutable::createFromInterface($date)->modify('monday this week')->setTime(0, 0);

        return $monday < $first ? null : (intdiv((int) $first->diff($monday)->days, 7) % count($assignment->getCycle())) + 1;
    }
}
