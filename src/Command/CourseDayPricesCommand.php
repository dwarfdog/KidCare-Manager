<?php

namespace App\Command;

use App\Repository\CourseShoppingListRepository;
use App\Service\Course\Ai\CourseDayPriceFinder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:courses:day-prices', description: 'Cherche les prix du jour d\'une liste de courses dans les magasins donnés (appel payant à Claude).')]
final class CourseDayPricesCommand extends Command
{
    public function __construct(
        private readonly CourseShoppingListRepository $lists,
        private readonly CourseDayPriceFinder $finder,
        private readonly EntityManagerInterface $entityManager,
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
        try {
            if (!$this->finder->isConfigured()) {
                throw new \RuntimeException('La recherche par Claude n\'est pas configurée sur ce serveur.');
            }
            $summary = $this->finder->refresh($list->getUser(), $list, array_map('strval', (array) $input->getOption('store')), $input->getOption('model'), static fn (string $line) => $io->writeln($line));
            $note = sprintf('%d prix trouvé(s) sur le web pour %d produit(s) dans %d magasin(s)%s. Coût estimé : %s $.', $summary['found'], $summary['items'], $summary['stores'], $summary['public'] > 0 ? sprintf(', %d relevé(s) public(s) ajouté(s)', $summary['public']) : '', number_format($summary['cost'], 2, ',', ' '));
            // Une recherche revenue a vide dit pourquoi (le plus souvent: l'enseigne ne publie pas ses prix).
            foreach ([...$this->finder->errors(), ...$this->finder->notes()] as $more) {
                $note .= ' ' . $more;
            }
        } catch (\Throwable $exception) {
            $note = 'La recherche des prix a échoué : ' . $exception->getMessage();
        }
        // La liste porte le compte rendu: c'est lui que l'ecran affiche a la fin de la recherche.
        $list->markPricesRefreshed($note);
        $this->entityManager->flush();
        $io->success($note);

        return Command::SUCCESS;
    }
}
