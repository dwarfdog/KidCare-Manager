<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseTidyBatch;
use App\Service\Course\CourseQueue;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sans option, ou avec --user, --family et --model seulement: rangement complet, envoye par lot (moitie prix, resultat
 * differe, voir CourseTidyBatch). --pending, --contents, --dry-run et --cache repondent tout de suite, au prix
 * ordinaire.
 *
 * --dry-run n'ecrit rien dans le catalogue mais envoie les demandes: la premiere ligne affichee le dit, avec leur nombre.
 * --sans-envoi ne contacte aucun service et n'ecrit rien: les demandes sont preparees, comptees et listees.
 */
#[AsCommand(name: 'app:courses:tidy-catalogue', description: 'Range le catalogue avec Claude : sous-catégories, unités de comparaison, contenus des paquets, types de produit harmonisés (appel payant).')]
final class CourseTidyCatalogueCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseCatalogueTidier $tidier,
        private readonly CourseTidyBatch $batch,
        private readonly CourseQueue $queue,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant du compte (tous les comptes par défaut)')
            ->addOption('family', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Ne ranger que cette famille (option répétable)')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Modèle à utiliser (celui des réglages par défaut)')
            ->addOption('pending', null, InputOption::VALUE_NONE, 'Ne ranger que ce qui ne l\'est pas encore (nouveaux articles)')
            ->addOption('contents', null, InputOption::VALUE_NONE, 'Ne demander que les contenus qui manquent : les sûrs sont enregistrés, les autres proposés dans la page « Articles à compléter »')
            ->addOption('finish', null, InputOption::VALUE_NONE, 'Sans appel à Claude : seulement réunir les fiches devenues identiques et archiver les types de produit vides')
            ->addOption('collect', null, InputOption::VALUE_NONE, 'Reprendre tout de suite les rangements complets envoyés par lot, sans attendre app:courses:read')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Essai à blanc : dire ce que Claude propose, sans rien changer au catalogue. ATTENTION, cet essai ENVOIE les demandes à Claude : elles sont payées et comptées dans le budget, sauf si la réponse est déjà dans --cache (pour ne rien envoyer : --sans-envoi). Avec --finish : dire combien de fiches seraient réunies, sans rien écrire ni envoyer')
            ->addOption('sans-envoi', null, InputOption::VALUE_NONE, 'Ne rien envoyer et ne rien écrire : lister les demandes qui partiraient chez Claude avec les autres options données (aucun coût)')
            ->addOption('cache', null, InputOption::VALUE_REQUIRED, 'Dossier où garder la réponse de chaque demande : la même demande refaite n\'est pas payée deux fois (essai à blanc, puis application). Libellés en clair : à effacer ensuite')
            ->addOption('cached-only', null, InputOption::VALUE_NONE, 'Avec --cache : ne rien demander à Claude, n\'appliquer que les réponses déjà gardées (aucun coût)')
            ->addOption('journal', null, InputOption::VALUE_REQUIRED, 'Fichier où écrire la liste des changements (pas pour un rangement complet par lot : ils sont au Journal de Claude)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('collect') && $input->getOption('dry-run')) {
            $io->error('--collect applique les réponses reçues : il ne se combine pas avec --dry-run. Rien n\'a été fait.');

            return Command::FAILURE;
        }
        $withoutSending = (bool) $input->getOption('sans-envoi');
        if ($withoutSending && ($input->getOption('collect') || $input->getOption('finish'))) {
            $io->error($input->getOption('collect')
                ? '--collect interroge Claude pour reprendre les réponses : il ne se combine pas avec --sans-envoi. Rien n\'a été fait.'
                : '--finish n\'envoie jamais rien à Claude : pour un essai sans rien écrire, utilisez --finish --dry-run. Rien n\'a été fait.');

            return Command::FAILURE;
        }
        if (!$withoutSending && !$input->getOption('finish') && !$input->getOption('cached-only') && !$this->tidier->isConfigured()) {
            $io->error('La recherche par Claude n\'est pas configurée : la variable CLAUDE_API_KEY est vide.');

            return Command::FAILURE;
        }
        if ($input->getOption('collect')) {
            $applied = $this->batch->advanceAll();
            foreach ($this->batch->errors() as $error) {
                $io->warning($error);
            }
            $io->success(sprintf('%d réponse(s) appliquée(s). L\'état est dans Courses > Suivi > Journal de Claude.', $applied));

            return Command::SUCCESS;
        }
        $families = (array) $input->getOption('family');
        $journal = [];
        $byBatch = array_filter(array_map($input->getOption(...), ['pending', 'contents', 'finish', 'dry-run', 'cache', 'cached-only'])) === [];
        $failed = false;
        $users = $input->getOption('user') !== null ? array_filter([$this->users->find((int) $input->getOption('user'))]) : $this->users->findAll();
        if ($withoutSending) {
            return $this->listRequests($io, $this->requests($input, $users));
        }
        if (!$input->getOption('finish') && !$input->getOption('cached-only')) {
            $count = array_sum(array_map(count(...), $this->requests($input, $users)));
            $io->writeln($count === 0 ? 'Aucune demande à envoyer à Claude.' : FrenchCount::format('Cette commande envoie %d demande(s) à Claude (payante(s))', $count)
                . ($input->getOption('dry-run') ? ' ; --dry-run n\'écrit rien dans le catalogue mais envoie. Pour ne rien envoyer : --sans-envoi.' : '.'));
        }
        // Les comptes sont relus: le comptage a vide la memoire de Doctrine.
        foreach (array_map(static fn (User $user): int => (int) $user->getId(), $users) as $userId) {
            $user = $this->users->find($userId) ?? throw new \LogicException('Compte introuvable : ' . $userId);
            if ($input->getOption('finish')) {
                $finish = $this->finish((int) $user->getId(), (bool) $input->getOption('dry-run'));
                $io->success($input->getOption('dry-run')
                    ? sprintf('ESSAI À BLANC, rien n\'a été écrit. %d fiche(s) d\'article seraient réunie(s), %d rapprochement(s) seraient proposé(s).', $finish['merged'], $finish['proposed'])
                    : sprintf('%d fiche(s) d\'article réunie(s), %d rapprochement(s) proposé(s).', $finish['merged'], $finish['proposed']));
                continue;
            }
            if ($byBatch) {
                $failed = !$this->send($io, $user, $families !== [] ? $families : null, $input->getOption('model')) || $failed;
                continue;
            }
            // Le meme verrou que la recherche des articles, qui range elle aussi: les memes articles ne partent pas
            // deux fois.
            $lock = $this->queue->taskLock('research_' . (int) $user->getId());
            if (!$lock->acquire()) {
                $io->warning(sprintf('Compte %d : une recherche ou un rangement par Claude est déjà en cours, rien n\'a été demandé.', (int) $user->getId()));
                continue;
            }
            try {
                $summary = $this->tidier->tidy($user, $families !== [] ? $families : null, $input->getOption('model'), static function (string $line) use ($io, &$journal): void {
                    $journal[] = $line;
                    $io->writeln($line);
                }, (bool) $input->getOption('pending'), (bool) $input->getOption('contents'), (bool) $input->getOption('dry-run'), $input->getOption('cache'), (bool) $input->getOption('cached-only'));
            } finally {
                $lock->release();
            }
            foreach ($this->tidier->errors() as $error) {
                $io->warning($error);
            }
            if ($summary['awaiting'] > 0) {
                $io->note(sprintf('%d changement(s) de type de produit proposé(s) par Claude attendent votre accord : Courses > Suivi > Journal de Claude.', $summary['awaiting']));
            }
            $io->success(sprintf(
                '%s%d famille(s) rangée(s) : %d type(s) de produit et %d article(s) vus, %d type(s) renommé(s), %d article(s) passé(s) sous un autre type, %d article(s) sans type rangé(s), %d précision(s) et %d marque(s) posée(s), %d article(s) rangé(s) en sous-catégorie, %d unité(s) de comparaison posée(s), %d contenu(s) complété(s), %d contenu(s) proposé(s) à reprendre, %d fiche(s) d\'article réunie(s), %d rapprochement(s) proposé(s). %d demande(s) à Claude (%d réponse(s) reprise(s) du dossier --cache, non payées), %s jetons envoyés, %s reçus. Coût estimé : %s $.',
                $input->getOption('dry-run') ? 'ESSAI À BLANC, rien n\'a été écrit. ' : '',
                $summary['families'], $summary['groups'], $summary['articles'], $summary['renamed'], $summary['moved'], $summary['named'], $summary['precisions'], $summary['brands'], $summary['filed'], $summary['units'], $summary['contents'], $summary['proposals'], $summary['articlesMerged'], $summary['proposed'],
                $summary['calls'], $summary['cached'], number_format($summary['inputTokens'], 0, ',', ' '), number_format($summary['outputTokens'], 0, ',', ' '), number_format($summary['cost'], 2, ',', ' ')
            ));
        }
        if ($byBatch) {
            return $failed ? Command::FAILURE : Command::SUCCESS;
        }
        if ($input->getOption('journal') !== null) {
            file_put_contents((string) $input->getOption('journal'), implode(PHP_EOL, $journal) . PHP_EOL);
        }

        return Command::SUCCESS;
    }

    /**
     * Reunit les fiches identiques d'un compte. A blanc: tout est vraiment fait, puis defait dans la base; ce qui est dit
     * est donc exactement ce qui arriverait.
     *
     * @return array{merged: int, proposed: int}
     */
    private function finish(int $userId, bool $dryRun): array
    {
        $user = $this->users->find($userId) ?? throw new \LogicException('Compte introuvable : ' . $userId);
        if (!$dryRun) {
            return $this->tidier->finish($user);
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            return $this->tidier->finish($user);
        } finally {
            $connection->rollBack();
            $this->entityManager->clear();
        }
    }

    /**
     * Les demandes qui partiraient avec ces options, par compte. Elles sont preparees comme pour un envoi, avec
     * l'interdiction de rien demander: chacune sans reponse gardee est rendue par le rangement comme une remarque, qui
     * commence par sa famille et sa partie. Un rangement reel cree d'abord les sous-categories qui manquent: ici elles le
     * sont aussi, puis defaites dans la base, pour que le compte soit le meme.
     *
     * @param array<User> $users
     *
     * @return array<int, list<string>> numero du compte => famille, et partie d'une grande famille
     */
    private function requests(InputInterface $input, array $users): array
    {
        $families = (array) $input->getOption('family');
        $requests = [];
        $connection = $this->entityManager->getConnection();
        foreach (array_map(static fn (User $user): int => (int) $user->getId(), $users) as $userId) {
            $user = $this->users->find($userId) ?? throw new \LogicException('Compte introuvable : ' . $userId);
            $connection->beginTransaction();
            try {
                if (!$input->getOption('dry-run')) {
                    $this->tidier->plan($user);
                    $this->entityManager->flush();
                }
                $this->tidier->tidy($user, $families !== [] ? $families : null, $input->getOption('model'), null, (bool) $input->getOption('pending'), (bool) $input->getOption('contents'), true, $input->getOption('cache'), true);
                $requests[$userId] = array_map(static fn (string $missing): string => explode(' : ', $missing, 2)[0], $this->tidier->errors());
            } finally {
                $connection->rollBack();
                $this->entityManager->clear();
            }
        }

        return $requests;
    }

    /** @param array<int, list<string>> $requests */
    private function listRequests(SymfonyStyle $io, array $requests): int
    {
        $io->writeln('--sans-envoi : rien n\'est envoyé à Claude, rien n\'est écrit.');
        foreach ($requests as $userId => $names) {
            foreach ($names as $name) {
                $io->writeln(sprintf('Compte %d : %s', $userId, $name));
            }
        }
        $count = array_sum(array_map(count(...), $requests));
        $io->success($count === 0 ? 'Aucune demande ne partirait.' : FrenchCount::format('%d demande(s) payante(s) {partirait|partiraient} chez Claude avec ces options, sans --sans-envoi.', $count));

        return Command::SUCCESS;
    }

    /** @param list<string>|null $families */
    private function send(SymfonyStyle $io, User $user, ?array $families, ?string $model): bool
    {
        try {
            $this->batch->start($user, $families, $model);
        } catch (CourseAiException $exception) {
            $io->error(sprintf('Compte %d : %s', (int) $user->getId(), $exception->getMessage()));

            return false;
        }
        foreach ($this->batch->errors() as $error) {
            $io->warning($error);
        }
        $run = $this->batch->latest($user);
        if ($run === null || !$run['open']) {
            $io->error('Rien n\'a été envoyé. Le détail est dans Courses > Suivi > Journal de Claude.');

            return false;
        }
        if (!array_filter($run['requests'], static fn (array $request): bool => $request['sentAt'] !== null)) {
            $io->note(sprintf('Compte %d : le rangement est prêt, mais rien n\'est encore parti.', (int) $user->getId()));

            return true;
        }
        $io->success(sprintf(
            'Compte %d : rangement complet envoyé à Claude par lot, à moitié prix (%d demande(s), dont %d déjà partie(s)). Résultat attendu sous 1 h le plus souvent, 24 h au plus%s. L\'application le reprend d\'elle-même ; l\'état et l\'annulation sont dans Courses > Suivi > Journal de Claude.',
            (int) $user->getId(), $run['total'], count(array_filter($run['requests'], static fn (array $request): bool => $request['sentAt'] !== null)),
            $run['successive'] ? ', pour chacun des envois successifs des grandes familles' : ''
        ));

        return true;
    }
}
