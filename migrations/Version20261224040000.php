<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chiffrement du titre et du texte des notifications, premier temps: les colonnes chiffrees sont ajoutees, vides, et
 * les colonnes lisibles, que le code associe a cette migration n'ecrit pas, deviennent facultatives. Rien n'est
 * converti ni efface: la version precedente de l'application fonctionne sans changement. Suite:
 * app:courses:encrypt-texts, puis Version20261224050000.
 */
final class Version20261224040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notifications : colonnes chiffrées ajoutées, vides, à côté du titre et du texte encore lisibles (aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('PRAGMA foreign_keys') !== 0, 'Le contrôle des clés étrangères de SQLite est actif : cette migration ne peut pas refaire la table sans risque.');
        $this->relax('user_notification', ['title', 'message']);
        $this->addSql('ALTER TABLE user_notification ADD COLUMN encrypted_title VARCHAR(2048) DEFAULT NULL');
        $this->addSql('ALTER TABLE user_notification ADD COLUMN encrypted_message CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM user_notification WHERE title IS NULL OR message IS NULL') > 0, 'Des notifications n\'existent plus que chiffrées : revenir en arrière les perdrait.');
        $this->addSql('ALTER TABLE user_notification DROP COLUMN encrypted_title');
        $this->addSql('ALTER TABLE user_notification DROP COLUMN encrypted_message');
    }

    /**
     * SQLite ne sait pas rendre une colonne facultative: la table est refaite d'apres sa propre definition, avec ses
     * lignes, ses index et son compteur (un numero deja servi n'est jamais redonne).
     *
     * @param list<string> $columns
     */
    private function relax(string $table, array $columns): void
    {
        $definition = (string) $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        $wanted = [];
        foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')') as $column) {
            if (in_array($column['name'], $columns, true) && (bool) $column['notnull']) {
                $wanted[] = (string) $column['name'];
            }
        }
        if ($wanted === []) {
            // Deja facultatives: la migration a ete defaite puis relancee.
            return;
        }
        foreach ($wanted as $column) {
            $definition = (string) preg_replace('/(\b' . $column . ' (?:VARCHAR\(\d+\)|CLOB)) NOT NULL/', '$1 DEFAULT NULL', $definition, 1, $changed);
            $this->abortIf($changed !== 1, sprintf('Définition inattendue de %s.%s : rien n\'a été modifié.', $table, $column));
        }
        $indexes = $this->connection->fetchFirstColumn("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$table]);
        $names = implode(', ', array_column($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')'), 'name'));
        $sequence = $this->connection->fetchOne('SELECT seq FROM sqlite_sequence WHERE name = ?', [$table]);

        $this->addSql(sprintf('CREATE TEMPORARY TABLE __temp__%1$s AS SELECT %2$s FROM %1$s', $table, $names));
        $this->addSql('DROP TABLE ' . $table);
        $this->addSql($definition);
        $this->addSql(sprintf('INSERT INTO %1$s (%2$s) SELECT %2$s FROM __temp__%1$s', $table, $names));
        $this->addSql('DROP TABLE __temp__' . $table);
        foreach ($indexes as $index) {
            $this->addSql((string) $index);
        }
        if ($sequence !== false) {
            $this->addSql('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
            $this->addSql(sprintf("INSERT INTO sqlite_sequence (name, seq) VALUES ('%s', %d)", $table, (int) $sequence));
        }
    }
}
