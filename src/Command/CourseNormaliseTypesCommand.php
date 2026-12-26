<?php

namespace App\Command;

use App\Entity\CourseProduct;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\UserRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseProductOrganizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * La famille et la sous-categorie se reglent sur le type de produit, pour tous ses articles. Cette commande aligne les
 * types dont les articles ne sont pas d'accord entre eux: tous prennent la famille (puis la sous-categorie) du plus
 * grand nombre; a egalite, celles de l'article le plus achete.
 *
 * Regles:
 *  - un article sans famille ne vote pas; la sous-categorie est choisie parmi celles de la famille retenue,
 *    et un article sans sous-categorie ne vote pas non plus (il recoit celle des autres);
 *  - seuls les articles en service des types en service sont concernes;
 *  - les tickets deja confirmes et leur repartition dans la Banque ne sont pas reecrits;
 *  - relancer la commande ne change plus rien une fois les types alignes.
 *
 *   php bin/console app:courses:normalise-types --dry-run   montre ce qui changerait, n'ecrit rien
 *   php bin/console app:courses:normalise-types             aligne
 */
#[AsCommand(name: 'app:courses:normalise-types', description: 'Aligne la famille et la sous-catégorie des articles de chaque type de produit sur celles de la majorité.')]
final class CourseNormaliseTypesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseReceiptLineRepository $lines,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseArticles $articles,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer ce qui changerait, sans rien écrire.')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Seulement ce compte (identifiant de connexion).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $users = $this->users->findAll();
        if (is_string($input->getOption('user')) && $input->getOption('user') !== '') {
            $user = $this->users->findOneBy(['username' => $input->getOption('user')]);
            if ($user === null) {
                $io->error('Compte introuvable : ' . $input->getOption('user'));

                return Command::FAILURE;
            }
            $users = [$user];
        }

        $types = 0;
        $moved = 0;
        $filed = 0;
        foreach ($users as $user) {
            $purchases = $this->lines->countConfirmedByProduct($user);
            foreach ($this->groups->findActiveForUser($user) as $group) {
                $members = $this->organizer->members($group);
                if (count($members) < 2) {
                    continue;
                }
                [$category, $sub] = CourseProductOrganizer::majority($members, $purchases);
                if ($category === null) {
                    continue;
                }
                $family = [];
                $subs = [];
                foreach ($members as $product) {
                    if ($product->getCategory() !== $category) {
                        $family[] = $product;
                    } elseif ($product->getSubcategory() !== $sub) {
                        $subs[] = $product;
                    }
                }
                if ($family === [] && $subs === []) {
                    continue;
                }
                ++$types;
                $moved += count($family);
                $filed += count($subs);
                $io->writeln(sprintf('<info>%s</info> (%d articles) → %s%s', $this->organizer->groupName($group), count($members), $category->getName(), $sub !== null ? ' › ' . $sub->getName() : ' › à ranger'));
                foreach ($family as $product) {
                    $io->writeln(sprintf('   famille : %s  [%s → %s]', $this->describe($product, $purchases), $product->getCategory()?->getName() ?? 'sans famille', $category->getName()));
                }
                foreach ($subs as $product) {
                    $io->writeln(sprintf('   sous-catégorie : %s  [%s → %s]', $this->describe($product, $purchases), $product->getSubcategory()?->getName() ?? 'à ranger', $sub?->getName() ?? 'à ranger'));
                }
                if (!$dryRun) {
                    $this->organizer->classify($members, $category, $sub);
                }
            }
        }
        if (!$dryRun) {
            $this->entityManager->flush();
        }
        if ($types === 0) {
            $io->success('Rien à aligner : dans chaque type de produit, tous les articles ont la même famille et la même sous-catégorie.');

            return Command::SUCCESS;
        }
        $summary = sprintf('%d type(s) de produit : %d article(s) changent de famille, %d de sous-catégorie seulement.', $types, $moved, $filed);
        $dryRun
            ? $io->note($summary . ' Rien n\'a été écrit (--dry-run).')
            : $io->success($summary . ' Les tickets déjà confirmés et la Banque n\'ont pas été modifiés.');

        return Command::SUCCESS;
    }

    /** @param array<int, int> $purchases */
    private function describe(CourseProduct $product, array $purchases): string
    {
        $bought = $purchases[(int) $product->getId()] ?? 0;

        return sprintf('%s (%s, %d achat%s)', $this->articles->label($product), $this->articles->name($product), $bought, $bought > 1 ? 's' : '');
    }
}
