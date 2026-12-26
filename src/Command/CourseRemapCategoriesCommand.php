<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductCategoryFollower;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rattache a leur categorie de la Banque (hygiene, animaux, vetements...) les familles de Courses fournies dont la
 * categorie est archivee, lorsque la categorie attendue existe sous son nom. Sur un compte deja initialise, aucune
 * categorie n'est creee dans la Banque: les familles sans categorie attendue sont nommees dans la sortie. Une famille
 * rattachee a une categorie active, meme differente de celle par defaut, est exclue du traitement.
 *
 * Quand un rattachement change, la repartition par categorie des operations des tickets confirmes de ces familles est
 * refaite. Une operation verifiee, une repartition modifiee dans la Banque ou deja gardee lors d'un changement
 * precedent est laissee telle quelle et nommee dans la sortie (CourseProductCategoryFollower::reapplyFamilies).
 */
#[AsCommand(name: 'app:courses:remap-categories', description: 'Rattache les catégories de Courses à leur catégorie de la Banque.')]
final class CourseRemapCategoriesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseCategorySeeder $seeder,
        private readonly CourseProductCategoryFollower $follower,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $changed = 0;
        $receipts = 0;
        $left = [];
        $pending = [];
        foreach ($this->users->findAll() as $user) {
            $this->seeder->ensureForUser($user);
            $changes = $this->seeder->remap($user);
            foreach ($changes as $change) {
                $io->writeln(sprintf('%s : « %s » -> « %s »', $change['category'], $change['from'], $change['to']));
            }
            $left = [...$left, ...array_map(static fn (string $name): string => sprintf('« %s » (compte n° %d)', $name, (int) $user->getId()), $this->seeder->unattached($user))];
            $pending = [...$pending, ...$this->seeder->pendingNotices($user)];
            if ($changes !== []) {
                $changed += count($changes);
                $receipts += $this->follower->reapplyFamilies($user, $changes);
                foreach ($this->follower->notices() as $notice) {
                    $io->warning($notice);
                }
                $this->entityManager->flush();
            }
        }
        foreach ($pending as $notice) {
            $io->warning($notice);
        }
        if ($left !== []) {
            $io->warning(sprintf('Famille(s) sans catégorie de la Banque en service, que cette commande ne sait pas rattacher : %s. À choisir dans Courses, « Familles et sous-catégories ».', implode(', ', $left)));
        }
        if ($changed === 0) {
            $io->success('Aucun rattachement à changer : rien n\'a été modifié.');

            return Command::SUCCESS;
        }
        $io->success(sprintf('%d catégorie(s) de Courses rattachée(s) ; répartition refaite sur les opérations de %d ticket(s) confirmé(s) de ces familles.', $changed, $receipts));

        return Command::SUCCESS;
    }
}
