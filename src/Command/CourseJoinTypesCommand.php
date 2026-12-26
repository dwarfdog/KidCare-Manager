<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Course\CourseProductOrganizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reunit un type de produit dans un autre: tous ses articles passent sous le type d'arrivee (dont ils prennent la
 * famille, la sous-categorie et l'unite de comparaison), ses lignes de liste et ses prix du jour suivent, puis il est
 * archive. Meme traitement que renommer un type du nom d'un autre dans sa fiche. Le type est enregistre comme saisie
 * manuelle: le rangement automatique ne deplace pas ces articles.
 */
#[AsCommand(name: 'app:courses:join-types', description: 'Réunit un type de produit dans un autre, avec tous ses articles.')]
final class CourseJoinTypesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseProductOrganizer $organizer,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant du compte')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Nom du type de produit à réunir (il disparaît)')
            ->addOption('into', null, InputOption::VALUE_REQUIRED, 'Nom du type de produit qui le reçoit (il doit exister)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dire ce qui changerait, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $input->getOption('user') !== null ? $this->users->find((int) $input->getOption('user')) : null;
        if (!$user instanceof User) {
            $io->error('Compte introuvable : donnez --user.');

            return Command::FAILURE;
        }
        $from = $this->organizer->typeNamed($user, (string) $input->getOption('from'));
        $into = $this->organizer->typeNamed($user, (string) $input->getOption('into'));
        if ($from === null || $into === null || $from === $into) {
            $io->error('Il faut deux types de produit en service, différents : vérifiez --from et --into.');

            return Command::FAILURE;
        }
        $members = $this->organizer->members($from);
        $name = $this->organizer->groupName($into);
        $line = sprintf('« %s » (%d article(s)) rejoint « %s » (%d article(s))', $this->organizer->groupName($from), count($members), $name, count($this->organizer->members($into)));
        if ($input->getOption('dry-run')) {
            $io->note('Essai à blanc, rien n\'est écrit. ' . $line);

            return Command::SUCCESS;
        }
        foreach ($members as $product) {
            $this->organizer->assign($user, $product, $name);
            $this->entityManager->flush();
        }
        $this->entityManager->flush();
        $io->success($line . '.');

        return Command::SUCCESS;
    }
}
