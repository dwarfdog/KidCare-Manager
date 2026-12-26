<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * course_receipt_payment.encrypted_previous_state: categorie et ventilation d'une operation avant son rattachement a un
 * ticket, chiffrees. Le libelle d'une ventilation est un texte saisi.
 *
 * La colonne lisible previous_state est gardee, inchangee, jusqu'a Version20261225120000: le code qui la lit fonctionne
 * encore. Relancee, cette migration ne remplit que ce qui manque.
 */
final class Version20261225110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : état d\'une opération avant son ticket, recopié dans une colonne chiffrée (la colonne lisible ne change pas).';
    }

    public function up(Schema $schema): void
    {
        $exists = in_array('encrypted_previous_state', $this->columns(), true);
        if (!$exists) {
            $this->addSql('ALTER TABLE course_receipt_payment ADD COLUMN encrypted_previous_state CLOB DEFAULT NULL');
        }
        $states = $this->connection->fetchAllKeyValue('SELECT id, previous_state FROM course_receipt_payment WHERE previous_state IS NOT NULL' . ($exists ? ' AND encrypted_previous_state IS NULL' : ''));
        foreach ($states as $id => $state) {
            $this->addSql('UPDATE course_receipt_payment SET encrypted_previous_state = ? WHERE id = ?', [
                $this->connection->convertToDatabaseValue(json_decode((string) $state, true, 512, JSON_THROW_ON_ERROR), 'encrypted_json'),
                $id,
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $only = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM course_receipt_payment WHERE encrypted_previous_state IS NOT NULL AND previous_state IS NULL');
        $this->abortIf($only > 0, sprintf('%d état(s) d\'opération n\'existent que dans la colonne chiffrée. Rien n\'a été modifié.', $only));
        $this->addSql('ALTER TABLE course_receipt_payment DROP COLUMN encrypted_previous_state');
    }

    /** @return list<string> */
    private function columns(): array
    {
        return array_map(strval(...), $this->connection->fetchFirstColumn("SELECT name FROM pragma_table_info('course_receipt_payment')"));
    }
}
