<?php

namespace App\Command;

use App\Entity\CourseAiUsage;
use App\Entity\User;
use App\Repository\CourseProductRepository;
use App\Repository\UserRepository;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\CourseQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recherche par Claude des produits du catalogue qui ne l'ont jamais ete (type de produit, marque, categorie,
 * fiche ouverte et photo), puis rangement du catalogue. Lancee par l'application apres un ticket quand
 * la recherche automatique est active (option --auto: tant que le budget Claude du compte le permet); a la main
 * pour un rattrapage, ou pour un essai sur quelques produits (--limit, --spread, --model).
 */
#[AsCommand(name: 'app:courses:research-products', description: 'Recherche avec Claude les articles des Courses jamais recherchés.')]
final class CourseResearchProductsCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseProductRepository $products,
        private readonly CourseProductResearcher $researcher,
        private readonly CourseCatalogueTidier $tidier,
        private readonly CourseQueue $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant (numéro) de l\'utilisateur ; inutile s\'il n\'y en a qu\'un.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre d\'articles au plus.')
            ->addOption('spread', null, InputOption::VALUE_NONE, 'Avec --limit : un échantillon qui parcourt les enseignes à tour de rôle.')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Modèle à utiliser à la place de celui des réglages (claude-opus-5-6, claude-sonnet-5-6, claude-opus-5-5, claude-sonnet-5-5, claude-haiku-5-5, claude-fable-5-2 ou claude-fable-5-1).')
            ->addOption('product', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Identifiant public d\'un article à rechercher, même déjà recherché (option répétable).')
            ->addOption('auto', null, InputOption::VALUE_NONE, 'Recherche automatique : seulement si elle est active dans les réglages, et tant que le budget Claude du compte le permet.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->researcher->isConfigured()) {
            $io->warning('La clé de l\'API Claude (CLAUDE_API_KEY) n\'est pas posée : aucune recherche.');

            return Command::SUCCESS;
        }
        $all = $this->users->findAll();
        $user = $input->getOption('user') !== null ? $this->users->find((int) $input->getOption('user')) : (count($all) === 1 ? $all[0] : null);
        if ($user === null) {
            $io->error('Utilisateur introuvable : précisez --user quand il y en a plusieurs.');

            return Command::FAILURE;
        }
        // Une seule recherche payante a la fois par compte: cette commande, l'ouvrier de la file qui la lance, et le
        // bouton d'une fiche.
        $lock = $this->queue->taskLock('research_' . (int) $user->getId());
        if (!$lock->acquire()) {
            $io->warning('Une recherche ou un rangement par Claude est déjà en cours pour ce compte : rien n\'a été demandé.');

            return Command::SUCCESS;
        }
        try {
            return $this->research($input, $io, $user);
        } finally {
            $lock->release();
        }
    }

    private function research(InputInterface $input, SymfonyStyle $io, User $user): int
    {
        $limit = $input->getOption('limit') !== null ? max(1, (int) $input->getOption('limit')) : null;
        $auto = (bool) $input->getOption('auto');
        if ($auto) {
            $allowance = $this->researcher->automaticAllowance($user);
            if ($allowance === 0) {
                $io->writeln('Recherche automatique éteinte, ou budget Claude du compte fermé ou épuisé : rien à faire.');

                return Command::SUCCESS;
            }
            $limit = min($limit ?? $allowance, $allowance);
        }
        $chosen = [];
        foreach ((array) $input->getOption('product') as $publicId) {
            $product = $this->products->findOneForUserByPublicId($user, (string) $publicId);
            if ($product === null) {
                $io->error('Article introuvable : ' . $publicId);

                return Command::FAILURE;
            }
            $chosen[] = $product;
        }
        $products = $chosen !== [] ? $chosen : $this->researcher->pending($user, $limit, (bool) $input->getOption('spread'));
        $aside = $chosen === [] ? $this->researcher->setAside($user) : null;
        if ($aside !== null) {
            $io->warning($aside);
        }
        if ($products === []) {
            $io->writeln('Aucun article à rechercher.');

            return Command::SUCCESS;
        }

        $io->writeln(sprintf('%d article(s) à rechercher.', count($products)));
        $summary = $this->researcher->research($user, $products, $auto ? CourseAiUsage::TRIGGER_AUTO : CourseAiUsage::TRIGGER_MANUAL, $input->getOption('model'), static fn (string $line) => $io->writeln($line));
        foreach ($this->researcher->errors() as $error) {
            $io->warning($error);
        }
        $io->success(sprintf(
            '%d article(s) recherché(s) : %d nommé(s), %d laissé(s) tels quels (recherche peu assurée), %d changement(s) de catégorie, %d fiche(s) réunie(s), %d rapprochement(s) proposé(s). %d demande(s) à Claude, %d recherche(s) Open Food Facts, %d recherche(s) sur le web, %s jetons envoyés (+ %s relus en cache), %s reçus. Coût estimé : %s $.',
            $summary['products'], $summary['named'], $summary['unsure'], $summary['recategorized'], $summary['merged'], $summary['proposed'],
            $summary['calls'], $summary['openSearches'], $summary['webSearches'],
            number_format($summary['inputTokens'], 0, ',', ' '), number_format($summary['cachedTokens'], 0, ',', ' '), number_format($summary['outputTokens'], 0, ',', ' '),
            number_format($summary['cost'], 2, ',', ' '),
        ));

        if ($summary['verified'] > 0) {
            $io->warning(sprintf('%d opération(s) vérifiée(s) de la Banque gardent leur répartition par catégorie, alors que la famille d\'un article de leur ticket a changé. La page du ticket permet de la refaire.', $summary['verified']));
        }
        foreach (CourseProductCategoryFollower::unfollowed(['verified' => 0] + $summary) as $notice) {
            $io->warning($notice['text']);
        }

        // Les produits qui viennent d'etre nommes sont ranges dans la foulee: sous-categorie, unite de
        // comparaison, contenance. Seul ce qui n'est pas encore range part chez Claude.
        if ($summary['named'] > 0) {
            $tidy = $this->tidier->tidy($user, null, $input->getOption('model'), static fn (string $line) => $io->writeln($line), true);
            foreach ($this->tidier->errors() as $error) {
                $io->warning($error);
            }
            $io->success(sprintf(
                'Rangement : %d type(s) de produit vus, %d article(s) rangé(s) en sous-catégorie, %d unité(s) de comparaison posée(s), %d contenu(s) complété(s), %d changement(s) de type de produit proposé(s) (Courses > Suivi > Journal de Claude). %d demande(s) à Claude. Coût estimé : %s $.',
                $tidy['groups'], $tidy['filed'], $tidy['units'], $tidy['contents'], $tidy['awaiting'], $tidy['calls'], number_format($tidy['cost'], 2, ',', ' '),
            ));
        }

        return Command::SUCCESS;
    }
}
