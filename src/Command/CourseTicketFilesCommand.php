<?php

namespace App\Command;

use App\Service\Course\CourseAttachmentStorage;
use App\Service\DocumentEncryptionService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fichiers des tickets (dossier « tickets » voisin de la base): controle, export depuis la colonne
 * de la base, et menage.
 *
 *  - sans option: verifie que chaque piece de la base a son fichier, qu'il se dechiffre et que son contenu
 *    est bien celui dont la base garde l'empreinte; compte les fichiers que plus rien ne designe;
 *  - --export: ecrit le fichier de chaque piece dont le contenu est dans la colonne « content » de la base
 *    (presente tant que la migration qui la supprime n'est pas passee). Peut etre relance: ce qui est deja ecrit et juste n'est pas refait;
 *  - --prune: supprime les fichiers que plus aucune piece ne designe.
 */
#[AsCommand(name: 'app:courses:ticket-files', description: 'Fichiers des tickets : contrôle, export depuis la base, ménage.')]
final class CourseTicketFilesCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CourseAttachmentStorage $storage,
        private readonly DocumentEncryptionService $encryption,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('export', null, InputOption::VALUE_NONE, 'Écrire le fichier des pièces encore gardées dans la base')
            ->addOption('prune', null, InputOption::VALUE_NONE, 'Supprimer les fichiers que plus aucune pièce ne désigne');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->writeln('Dossier des fichiers : ' . $this->storage->directory());
        $inDatabase = false;
        foreach ($this->connection->fetchAllAssociative('SELECT name FROM pragma_table_info(\'course_attachment\')') as $column) {
            $inDatabase = $inDatabase || $column['name'] === 'content';
        }
        if ($input->getOption('export') && !$inDatabase) {
            $io->note('La base ne contient pas le contenu des tickets : rien à exporter.');
        }

        $rows = $this->connection->fetchAllAssociative('SELECT id, public_id, content_hash, size_bytes, encrypted FROM course_attachment ORDER BY id');
        [$valid, $written, $problems, $expected] = [0, 0, [], []];
        foreach ($rows as $row) {
            [$id, $publicId, $hash] = [(int) $row['id'], (string) $row['public_id'], (string) $row['content_hash']];
            $content = null;
            if ($input->getOption('export') && $inDatabase) {
                $content = $this->connection->fetchOne('SELECT content FROM course_attachment WHERE id = ?', [$id]);
                $content = is_resource($content) ? (string) stream_get_contents($content) : (string) $content;
            }
            try {
                if ($content !== null && $content !== '') {
                    $clear = (bool) $row['encrypted'] ? $this->encryption->decrypt($content) : $content;
                    if ($hash === '') {
                        // Piece sans empreinte: elle est calculee ici.
                        $hash = hash('sha256', $clear);
                        $this->connection->executeStatement('UPDATE course_attachment SET content_hash = ? WHERE id = ?', [$hash, $id]);
                    }
                    if (hash('sha256', $clear) !== $hash) {
                        throw new \RuntimeException('le contenu gardé dans la base ne correspond pas à son empreinte');
                    }
                    if (!$this->matches($publicId, $hash, (int) $row['size_bytes'])) {
                        // Les octets chiffres sont repris tels quels; une piece non chiffree est chiffree au passage.
                        $this->storage->write($publicId, $hash, (bool) $row['encrypted'] ? $content : $this->encryption->encrypt($clear));
                        if (!(bool) $row['encrypted']) {
                            $this->connection->executeStatement('UPDATE course_attachment SET encrypted = 1 WHERE id = ?', [$id]);
                        }
                        ++$written;
                    }
                }
                if (!$this->matches($publicId, $hash, (int) $row['size_bytes'], true)) {
                    throw new \RuntimeException('fichier absent');
                }
                $expected[CourseAttachmentStorage::fileName($publicId, $hash)] = true;
                ++$valid;
            } catch (\Throwable $error) {
                $problems[] = sprintf('pièce %s : %s', $publicId, $error->getMessage());
            }
        }

        $orphans = array_values(array_filter($this->storage->files(), static fn (string $file): bool => !isset($expected[$file])));
        $removed = 0;
        if ($input->getOption('prune') && $problems === []) {
            foreach ($orphans as $file) {
                $removed += @unlink($this->storage->directory() . '/' . $file) ? 1 : 0;
            }
        }
        foreach ($problems as $problem) {
            $io->writeln('<error>' . $problem . '</error>');
        }
        $summary = sprintf('%d pièce(s) dans la base, %d fichier(s) présent(s) et juste(s), %d écrit(s) à l\'instant, %d fichier(s) que plus rien ne désigne%s.',
            count($rows), $valid, $written, count($orphans), $input->getOption('prune') ? sprintf(' (%d supprimé(s))', $removed) : '');
        if ($problems !== []) {
            $io->error($summary . sprintf(' %d problème(s) : rien n\'a été supprimé.', count($problems)));

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }

    /** Vrai si le fichier de la piece existe, se dechiffre, et porte le contenu attendu. */
    private function matches(string $publicId, string $hash, int $size, bool $explain = false): bool
    {
        if ($hash === '' || !$this->storage->exists($publicId, $hash)) {
            return false;
        }
        $clear = $this->encryption->decrypt($this->storage->read($publicId, $hash));
        $same = hash('sha256', $clear) === $hash && strlen($clear) === $size;
        if (!$same && $explain) {
            throw new \RuntimeException('le fichier ne porte pas le contenu attendu (empreinte ou taille différente)');
        }

        return $same;
    }
}
