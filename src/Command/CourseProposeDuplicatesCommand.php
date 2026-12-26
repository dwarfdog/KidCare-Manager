<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseProductOrganizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Cherche dans le catalogue les articles crees deux fois parce que le libelle du ticket a ete lu ou ecrit autrement
 * (« GT YORRE EAU GAZEU.. » et « ST YORRE EAU GAZEU.. »), et les propose sur la page « Rapprochements proposés ».
 * Aucune IA, aucun appel exterieur; rien n'est reuni: chaque paire est a accepter ou a refuser sur cette page.
 *
 * Regles (App\Service\Course\CourseDuplicateFinder): meme enseigne et libelles presque identiques, ou meme type de
 * produit et libelles proches; jamais deux contenus, deux marques ou deux precisions differents. Relancer la commande
 * ne repropose ni une paire deja proposee, ni une paire deja refusee.
 *
 *   php bin/console app:courses:propose-duplicates --dry-run   montre ce qui serait propose, n'ecrit rien
 *   php bin/console app:courses:propose-duplicates             enregistre les propositions
 */
#[AsCommand(name: 'app:courses:propose-duplicates', description: 'Propose de réunir les articles du catalogue que leurs libellés de ticket rapprochent (sans IA, sans rien réunir).')]
final class CourseProposeDuplicatesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseArticles $articles,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer ce qui serait proposé, sans rien écrire.')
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

        $total = 0;
        foreach ($users as $user) {
            $proposed = $this->organizer->proposeDuplicates($user, $dryRun);
            $total += count($proposed);
            foreach ($proposed as $index => $pair) {
                $io->writeln(sprintf('%d. %s', $index + 1, $pair['reason']));
                foreach (['gardée ' => $pair['target'], 'reprise' => $pair['source']] as $role => $product) {
                    $io->writeln(sprintf('     fiche %s : %s — %s (nom sur les tickets : « %s »)', $role, $this->articles->typeName($product) ?? 'sans type de produit', $this->articles->label($product), $this->articles->name($product)));
                }
            }
        }
        $io->success($dryRun
            ? sprintf('%d rapprochement(s) seraient proposés. Rien n\'a été écrit.', $total)
            : sprintf('%d rapprochement(s) proposés : à examiner sur la page « Rapprochements proposés ». Aucune fiche n\'a été réunie.', $total));

        return Command::SUCCESS;
    }
}
