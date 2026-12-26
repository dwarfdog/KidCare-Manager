<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Synchronisation et import de la Banque: colonnes chiffrees, a cote des colonnes lisibles.
 *
 * bank_sync_connection.encrypted_remote_accounts (comptes exposes par la banque: identifiant, nom, fin de l'IBAN) et
 * encrypted_last_error (derniere erreur, avec le message du prestataire) recoivent les valeurs de remote_accounts et de
 * last_error. Les colonnes lisibles gardent leurs valeurs jusqu'a Version20261225140000, qui les retire: le code qui les
 * lit fonctionne encore. remote_accounts et bank_import_profile.name (copie du nom du compte, que rien ne lit) recoivent
 * une valeur par defaut: une ligne s'enregistre aussi sans les nommer. Relancee, cette migration ne remplit que ce qui
 * manque.
 */
final class Version20261225130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Banque : comptes et dernière erreur d\'une connexion bancaire recopiés dans des colonnes chiffrées (les valeurs lisibles ne changent pas).';
    }

    public function up(Schema $schema): void
    {
        $columns = $this->columns('bank_sync_connection');
        foreach (['remote_accounts' => "remote_accounts <> '[]'", 'last_error' => "last_error <> ''"] as $column => $filled) {
            if (!array_key_exists($column, $columns)) {
                continue;
            }
            $exists = array_key_exists('encrypted_' . $column, $columns);
            if (!$exists) {
                $this->addSql(sprintf('ALTER TABLE bank_sync_connection ADD COLUMN encrypted_%s CLOB DEFAULT NULL', $column));
            }
            $values = $this->connection->fetchAllKeyValue(sprintf('SELECT id, %1$s FROM bank_sync_connection WHERE %2$s', $column, $filled) . ($exists ? sprintf(' AND encrypted_%s IS NULL', $column) : ''));
            foreach ($values as $id => $value) {
                $this->addSql(sprintf('UPDATE bank_sync_connection SET encrypted_%s = ? WHERE id = ?', $column), [
                    $column === 'remote_accounts'
                        ? $this->connection->convertToDatabaseValue(json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR), 'encrypted_json')
                        : $this->connection->convertToDatabaseValue($value, 'encrypted_text'),
                    $id,
                ]);
            }
        }
        $this->giveDefault('bank_sync_connection', 'remote_accounts', "CLOB DEFAULT '[]' NOT NULL");
        $this->giveDefault('bank_import_profile', 'name', "VARCHAR(120) DEFAULT '' NOT NULL");
    }

    /** Les colonnes lisibles gardent leur valeur par defaut, sans effet sur le code qui les ecrit. */
    public function down(Schema $schema): void
    {
        $only = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM bank_sync_connection WHERE (encrypted_remote_accounts IS NOT NULL AND remote_accounts = '[]') OR (encrypted_last_error IS NOT NULL AND last_error IS NULL)");
        $this->abortIf($only > 0, sprintf('Les comptes ou la dernière erreur de %d connexion(s) n\'existent que dans une colonne chiffrée. Rien n\'a été modifié.', $only));
        $this->addSql('ALTER TABLE bank_sync_connection DROP COLUMN encrypted_remote_accounts');
        $this->addSql('ALTER TABLE bank_sync_connection DROP COLUMN encrypted_last_error');
    }

    /** SQLite n'ajoute pas de valeur par defaut a une colonne existante: elle est recopiee dans une nouvelle. */
    private function giveDefault(string $table, string $column, string $declaration): void
    {
        $columns = $this->columns($table);
        if (!array_key_exists($column, $columns) || $columns[$column] !== null) {
            return;
        }
        $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN %s_copy %s', $table, $column, $declaration));
        $this->addSql(sprintf('UPDATE %1$s SET %2$s_copy = %2$s', $table, $column));
        $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column));
        $this->addSql(sprintf('ALTER TABLE %1$s RENAME COLUMN %2$s_copy TO %2$s', $table, $column));
    }

    /** @return array<string, ?string> valeur par defaut de chaque colonne */
    private function columns(string $table): array
    {
        return $this->connection->fetchAllKeyValue('SELECT name, dflt_value FROM pragma_table_info(?)', [$table]);
    }
}
