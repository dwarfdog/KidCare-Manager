<?php

namespace App\Command;

use App\Entity\User;
use App\Security\SecondStep;
use App\Service\ActivityLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Telephone perdu et plus de codes de secours: retire la seconde etape de connexion d'un compte, depuis le
 * serveur. Le compte se connecte de nouveau avec son seul mot de passe et peut la reactiver dans « Compte et securite ».
 * Le meme geste existe dans le panneau d'administration.
 */
#[AsCommand(name: 'app:user:2fa-reset', description: 'Retire la seconde étape de connexion d\'un compte (téléphone perdu).')]
final class UserSecondStepResetCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SecondStep $secondStep,
        private readonly ActivityLogger $activityLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('username', InputArgument::REQUIRED, 'Identifiant de connexion du compte, tel qu\'il est tapé (majuscules comprises).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $username = trim((string) $input->getArgument('username'));
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        if (!$user instanceof User) {
            $io->error(sprintf('Aucun compte « %s ».', $username));

            return Command::FAILURE;
        }
        if (!$this->secondStep->isEnabled($user)) {
            $io->writeln(sprintf('La seconde étape n\'est pas activée pour « %s » : rien à faire.', $username));

            return Command::SUCCESS;
        }
        $this->secondStep->disable($user);
        $this->activityLogger->record($user, 'account.second_step_reset', 'Seconde étape de connexion retirée depuis le serveur.');
        $this->entityManager->flush();
        $io->success(sprintf('Seconde étape de connexion retirée pour « %s » : ce compte se connecte avec son seul mot de passe.', $username));

        return Command::SUCCESS;
    }
}
