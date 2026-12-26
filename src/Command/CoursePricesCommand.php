<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Course\CoursePriceObservationWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Releve des prix (course_price_observation): verifie qu'il concorde avec les tickets confirmes et les offres saisies,
 * ou le refait.
 *
 * L'application tient ce releve a jour seule. Cette commande sert de controle (apres une restauration, une intervention
 * a la main dans la base) et de reparation.
 *
 *   php bin/console app:courses:prices             verifie, n'ecrit rien; code de retour 1 s'il y a un ecart
 *   php bin/console app:courses:prices --rebuild   refait les prix des tickets et des offres
 */
#[AsCommand(name: 'app:courses:prices', description: 'Vérifie ou refait le relevé des prix à partir des tickets confirmés et des offres.')]
final class CoursePricesCommand extends Command
{
    public function __construct(
        private readonly CoursePriceObservationWriter $writer,
        private readonly UserRepository $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Refaire les prix « ticket » et « offre » (les prix vus en rayon, publics et du web ne sont pas touchés).')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Seulement ce compte (identifiant de connexion).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = null;
        if (is_string($input->getOption('user')) && $input->getOption('user') !== '') {
            $user = $this->users->findOneBy(['username' => $input->getOption('user')]);
            if ($user === null) {
                $io->error('Compte introuvable : ' . $input->getOption('user'));

                return Command::FAILURE;
            }
            $userId = (int) $user->getId();
        }

        if ($input->getOption('rebuild')) {
            $written = $this->writer->rebuild($userId);
            $io->success(sprintf('Relevé refait : %d prix de tickets, %d prix d\'offres.', $written['tickets'], $written['offers']));
        }

        $differences = $this->writer->drift($userId);
        if ($differences === []) {
            $io->success('Le relevé des prix concorde avec les tickets confirmés et les offres.');

            return Command::SUCCESS;
        }
        foreach (array_slice($differences, 0, 40) as $difference) {
            $io->writeln(' - ' . $difference);
        }
        if (count($differences) > 40) {
            $io->writeln(sprintf(' … et %d autre(s)', count($differences) - 40));
        }
        $io->error(sprintf('%d écart(s) entre le relevé et les tickets. Pour le refaire : app:courses:prices --rebuild', count($differences)));

        return Command::FAILURE;
    }
}
