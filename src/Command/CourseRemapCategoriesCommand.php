<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Course\CourseCategorySeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rattache les categories de Courses fournies par defaut a leur categorie de la Banque (hygiene,
 * animaux, vetements...), au lieu de tout envoyer dans "Alimentation", et cree dans la Banque les
 * categories qui manquent. A lancer une fois sur une base creee avant decembre 2026; sans effet ensuite.
 */
#[AsCommand(name: 'app:courses:remap-categories', description: 'Rattache les catégories de Courses à leur catégorie de la Banque.')]
final class CourseRemapCategoriesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseCategorySeeder $seeder,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach ($this->users->findAll() as $user) {
            $this->seeder->ensureForUser($user);
            foreach ($this->seeder->remap($user) as $change) {
                $io->writeln(sprintf('%s : « %s » -> « %s »%s', $change['category'], $change['from'], $change['to'], $change['created'] ? ' (catégorie créée dans la Banque)' : ''));
            }
        }
        $io->success('Catégories de Courses rattachées.');

        return Command::SUCCESS;
    }
}
