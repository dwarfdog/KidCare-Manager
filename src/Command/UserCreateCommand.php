<?php

namespace App\Command;

use App\Entity\User;
use App\Security\AdminAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Cree un compte depuis le serveur. L'inscription par l'ecran est fermee par defaut (REGISTRATION_OPEN):
 * c'est la facon normale d'ouvrir un compte. Le compte est simple; il devient administrateur a sa
 * connexion si son login est dans ADMIN_ACCOUNT.
 */
#[AsCommand(name: 'app:user:create', description: 'Crée un compte (l\'inscription par l\'écran est fermée par défaut).')]
final class UserCreateCommand extends Command
{
    /** La meme longueur minimale que l'ecran d'inscription. */
    private const MIN_PASSWORD = 8;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
        private readonly AdminAccounts $admins,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('username', InputArgument::REQUIRED, 'Identifiant de connexion, tel qu\'il sera tapé (majuscules comprises).')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Adresse e-mail du compte (facultative).')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Mot de passe. Sans cette option, il est demandé sans être affiché (recommandé : il ne reste pas dans l\'historique des commandes).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $username = trim((string) $input->getArgument('username'));
        if ($username === '') {
            $io->error('L\'identifiant est vide.');

            return Command::FAILURE;
        }

        $password = $input->getOption('password');
        if ($password === null) {
            if (!$input->isInteractive()) {
                $io->error('Sans terminal pour le demander, le mot de passe se donne par --password.');

                return Command::FAILURE;
            }
            $password = (string) $io->askHidden('Mot de passe (au moins ' . self::MIN_PASSWORD . ' caractères)');
            if ($password !== (string) $io->askHidden('Le même, une seconde fois')) {
                $io->error('Les deux saisies sont différentes. Rien n\'a été créé.');

                return Command::FAILURE;
            }
        }
        $password = (string) $password;
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            $io->error('Le mot de passe doit contenir au moins ' . self::MIN_PASSWORD . ' caractères. Rien n\'a été créé.');

            return Command::FAILURE;
        }

        $email = trim((string) $input->getOption('email'));
        $user = (new User())->setUsername($username)->setEmail($email !== '' ? $email : null);
        // Un compte ouvert a la main par la personne qui tient le serveur n'a pas d'e-mail a confirmer.
        $user->setEmailVerified(true);
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        if ($email !== '' && filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            $io->error('L\'adresse e-mail n\'est pas valide. Rien n\'a été créé.');

            return Command::FAILURE;
        }
        $errors = $this->validator->validate($user);
        if (count($errors) > 0) {
            foreach ($errors as $error) {
                $io->error((string) $error->getMessage());
            }
            $io->writeln('Rien n\'a été créé.');

            return Command::FAILURE;
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('Compte « %s » créé.', $username));
        $io->writeln($this->admins->isListed($user)
            ? 'Ce login est dans ADMIN_ACCOUNT : le compte deviendra administrateur à sa première connexion.'
            : 'C\'est un compte simple. Pour en faire un administrateur, ajoutez son login à ADMIN_ACCOUNT : il le deviendra à sa prochaine connexion.');

        return Command::SUCCESS;
    }
}
