<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Course\CourseStoreDeduplicator;
use App\Service\Course\External\CourseChainLogoService;
use App\Service\Course\External\CourseExternalException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:courses:stores-tidy', description: 'Montre les magasins en double, les réunit (--apply) et cherche les logos des enseignes (--logos).')]
final class CourseStoresTidyCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseStoreDeduplicator $deduplicator,
        private readonly \App\Repository\CourseStoreRepository $stores,
        private readonly CourseChainLogoService $logos,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant du compte (tous les comptes par défaut)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Liste d\'abord tous les magasins actifs')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Réunit les doubles sûrs (sans cette option, la commande ne fait que les montrer)')
            ->addOption('rename', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Renomme un magasin : numéro=nouveau nom (le numéro est celui de --list)')
            ->addOption('logos', null, InputOption::VALUE_NONE, 'Cherche sur Wikimedia le logo des enseignes qui n\'en ont pas : leur nom y est envoyé, même sans --apply')
            ->addOption('retry', null, InputOption::VALUE_NONE, 'Avec --logos : cherche aussi les logos déjà cherchés sans succès');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $users = $input->getOption('user') !== null ? array_filter([$this->users->find((int) $input->getOption('user'))]) : $this->users->findAll();
        /** @var User $user */
        foreach ($users as $user) {
            if ($input->getOption('list')) {
                foreach ($this->deduplicator->listing($user) as $row) {
                    $io->writeln(sprintf('#%d | %s | chaîne : %s | %s | %d ticket(s)%s', $row['id'], $row['name'], $row['chain'] ?? '—', $row['country'], $row['receipts'], $row['usual'] ? '' : ' | pas d\'habitude'));
                }
            }
            $plan = $this->deduplicator->plan($user);
            foreach ($plan['sure'] as $group) {
                $io->writeln(sprintf('Double sûr : « %s » (%d ticket(s)) garde le nom « %s » et reprend %s', $group['keepName'], $group['receipts'], $group['name'], implode(', ', array_map(static fn (array $drop): string => sprintf('« %s » (%d ticket(s))', $drop['name'], $drop['receipts']), $group['drops']))));
            }
            foreach ($plan['proposed'] as $pair) {
                $io->writeln(sprintf('À vérifier : « %s » et « %s » se ressemblent', $pair['aName'], $pair['bName']));
            }
            if ($plan['sure'] === [] && $plan['proposed'] === []) {
                $io->writeln('Aucun magasin en double.');
            }
            if ($input->getOption('apply')) {
                foreach ($this->deduplicator->apply($user) as $line) {
                    $io->writeln('Fait : ' . $line);
                }
            }
            foreach ((array) $input->getOption('rename') as $rename) {
                [$id, $name] = array_pad(explode('=', (string) $rename, 2), 2, '');
                foreach ($this->stores->findActiveForUser($user) as $store) {
                    if ((string) $store->getId() === trim($id) && trim($name) !== '') {
                        $this->deduplicator->rename($user, $store, $name);
                        $io->writeln(sprintf('Fait : magasin n° %d renommé « %s »', $store->getId(), trim($name)));
                    }
                }
            }
            if ($input->getOption('logos')) {
                try {
                    $result = $this->logos->fetchMissing($user, (bool) $input->getOption('retry'));
                    $io->writeln(sprintf('Logos trouvés : %s. Sans logo : %s.', $result['found'] !== [] ? implode(', ', $result['found']) : 'aucun', $result['missing'] !== [] ? implode(', ', $result['missing']) : 'aucune enseigne'));
                } catch (CourseExternalException $exception) {
                    $io->warning($exception->getMessage());
                }
            }
        }

        return Command::SUCCESS;
    }
}
