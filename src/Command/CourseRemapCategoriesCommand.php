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
 * Rattache a leur categorie de la Banque (hygiene, animaux, vetements...) les categories de Courses
 * fournies par defaut qui n'en ont pas, ou dont la categorie de la Banque a ete archivee, et cree dans la
 * Banque les categories qui manquent. Depuis le 04/12/2026, une famille deja rattachee a une categorie en
 * service n'est plus deplacee, meme si ce n'est pas celle par defaut: un rattachement choisi a la main sur
 * l'ecran des familles est donc garde. (Avant, la commande remettait le defaut partout.)
 *
 * Quand un rattachement change, la repartition par categorie des operations des tickets deja confirmes
 * est refaite: sans cela, la Banque gardait l'ancienne categorie pour tout le passe.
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
        foreach ($this->users->findAll() as $user) {
            $this->seeder->ensureForUser($user);
            $changes = $this->seeder->remap($user);
            foreach ($changes as $change) {
                $io->writeln(sprintf('%s : « %s » -> « %s »%s', $change['category'], $change['from'], $change['to'], $change['created'] ? ' (catégorie créée dans la Banque)' : ''));
            }
            if ($changes !== []) {
                $changed += count($changes);
                $receipts += $this->follower->reapplyAllCategories($user);
                foreach ($this->follower->notices() as $notice) {
                    $io->warning($notice);
                }
                $this->entityManager->flush();
            }
        }
        if ($changed === 0) {
            $io->success('Aucun rattachement à changer : rien n\'a été modifié.');

            return Command::SUCCESS;
        }
        $io->success(sprintf('%d catégorie(s) de Courses rattachée(s) ; répartition refaite sur les opérations de %d ticket(s) confirmé(s).', $changed, $receipts));

        return Command::SUCCESS;
    }
}
