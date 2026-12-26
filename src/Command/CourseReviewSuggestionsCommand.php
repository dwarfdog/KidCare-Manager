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
 * Revoit les « Rapprochements proposés » encore en attente avec les regles en vigueur, et retire d'office ceux qu'elles
 * ne proposeraient plus (App\Service\Course\CourseSuggestionRules): une fiche archivee, deux marques donnees et
 * differentes, deux precisions donnees et differentes (deux gouts, deux parfums, deux tailles: ce sont deux
 * declinaisons, pas un doublon). Une paire qui porte le meme code-barres reste proposee; deux contenus connus et
 * differents aussi (la page les signale). Aucune IA, aucun appel exterieur; aucune fiche n'est reunie, archivee ni
 * modifiee: seules les propositions changent d'etat, et une paire retiree n'est plus jamais proposee.
 *
 *   php bin/console app:courses:review-suggestions --dry-run   montre ce qui serait retire, n'ecrit rien
 *   php bin/console app:courses:review-suggestions             retire ces propositions
 */
#[AsCommand(name: 'app:courses:review-suggestions', description: 'Retire des « Rapprochements proposés » en attente ceux que les règles d\'aujourd\'hui ne proposeraient plus (sans IA, sans toucher aux fiches).')]
final class CourseReviewSuggestionsCommand extends Command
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
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer ce qui serait retiré, sans rien écrire.')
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

        $total = 0;
        foreach ($users as $user) {
            foreach ($this->organizer->reviewPending($user, $dryRun) as $pair) {
                ++$total;
                $io->writeln(sprintf('%d. %s : %s.', $total, $dryRun ? 'Serait retirée' : 'Retirée', $pair['reason']));
                foreach (['reprise' => $pair['source'], 'gardée ' => $pair['target']] as $role => $product) {
                    $io->writeln(sprintf('     fiche %s : %s — %s (nom sur les tickets : « %s »)%s', $role, $this->articles->typeName($product) ?? 'sans type de produit', $this->articles->label($product), $this->articles->name($product), $product->isArchived() ? ' [archivée]' : ''));
                }
            }
        }
        $io->success($dryRun
            ? sprintf('%d proposition(s) en attente seraient retirées. Rien n\'a été écrit.', $total)
            : sprintf('%d proposition(s) en attente retirées. Aucune fiche n\'a été réunie, archivée ni modifiée.', $total));

        return Command::SUCCESS;
    }
}
