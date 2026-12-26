<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSubcategoryRepository;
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
 * Range un type de produit, avec tous ses articles, dans une famille (et une sous-categorie): meme traitement que dans
 * la fiche du type. Le classement est enregistre comme saisie manuelle: les traitements automatiques ne le remplacent
 * pas. Les tickets deja confirmes ne sont pas reecrits.
 */
#[AsCommand(name: 'app:courses:file-type', description: 'Range un type de produit et tous ses articles dans une famille et une sous-catégorie.')]
final class CourseFileTypeCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
        private readonly CourseProductOrganizer $organizer,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant du compte')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Nom du type de produit')
            ->addOption('family', null, InputOption::VALUE_REQUIRED, 'Nom de la famille d\'arrivée')
            ->addOption('subcategory', null, InputOption::VALUE_REQUIRED, 'Nom de la sous-catégorie d\'arrivée (aucune si omis)')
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
        $group = $this->organizer->typeNamed($user, (string) $input->getOption('type'));
        if ($group === null) {
            $io->error(sprintf('Aucun type de produit en service ne s\'appelle « %s ».', (string) $input->getOption('type')));

            return Command::FAILURE;
        }
        $category = null;
        foreach ($this->categories->findActiveForUser($user) as $candidate) {
            if (mb_strtolower($candidate->getName()) === mb_strtolower(trim((string) $input->getOption('family')))) {
                $category = $candidate;
            }
        }
        if ($category === null) {
            $io->error(sprintf('Aucune famille ne s\'appelle « %s ».', (string) $input->getOption('family')));

            return Command::FAILURE;
        }
        $sub = null;
        if ($input->getOption('subcategory') !== null) {
            foreach ($this->subcategories->findActiveForUser($user) as $candidate) {
                if ($candidate->getCategory() === $category && mb_strtolower($candidate->getName()) === mb_strtolower(trim((string) $input->getOption('subcategory')))) {
                    $sub = $candidate;
                }
            }
            if ($sub === null) {
                $io->error(sprintf('La famille « %s » n\'a pas de sous-catégorie « %s ».', $category->getName(), (string) $input->getOption('subcategory')));

                return Command::FAILURE;
            }
        }
        $members = $this->organizer->members($group);
        [$before, $beforeSub] = CourseProductOrganizer::majority($members);
        $line = sprintf('« %s » (%d article(s)) : %s › %s  →  %s › %s', $this->organizer->groupName($group), count($members),
            $before?->getName() ?? 'sans famille', $beforeSub?->getName() ?? 'sans sous-catégorie', $category->getName(), $sub?->getName() ?? 'sans sous-catégorie');
        if ($input->getOption('dry-run')) {
            $io->note('Essai à blanc, rien n\'est écrit. ' . $line);

            return Command::SUCCESS;
        }
        $changed = $this->organizer->classify($members, $category, $sub, true);
        $this->entityManager->flush();
        $io->success(sprintf('%s. %d article(s) déplacé(s).', $line, $changed));

        return Command::SUCCESS;
    }
}
