<?php

namespace App\Command;

use App\Repository\CourseShoppingListRepository;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:courses:day-prices', description: 'Cherche les prix du jour d\'une liste de courses dans les magasins donnés, pour les articles déjà connus dans leur enseigne (appel payant à Claude).')]
final class CourseDayPricesCommand extends Command
{
    public function __construct(
        private readonly CourseShoppingListRepository $lists,
        private readonly CourseDayPriceFinder $finder,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseQueue $queue,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('list', null, InputOption::VALUE_REQUIRED, 'Identifiant public de la liste de courses')
            ->addOption('store', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Identifiant public d\'un magasin (option répétable, six au plus)')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Modèle à utiliser (celui des réglages par défaut)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $list = $this->lists->findOneBy(['publicId' => (string) $input->getOption('list')]);
        if ($list === null || $list->getUser() === null) {
            $io->error('Liste de courses introuvable.');

            return Command::FAILURE;
        }
        // Une seule recherche payante a la fois par liste; le compte rendu de celle qui tourne n'est pas remplace.
        $lock = $this->queue->taskLock('day_prices_' . $list->getPublicId());
        if (!$lock->acquire()) {
            $io->warning('Une recherche des prix est déjà en cours pour cette liste : rien n\'a été demandé.');

            return Command::SUCCESS;
        }
        try {
            if (!$this->finder->isConfigured()) {
                throw new CourseAiException('La recherche par Claude n\'est pas configurée sur ce serveur.');
            }
            $summary = $this->finder->refresh($list->getUser(), $list, array_map('strval', (array) $input->getOption('store')), $input->getOption('model'), static fn (string $line) => $io->writeln($line));
            $note = sprintf('Prix du jour : %d trouvé%s pour %d recherche%s dans %d magasin%s, coût %s $.', $summary['found'], $summary['found'] > 1 ? 's' : '', $summary['asked'], $summary['asked'] > 1 ? 's' : '', $summary['stores'], $summary['stores'] > 1 ? 's' : '', number_format($summary['cost'], 2, ',', ' '));
            // Ce qui n'a pas ete demande, et pourquoi (budget, refus...). Le detail par ligne est dans la fenetre du
            // resultat.
            foreach ($this->finder->errors() as $more) {
                $note .= ' ' . $more;
            }
        } catch (CourseAiException $exception) {
            $note = 'La recherche des prix a échoué : ' . $exception->getMessage();
        } catch (\Throwable $exception) {
            // Le message d'une panne porte des details techniques: il va au journal du serveur, pas a l'ecran.
            $this->logger->error('Recherche des prix du jour arretee.', ['exception' => $exception]);
            $note = 'La recherche des prix a échoué : une erreur inattendue du serveur l\'a arrêtée. Relancez-la dans un moment.';
        } finally {
            $lock->release();
        }
        // La liste porte le compte rendu: c'est lui que l'ecran affiche a la fin de la recherche.
        $list->markPricesRefreshed($note);
        $this->entityManager->flush();
        $io->success($note);

        return Command::SUCCESS;
    }
}
