<?php

namespace App\Command;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Course\CourseListLineMerger;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseTypeSuccession;
use App\Service\Course\CourseUnits;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lignes de liste de courses et prix du jour restes sur un type de produit qui n'a plus d'article
 * (« Hors catalogue : pas de prix »): ils passent au type ou ses articles sont alles, d'apres le journal de Claude et
 * le type actuel de ces articles (App\Service\Course\CourseTypeSuccession). Un seul type possible: il est applique.
 * Plusieurs, ou aucun: rien n'est choisi, la ligne est montree avec les types possibles (et a l'ecran, sur sa liste,
 * avec le choix a faire). Deux lignes d'une liste qui designent le meme produit dans la meme unite n'en font ensuite
 * plus qu'une (CourseListLineMerger). Aucune IA, aucun appel exterieur, aucun article modifie.
 *
 *   php bin/console app:courses:repair-list-lines --dry-run   montre ce qui serait fait (fait puis defait dans la base, sans rien y laisser)
 *   php bin/console app:courses:repair-list-lines             le fait
 */
#[AsCommand(name: 'app:courses:repair-list-lines', description: 'Rattache au bon type de produit les lignes de liste et les prix du jour restés sur un type sans article (sans IA ; ne choisit jamais entre plusieurs types).')]
final class CourseRepairListLinesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseTypeSuccession $succession,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseListLineMerger $lines,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer ce qui serait fait, sans rien écrire.')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Seulement ce compte (numéro du compte ou identifiant de connexion).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $users = $this->users->findAll();
        $wanted = $input->getOption('user');
        if (is_string($wanted) && $wanted !== '') {
            $user = ctype_digit($wanted) ? $this->users->find((int) $wanted) : null;
            $user ??= $this->users->findOneBy(['username' => $wanted]);
            if ($user === null) {
                $io->error('Compte introuvable : ' . $wanted);

                return Command::FAILURE;
            }
            $users = [$user];
        }

        // A blanc: tout est vraiment fait, puis defait. Ce qui est montre est donc exactement ce qui arriverait.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            [$done, $left, $merged] = $this->repair($io, $users, $dryRun);
            $dryRun ? $connection->rollBack() : $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();

            throw $error;
        }
        if ($dryRun) {
            $this->entityManager->clear();
        }
        $io->success(sprintf(
            '%s : %d ligne(s) de liste et %d prix du jour. À choisir par l\'utilisateur : %d ligne(s) et %d prix. Lignes réunies à une autre de la même liste : %d.%s',
            $dryRun ? 'Seraient rattachés' : 'Rattachés',
            $done['items'],
            $done['observations'],
            $left['items'],
            $left['observations'],
            $merged,
            $dryRun ? ' Rien n\'a été écrit.' : ''
        ));

        return Command::SUCCESS;
    }

    /**
     * @param iterable<User> $users
     *
     * @return array{0: array{items: int, observations: int}, 1: array{items: int, observations: int}, 2: int} rattaches, a choisir, lignes reunies
     */
    private function repair(SymfonyStyle $io, iterable $users, bool $dryRun): array
    {
        $done = ['items' => 0, 'observations' => 0];
        $left = ['items' => 0, 'observations' => 0];
        $merged = 0;
        foreach ($users as $user) {
            foreach ($this->succession->orphans($user) as $type) {
                $pointers = $this->succession->pointers($type);
                $destinations = $this->succession->destinations($user, $type);
                $io->writeln(sprintf('Type « %s » (n° %d, %s, sans article) : %d ligne(s) de liste, %d prix du jour', $this->organizer->groupName($type), $type->getId(), $type->isArchived() ? 'archivé' : 'en service', count($pointers['items']), count($pointers['observations'])));
                foreach ($this->entityManager->getRepository(CourseShoppingListItem::class)->findBy(['id' => $pointers['items']], ['id' => 'ASC']) as $item) {
                    $io->writeln(sprintf('     ligne n° %d, liste n° %d : %s × %s', $item->getId(), $item->getShoppingList()?->getId(), $this->organizer->groupName($type), CourseUnits::quantity($item->getDesiredQuantity(), $item->getUnit()) . ($item->getUnit() === CourseProduct::UNIT_PIECE ? ' pièce(s)' : '')));
                }
                $names = array_map(fn (array $one): string => sprintf('« %s » (n° %d, %d article(s) venus de là)', $one['type'] !== null ? $this->organizer->groupName($one['type']) : 'article sans type', ($one['type'] ?? $one['product'])->getId(), $one['articles']), $destinations);
                $one = count($destinations) === 1 && $destinations[0]['type'] !== null;
                foreach (array_keys($done) as $key) {
                    if ($one) {
                        $done[$key] += count($pointers[$key]);
                    } else {
                        $left[$key] += count($pointers[$key]);
                    }
                }
                if (!$one) {
                    $io->writeln('     -> À CHOISIR, rien n\'est fait. ' . ($names === [] ? 'Aucun type en service ne reprend ses articles.' : 'Types possibles : ' . implode(' ; ', $names)));
                    continue;
                }
                ['journal' => $journal, 'lines' => $events] = $this->succession->repoint($user, $type, $destinations[0]['type']);
                $io->writeln(sprintf('     -> %s %s%s', $dryRun ? 'passerait à' : 'passé à', $names[0], $journal !== null && !$dryRun ? sprintf(' ; annuler le changement n° %d du journal le rendra', $journal) : ''));
                $merged += $this->tell($io, $events, $dryRun, true);
            }
            $merged += $this->tell($io, $this->lines->merge($user), $dryRun);
        }

        return [$done, $left, $merged];
    }

    /**
     * Dit les lignes reunies, et celles du meme produit qui restent a deux.
     *
     * @param list<array{result: string, list: int, name: string, kept: int, other: int, quantity: string}> $events
     *
     * @return int le nombre de lignes reunies a une autre
     */
    private function tell(SymfonyStyle $io, array $events, bool $dryRun, bool $mergedOnly = false): int
    {
        $merged = 0;
        foreach ($events as $event) {
            $where = sprintf('Liste n° %d, « %s », lignes n° %d et n° %d', $event['list'], $event['name'], $event['kept'], $event['other']);
            if ($event['result'] === CourseListLineMerger::MERGED) {
                ++$merged;
                $io->writeln(sprintf('%s : %s une seule ligne (n° %d), quantité %s', $where, $dryRun ? 'deviendraient' : 'devenues', $event['kept'], $event['quantity']));
            } elseif (!$mergedOnly) {
                $io->writeln(sprintf('%s : gardées toutes les deux, %s', $where, $event['result'] === CourseListLineMerger::OTHER_UNIT ? 'les unités sont différentes' : 'l\'une est déjà prise et l\'autre non'));
            }
        }

        return $merged;
    }
}
