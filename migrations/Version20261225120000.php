<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retire course_receipt_payment.previous_state, remplacee par encrypted_previous_state (Version20261225110000).
 *
 * Un etat ecrit dans la seule colonne lisible entre les deux migrations est chiffre avant le retrait. Un paiement qui
 * n'est plus rattache a une operation deja presente (attached_existing = 0) n'a plus d'etat a garder.
 */
final class Version20261225120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : retire l\'état lisible d\'une opération avant son ticket, remplacé par sa colonne chiffrée.';
    }

    public function up(Schema $schema): void
    {
        $columns = $this->connection->fetchFirstColumn("SELECT name FROM pragma_table_info('course_receipt_payment')");
        $this->abortIf(!in_array('encrypted_previous_state', $columns, true), 'La colonne chiffrée manque : lancez d\'abord Version20261225110000. Rien n\'a été modifié.');
        if (!in_array('previous_state', $columns, true)) {
            return;
        }
        $states = $this->connection->fetchAllKeyValue('SELECT id, previous_state FROM course_receipt_payment WHERE previous_state IS NOT NULL AND encrypted_previous_state IS NULL AND attached_existing = 1');
        foreach ($states as $id => $state) {
            $this->addSql('UPDATE course_receipt_payment SET encrypted_previous_state = ? WHERE id = ?', [
                $this->connection->convertToDatabaseValue(json_decode((string) $state, true, 512, JSON_THROW_ON_ERROR), 'encrypted_json'),
                $id,
            ]);
        }
        $this->addSql('ALTER TABLE course_receipt_payment DROP COLUMN previous_state');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_receipt_payment ADD COLUMN previous_state CLOB DEFAULT NULL');
        $states = $this->connection->fetchAllKeyValue('SELECT id, encrypted_previous_state FROM course_receipt_payment WHERE encrypted_previous_state IS NOT NULL');
        foreach ($states as $id => $state) {
            $this->addSql('UPDATE course_receipt_payment SET previous_state = ? WHERE id = ?', [
                json_encode($this->connection->convertToPHPValue($state, 'encrypted_json'), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                $id,
            ]);
        }
    }
}
