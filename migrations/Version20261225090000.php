<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deux colonnes de Courses:
 *  - course_attachment.kept_as_sent: le fichier est garde tel qu'il a ete envoye, sans version legere;
 *  - bank_transaction.encrypted_receipt_label: libelle ecrit par un ticket sur l'operation qu'il a creee, chiffre.
 *    Vide: le libelle ecrit n'est pas connu.
 */
final class Version20261225090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : fichier gardé tel quel, et libellé écrit par le ticket dans la Banque (deux colonnes ajoutées, aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_attachment ADD COLUMN kept_as_sent BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE bank_transaction ADD COLUMN encrypted_receipt_label VARCHAR(1024) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bank_transaction DROP COLUMN encrypted_receipt_label');
        $this->addSql('ALTER TABLE course_attachment DROP COLUMN kept_as_sent');
    }
}
