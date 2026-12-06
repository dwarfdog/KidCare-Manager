<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Course\Ai\CourseCatalogueTidier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:courses:tidy-catalogue', description: 'Range le catalogue avec Claude : sous-catégories, unités de comparaison, contenances, noms usuels harmonisés (appel payant).')]
final class CourseTidyCatalogueCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseCatalogueTidier $tidier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant du compte (tous les comptes par défaut)')
            ->addOption('family', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Ne ranger que cette famille (option répétable)')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Modèle à utiliser (celui des réglages par défaut)')
            ->addOption('pending', null, InputOption::VALUE_NONE, 'Ne ranger que ce qui ne l\'est pas encore (nouveaux produits)')
            ->addOption('contents', null, InputOption::VALUE_NONE, 'Ne demander que les contenances qui manquent : les sûres sont enregistrées, les autres proposées dans la page « Articles à compléter »')
            ->addOption('finish', null, InputOption::VALUE_NONE, 'Sans appel à Claude : seulement réunir les fiches devenues identiques et archiver les noms usuels vides')
            ->addOption('journal', null, InputOption::VALUE_REQUIRED, 'Fichier où écrire la liste des changements');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->getOption('finish') && !$this->tidier->isConfigured()) {
            $io->error('La recherche par Claude n\'est pas configurée : la variable CLAUDE_API_KEY est vide.');

            return Command::FAILURE;
        }
        $families = (array) $input->getOption('family');
        $journal = [];
        $users = $input->getOption('user') !== null ? array_filter([$this->users->find((int) $input->getOption('user'))]) : $this->users->findAll();
        /** @var User $user */
        foreach ($users as $user) {
            if ($input->getOption('finish')) {
                $finish = $this->tidier->finish($user);
                $io->success(sprintf('%d fiche(s) d\'article réunie(s), %d rapprochement(s) proposé(s).', $finish['merged'], $finish['proposed']));
                continue;
            }
            $summary = $this->tidier->tidy($user, $families !== [] ? $families : null, $input->getOption('model'), static function (string $line) use ($io, &$journal): void {
                $journal[] = $line;
                $io->writeln($line);
            }, (bool) $input->getOption('pending'), (bool) $input->getOption('contents'));
            foreach ($this->tidier->errors() as $error) {
                $io->warning($error);
            }
            if ($summary['awaiting'] > 0) {
                $io->note(sprintf('%d changement(s) de nom usuel proposé(s) par Claude attendent votre accord : Courses > Suivi > Journal de Claude.', $summary['awaiting']));
            }
            $io->success(sprintf(
                '%d famille(s) rangée(s) : %d nom(s) usuel(s) et %d article(s) vus, %d changement(s) de nom usuel proposé(s), %d article(s) nommé(s), %d article(s) rangé(s) en sous-catégorie, %d unité(s) de comparaison posée(s), %d contenance(s) complétée(s), %d contenance(s) proposée(s) à confirmer, %d fiche(s) d\'article réunie(s), %d rapprochement(s) proposé(s). %d demande(s) à Claude, %s jetons envoyés, %s reçus. Coût estimé : %s $.',
                $summary['families'], $summary['groups'], $summary['articles'], $summary['awaiting'], $summary['named'], $summary['filed'], $summary['units'], $summary['contents'], $summary['proposals'], $summary['articlesMerged'], $summary['proposed'],
                $summary['calls'], number_format($summary['inputTokens'], 0, ',', ' '), number_format($summary['outputTokens'], 0, ',', ' '), number_format($summary['cost'], 2, ',', ' ')
            ));
        }
        if ($input->getOption('journal') !== null) {
            file_put_contents((string) $input->getOption('journal'), implode(PHP_EOL, $journal) . PHP_EOL);
        }

        return Command::SUCCESS;
    }
}
