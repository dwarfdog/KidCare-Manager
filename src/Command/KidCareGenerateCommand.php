<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\NannyAssignmentRepository;
use App\Service\CareCycleGenerator;
use App\Service\CareStatusSynchronizer;
use App\Service\InternalNotificationGenerator;
use App\Service\SchoolHolidayProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Tache quotidienne de la partie Nounou: passe en "realisees" les gardes terminees, genere les semaines
 * des cycles, cree les notifications de garde et tient a jour la copie du calendrier scolaire.
 */
#[AsCommand(name: 'app:kidcare:generate', description: 'Gardes des cycles, etats, notifications et calendrier scolaire de la partie Nounou.')]
final class KidCareGenerateCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NannyAssignmentRepository $assignments,
        private readonly CareStatusSynchronizer $statuses,
        private readonly CareCycleGenerator $cycles,
        private readonly InternalNotificationGenerator $notifications,
        private readonly SchoolHolidayProvider $schoolHolidays,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $zones = [];
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $user) {
            $realized = $this->statuses->synchronize($user);
            $created = 0;
            foreach ($this->assignments->findBy(['user' => $user, 'detachedAt' => null]) as $assignment) {
                try {
                    $created += $this->cycles->generate($user, $assignment);
                } catch (\DomainException $exception) {
                    $io->warning(sprintf('%s : %s', $assignment->getNanny()?->getFullName(), $exception->getMessage()));
                }
            }
            $notified = $this->notifications->generateCareNotificationsFor($user);
            if ($user->getSchoolZone() !== null) {
                $zones[$user->getSchoolZone()] = true;
            }
            $io->writeln(sprintf('%s : %d garde(s) passée(s) en réalisée, %d créée(s) par un cycle, %d notification(s).', $user->getUserIdentifier(), $realized, $created, $notified));
        }
        foreach (array_keys($zones) as $zone) {
            if (!$this->schoolHolidays->needsRefresh($zone)) {
                continue;
            }
            try {
                $io->writeln(sprintf('Calendrier scolaire de la zone %s : %d période(s).', $zone, $this->schoolHolidays->refresh($zone)));
            } catch (\RuntimeException $exception) {
                // Sans connexion, la copie locale continue de servir.
                $io->warning($exception->getMessage());
            }
        }
        $io->success('Partie Nounou à jour.');

        return Command::SUCCESS;
    }
}
