<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseReceiptReviewService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rattache les categories de Courses fournies par defaut a leur categorie de la Banque (hygiene,
 * animaux, vetements...), au lieu de tout envoyer dans "Alimentation", et cree dans la Banque les
 * categories qui manquent. A lancer une fois sur une base creee avant decembre 2026; sans effet ensuite.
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
        private readonly CourseReceiptReviewService $reviewService,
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
                $receipts += $this->reviewService->reapplyAllCategories($user);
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
