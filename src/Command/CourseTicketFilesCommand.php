<?php

namespace App\Command;

use App\Service\Course\CourseAttachmentStorage;
use App\Service\Course\CourseImageRestorer;
use App\Service\Course\CourseReceiptLocalReader;
use App\Service\DocumentEncryptionService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fichiers des tickets (dossier « tickets » voisin de la base): controle, export depuis la colonne de la base, et
 * menage.
 *
 *  - sans option: verifie que chaque piece de la base a son fichier, qu'il se dechiffre et que son contenu
 *    est bien celui dont la base garde l'empreinte; compte les fichiers que plus rien ne designe;
 *  - --export: ecrit le fichier de chaque piece dont le contenu est dans la colonne « content » de la base
 *    (presente tant que la migration qui la supprime n'est pas passee). Peut etre relance: ce qui est deja ecrit et
 *    juste n'est pas refait;
 *  - --prune: supprime les fichiers que plus aucune piece ne designe;
 *  - --accept-missing: note que la perte des fichiers absents au moment de l'appel est acceptee. Ils sont
 *    encore comptes, mais ne sont plus une erreur; un fichier absent plus tard, ou un fichier abime, en reste une;
 *  - --images: relit chaque image gardee par la lecture optique, et donne sa taille et ce qui s'y lit a cote de ce que
 *    la base garde du ticket. N'ecrit rien;
 *  - --restore-images=dossier: cherche dans ce dossier l'origine des images trop reduites (CourseImageRestorer) et en
 *    montre la liste, sans rien ecrire; avec --apply, remplace celles dont l'origine est certaine;
 *  - --put-back=dossier: remet les fichiers mis de cote par --apply.
 */
#[AsCommand(name: 'app:courses:ticket-files', description: 'Fichiers des tickets : contrôle, export depuis la base, ménage.')]
final class CourseTicketFilesCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CourseAttachmentStorage $storage,
        private readonly DocumentEncryptionService $encryption,
        private readonly CourseReceiptLocalReader $reader,
        private readonly CourseImageRestorer $restorer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('export', null, InputOption::VALUE_NONE, 'Écrire le fichier des pièces encore gardées dans la base')
            ->addOption('prune', null, InputOption::VALUE_NONE, 'Supprimer les fichiers que plus aucune pièce ne désigne')
            ->addOption('accept-missing', null, InputOption::VALUE_NONE, 'Accepter la perte des fichiers absents aujourd\'hui : ils ne sont plus signalés comme une erreur')
            ->addOption('images', null, InputOption::VALUE_NONE, 'Relire chaque image gardée et comparer ce qui s\'y lit au ticket enregistré : n\'écrit rien, aucun appel extérieur')
            ->addOption('restore-images', null, InputOption::VALUE_REQUIRED, 'Dossier où chercher l\'image d\'origine des images gardées trop réduites : montre la liste, n\'écrit rien sans --apply')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Avec --restore-images : montrer seulement (c\'est déjà le cas sans --apply)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Avec --restore-images : remplacer les images dont l\'origine est certaine ; les fichiers remplacés sont mis de côté dans var/')
            ->addOption('put-back', null, InputOption::VALUE_REQUIRED, 'Remettre les fichiers mis de côté dans ce dossier par --apply');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->writeln('Dossier des fichiers : ' . $this->storage->directory());
        if ($input->getOption('restore-images') !== null) {
            return $this->restoreImages($io, (string) $input->getOption('restore-images'), $input->getOption('apply') && !$input->getOption('dry-run'));
        }
        if ($input->getOption('put-back') !== null) {
            try {
                $io->success(sprintf('%d fichier(s) remis.', $this->restorer->putBack((string) $input->getOption('put-back'))));

                return Command::SUCCESS;
            } catch (\RuntimeException $error) {
                $io->error($error->getMessage());

                return Command::FAILURE;
            }
        }
        if ($input->getOption('images')) {
            return $this->compareImages($io);
        }
        // Deux colonnes peuvent manquer: « content » (retiree par une migration), « missing_accepted_at » (ajoutee par
        // une autre).
        $columns = $this->connection->fetchFirstColumn('SELECT name FROM pragma_table_info(\'course_attachment\')');
        $inDatabase = in_array('content', $columns, true);
        $accepting = (bool) $input->getOption('accept-missing');
        if ($accepting && !in_array('missing_accepted_at', $columns, true)) {
            $io->error('Cette base ne sait pas encore noter une perte acceptée : appliquez d\'abord les migrations.');

            return Command::FAILURE;
        }
        if ($input->getOption('export') && !$inDatabase) {
            $io->note('La base ne contient pas le contenu des tickets : rien à exporter.');
        }

        $rows = $this->connection->fetchAllAssociative(sprintf('SELECT id, public_id, content_hash, size_bytes, encrypted, %s AS missing_accepted_at FROM course_attachment ORDER BY id', in_array('missing_accepted_at', $columns, true) ? 'missing_accepted_at' : 'NULL'));
        [$valid, $written, $problems, $expected, $lost, $absent] = [0, 0, [], [], 0, []];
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
                if ($hash !== '' && !$this->storage->exists($publicId, $hash) && ($accepting || $row['missing_accepted_at'] !== null)) {
                    if ($row['missing_accepted_at'] === null) {
                        $absent[$id] = $publicId;
                    }
                    ++$lost;
                    continue;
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

        if ($absent !== [] && $valid === 0) {
            // Aucun fichier du tout: c'est le dossier qui manque (ou une autre base), pas des fichiers perdus.
            $io->error(sprintf('Aucun fichier de ticket n\'est présent dans ce dossier : aucune perte n\'est acceptée (%d pièce(s) sans fichier). Vérifiez que le dossier « tickets » est bien à côté de la base.', count($absent)));

            return Command::FAILURE;
        }
        foreach ($absent as $id => $publicId) {
            $this->connection->executeStatement('UPDATE course_attachment SET missing_accepted_at = ? WHERE id = ?', [(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);
            $io->writeln(sprintf('pièce %s : perte du fichier acceptée', $publicId));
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
        $summary = sprintf('%d pièce(s) dans la base, %d fichier(s) présent(s) et juste(s), %d écrit(s) à l\'instant, %d fichier(s) perdu(s) dont la perte est acceptée, %d fichier(s) que plus rien ne désigne%s.',
            count($rows), $valid, $written, $lost, count($orphans), $input->getOption('prune') ? sprintf(' (%d supprimé(s))', $removed) : '');
        if ($problems !== []) {
            $io->error($summary . sprintf(' %d problème(s) : rien n\'a été supprimé.', count($problems)));

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }

    /** Images trop reduites et leur origine; remplacees seulement quand $apply est vrai. */
    private function restoreImages(SymfonyStyle $io, string $folder, bool $apply): int
    {
        try {
            $plan = $this->restorer->plan($folder);
            $io->table(
                ['Ticket', 'Date d\'achat', 'Total enregistré (€)', 'Image d\'origine', 'Taille gardée (pixels)', 'Taille après (pixels)', 'Lignes lues sur l\'origine', 'Lignes enregistrées', 'Verdict'],
                array_map(static fn (array $row): array => [
                    $row['attachment']->getReceipt()?->getPublicId(),
                    $row['attachment']->getReceipt()?->getPurchaseDate()?->format('d/m/Y'),
                    number_format((float) $row['attachment']->getReceipt()?->getTotalAmount(), 2, ',', ' '),
                    $row['original'] !== null ? basename($row['original']) : '-',
                    $row['before'],
                    $row['after'] ?? '-',
                    $row['read'] ?? '-',
                    $row['expected'],
                    $row['reason'] . ($row['untouched'] ? ' (image d\'origine gardée telle quelle)' : ''),
                ], $plan),
            );
            $certain = count(array_filter($plan, static fn (array $row): bool => $row['certain']));
            $io->writeln(sprintf('%d image(s) trop réduite(s), dont %d avec une image d\'origine certaine.', count($plan), $certain));
            if (!$apply) {
                $io->note('Rien n\'a été écrit. Avec --apply, les images dont l\'origine est certaine sont remplacées.');

                return Command::SUCCESS;
            }
            $done = $this->restorer->apply($plan);
        } catch (\RuntimeException $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('%d image(s) remplacée(s).', $done['replaced']) . ($done['aside'] !== null ? ' Fichiers remplacés mis de côté dans ' . $done['aside'] . ' (à remettre avec --put-back).' : ''));

        return Command::SUCCESS;
    }

    /** Taille de chaque image gardee, et ce que la lecture optique y trouve, a cote de ce que la base garde du ticket. */
    private function compareImages(SymfonyStyle $io): int
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT a.public_id, a.content_hash, a.mime_type, r.public_id AS receipt, r.purchase_date, r.store_id, r.status, r.total_amount,
                    (SELECT COUNT(*) FROM course_receipt_line l WHERE l.receipt_id = r.id) AS line_count
               FROM course_attachment a JOIN course_receipt r ON r.id = a.receipt_id
              WHERE a.mime_type LIKE 'image/%' AND a.archived_at IS NULL AND r.archived_at IS NULL ORDER BY a.id"
        );
        $table = [];
        $absent = 0;
        foreach ($rows as $row) {
            [$publicId, $hash] = [(string) $row['public_id'], (string) $row['content_hash']];
            if ($hash === '' || !$this->storage->exists($publicId, $hash)) {
                ++$absent;
                continue;
            }
            $path = null;
            [$size, $read, $sum] = [false, 0, null];
            try {
                $clear = $this->encryption->decrypt($this->storage->read($publicId, $hash));
                $size = @getimagesizefromstring($clear);
                $path = (string) tempnam(sys_get_temp_dir(), 'course_image_');
                file_put_contents($path, $clear);
                foreach ($this->reader->read($path, (string) $row['mime_type'], '')['parts'] as $part) {
                    $read += count($part->lines);
                    $sum = round(($sum ?? 0.0) + $part->paidSum(), 2);
                }
            } catch (\RuntimeException) {
                // Rien ne se lit sur cette image: elle compte zero ligne.
            } finally {
                if ($path !== null) {
                    @unlink($path);
                }
            }
            $table[] = [$row['receipt'], substr((string) $row['purchase_date'], 0, 10), $row['store_id'] ?? '-', $row['status'], $size !== false ? $size[0] . ' x ' . $size[1] : '?', $row['line_count'], $read, number_format((float) $row['total_amount'], 2, ',', ' '), $sum !== null ? number_format($sum, 2, ',', ' ') : '-'];
        }
        $io->table(['Ticket', 'Date d\'achat', 'Magasin', 'Statut', 'Taille (pixels)', 'Lignes enregistrées', 'Lignes lues sur l\'image', 'Total enregistré (€)', 'Somme des lignes lues (€)'], $table);
        $io->writeln(sprintf('%d image(s) relue(s), %d image(s) sans fichier.', count($table), $absent));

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
