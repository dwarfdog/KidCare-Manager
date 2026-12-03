<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les fichiers des tickets sortent de la base: un fichier chiffre par piece dans le dossier « tickets »
 * voisin de la base (bdd/tickets/), la base ne gardant que l'empreinte. La colonne « content » est
 * supprimee et la place rendue (VACUUM).
 *
 * A lancer APRES « php bin/console app:courses:ticket-files --export »: la migration refuse de partir
 * tant qu'une piece n'a pas son fichier. Les pieces jointes de la Banque ne sont pas concernees.
 */
final class Version20261203200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: les fichiers des tickets sortent de la base (dossier tickets/), la colonne content est supprimee.';
    }

    public function isTransactional(): bool
    {
        // VACUUM ne s'execute pas dans une transaction.
        return false;
    }

    public function preUp(Schema $schema): void
    {
        $path = (string) ($this->connection->getParams()['path'] ?? '');
        $directory = ($path !== '' && $path !== ':memory:' ? dirname($path) : dirname(__DIR__) . '/var') . '/tickets';
        $missing = [];
        foreach ($this->connection->fetchAllAssociative('SELECT public_id, content_hash FROM course_attachment') as $row) {
            $file = $directory . '/' . $row['public_id'] . '-' . substr((string) $row['content_hash'], 0, 16) . '.bin';
            if (!is_file($file) || filesize($file) === 0) {
                $missing[] = (string) $row['public_id'];
            }
        }
        $this->abortIf($missing !== [], sprintf(
            '%d ticket(s) n\'ont pas encore leur fichier dans %s. Lancez d\'abord : php bin/console app:courses:ticket-files --export',
            count($missing),
            $directory
        ));
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_attachment DROP COLUMN content');
        $this->addSql('VACUUM');
    }

    public function down(Schema $schema): void
    {
        // Le contenu ne revient pas dans la base par une migration: restaurer la sauvegarde faite avant.
        $this->throwIrreversibleMigrationException('Les fichiers des tickets sont dans le dossier tickets/ : pour revenir en arrière, restaurez la sauvegarde de la base faite avant cette migration.');
    }
}
