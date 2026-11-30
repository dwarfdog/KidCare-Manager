<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sauvegarde datee de la base SQLite, avec rotation.
 *
 * La copie est faite par SQLite lui-meme (VACUUM INTO): elle est coherente meme si l'application
 * ecrit pendant ce temps. A lancer chaque jour par une tache planifiee (voir docs/commands.md).
 */
#[AsCommand(name: 'app:backup:database', description: 'Sauvegarde la base de donnees et ne garde que les sauvegardes les plus recentes.')]
final class DatabaseBackupCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%kernel.project_dir%/var/backups')] private readonly string $defaultDirectory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('keep', null, InputOption::VALUE_REQUIRED, 'Nombre de sauvegardes a conserver', '30')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Dossier des sauvegardes (par defaut var/backups)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = (string) ($this->connection->getParams()['path'] ?? '');
        if ($source === '' || !is_file($source)) {
            $io->error('Cette commande ne sait sauvegarder qu\'une base SQLite stockee dans un fichier.');

            return Command::FAILURE;
        }
        $keep = max(1, (int) $input->getOption('keep'));
        $directory = rtrim((string) ($input->getOption('dir') ?: $this->defaultDirectory), '/\\');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            $io->error(sprintf('Le dossier "%s" ne peut pas etre cree.', $directory));

            return Command::FAILURE;
        }

        $target = sprintf('%s/data-%s.db', $directory, (new \DateTimeImmutable())->format('Ymd-His'));
        $this->connection->executeStatement('VACUUM INTO ' . $this->connection->quote($target));
        if (!is_file($target) || filesize($target) === 0) {
            $io->error('La sauvegarde n\'a pas ete ecrite.');

            return Command::FAILURE;
        }

        // Rotation: les noms sont dates, l'ordre alphabetique est donc l'ordre chronologique.
        $backups = glob($directory . '/data-*.db') ?: [];
        sort($backups);
        $removed = 0;
        foreach (array_slice($backups, 0, max(0, count($backups) - $keep)) as $old) {
            if (@unlink($old)) {
                ++$removed;
            }
        }
        $io->success(sprintf('Sauvegarde ecrite: %s (%s Ko). %d ancienne(s) sauvegarde(s) supprimee(s), %d conservee(s).', $target, number_format(filesize($target) / 1024, 0, ',', ' '), $removed, min($keep, count($backups))));

        return Command::SUCCESS;
    }
}
