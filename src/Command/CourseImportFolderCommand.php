<?php

namespace App\Command;

use App\Entity\CourseReceipt;
use App\Repository\UserRepository;
use App\Service\Course\CourseReceiptImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Charge d'un coup tous les tickets d'un dossier (et de ses sous-dossiers), comme s'ils etaient envoyes un par un
 * depuis l'application: lecture, relecture par Claude si elle est permise, puis, avec --confirm-sure, confirmation sans
 * relecture des tickets surs (voir CourseReceiptAutoConfirmer). Les fichiers ne sont ni deplaces ni modifies. Un
 * fichier deja envoye est laisse de cote et signale, sauf avec --force; un fichier d'un autre format est signale aussi.
 */
#[AsCommand(name: 'app:courses:import-folder', description: 'Charge tous les tickets de courses d\'un dossier.')]
final class CourseImportFolderCommand extends Command
{
    private const EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp', 'tif', 'tiff', 'heic', 'heif', 'txt', 'docx', 'csv', 'xls', 'xlsx'];

    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseReceiptImportService $importService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('folder', InputArgument::REQUIRED, 'Dossier des tickets.')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Identifiant (numéro) de l\'utilisateur ; inutile s\'il n\'y en a qu\'un.')
            ->addOption('confirm-sure', null, InputOption::VALUE_NONE, 'Confirmer sans relecture les tickets sûrs, quel que soit le réglage.')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Ne charger que les fichiers dont le nom contient ce texte.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Charger aussi un fichier déjà envoyé (le même fichier, porté par un ticket non archivé).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $folder = (string) $input->getArgument('folder');
        if (!is_dir($folder)) {
            $io->error('Dossier introuvable : ' . $folder);

            return Command::FAILURE;
        }
        $userId = $input->getOption('user');
        $all = $this->users->findAll();
        $user = $userId !== null ? $this->users->find((int) $userId) : (count($all) === 1 ? $all[0] : null);
        if ($user === null) {
            $io->error('Utilisateur introuvable : précisez --user quand il y en a plusieurs.');

            return Command::FAILURE;
        }

        $files = $ignored = [];
        $only = (string) $input->getOption('only');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || ($only !== '' && !str_contains($file->getFilename(), $only))) {
                continue;
            }
            if (in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                $files[] = $file->getPathname();
            } else {
                $ignored[] = $file->getPathname();
            }
        }
        sort($files);
        sort($ignored);
        foreach ($ignored as $path) {
            $io->writeln(sprintf('%-40s IGNORE  format non pris en charge', mb_substr(basename($path), 0, 40)));
        }

        $userKey = (int) $user->getId();
        $counts = ['confirmed' => 0, 'pending' => 0, 'failed' => 0];
        $skipped = 0;
        foreach ($files as $path) {
            $name = basename($path);
            // Un fichier deja envoye n'est pas charge une seconde fois: le meme achat compterait deux fois.
            if (!$input->getOption('force') && ($previous = $this->importService->sentBefore($user, new UploadedFile($path, $name, null, null, true))) !== null) {
                ++$skipped;
                $io->writeln(sprintf('%-40s DEJA ENVOYE le %s (--force pour le charger quand même)', mb_substr($name, 0, 40), $previous->getCreatedAt()->format('d/m/Y')));
                continue;
            }
            try {
                $receipt = $this->importService->import($user, new UploadedFile($path, $name, null, null, true), null, null, false, $input->getOption('confirm-sure') ? true : null);
                $this->entityManager->flush();
            } catch (\Throwable $exception) {
                ++$counts['failed'];
                $io->writeln(sprintf('%-40s REFUSE  %s', mb_substr($name, 0, 40), $exception->getMessage()));
                if (!$this->entityManager->isOpen()) {
                    $io->error('L\'enregistrement a échoué : la commande s\'arrête ici. Les tickets précédents sont gardés.');

                    return Command::FAILURE;
                }
                // Rien du ticket refuse ne doit etre enregistre avec le suivant.
                $this->entityManager->clear();
                $user = $this->users->find($userKey);
                if ($user === null) {
                    return Command::FAILURE;
                }
                continue;
            }
            foreach ([$receipt, ...$this->importService->siblings()] as $one) {
                $outcome = $this->importService->outcome($one);
                $state = match (true) {
                    $one->isConfirmed() => 'CONFIRME',
                    $one->getStatus() === CourseReceipt::STATUS_FAILED => 'ECHEC',
                    default => 'A RELIRE',
                };
                ++$counts[$one->isConfirmed() ? 'confirmed' : ($one->getStatus() === CourseReceipt::STATUS_FAILED ? 'failed' : 'pending')];
                $io->writeln(sprintf(
                    '%-40s %-8s %s %8s € %3d ligne(s) [%s] %s',
                    mb_substr($name . ($one->getFilePart() !== null ? ' #' . $one->getFilePart() : ''), 0, 40),
                    $state,
                    $one->getPurchaseDate()?->format('d/m/Y') ?? 'sans date ',
                    number_format($one->getTotalAmount(), 2, ',', ' '),
                    $one->getLines()->count(),
                    (string) $one->getReadingFormat(),
                    $one->getStatus() === CourseReceipt::STATUS_FAILED ? implode(' ', $one->getProcessingErrors()) : ($outcome['reason'] ?? ''),
                ));
            }
            // Chaque fichier est independant: la memoire est liberee entre deux tickets.
            $this->entityManager->clear();
            $user = $this->users->find($user->getId());
        }
        $io->success(sprintf('%d fichier(s) : %d ticket(s) confirmé(s), %d à relire, %d en échec%s%s.', count($files) + count($ignored), $counts['confirmed'], $counts['pending'], $counts['failed'], $skipped > 0 ? sprintf(', %d déjà envoyé(s) et laissé(s) de côté', $skipped) : '', $ignored !== [] ? sprintf(', %d ignoré(s) car leur format n\'est pas pris en charge', count($ignored)) : ''));

        return Command::SUCCESS;
    }
}
