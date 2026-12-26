<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retire les colonnes lisibles remplacees par Version20261225130000: bank_sync_connection.remote_accounts et last_error,
 * et bank_import_profile.name, copie du nom du compte que rien ne lit.
 *
 * Une valeur ecrite dans la seule colonne lisible entre les deux migrations est chiffree avant le retrait.
 */
final class Version20261225140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Banque : retire les comptes et la dernière erreur lisibles d\'une connexion bancaire, et la copie du nom du compte dans les réglages d\'import.';
    }

    public function up(Schema $schema): void
    {
        $columns = $this->columns('bank_sync_connection');
        $this->abortIf(!array_key_exists('encrypted_remote_accounts', $columns) || !array_key_exists('encrypted_last_error', $columns), 'Une colonne chiffrée manque : lancez d\'abord Version20261225130000. Rien n\'a été modifié.');
        foreach (['remote_accounts' => "remote_accounts <> '[]'", 'last_error' => "last_error <> ''"] as $column => $filled) {
            if (!array_key_exists($column, $columns)) {
                continue;
            }
            foreach ($this->connection->fetchAllKeyValue(sprintf('SELECT id, %1$s FROM bank_sync_connection WHERE %2$s AND encrypted_%1$s IS NULL', $column, $filled)) as $id => $value) {
                $this->addSql(sprintf('UPDATE bank_sync_connection SET encrypted_%s = ? WHERE id = ?', $column), [
                    $column === 'remote_accounts'
                        ? $this->connection->convertToDatabaseValue(json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR), 'encrypted_json')
                        : $this->connection->convertToDatabaseValue($value, 'encrypted_text'),
                    $id,
                ]);
            }
            $this->addSql(sprintf('ALTER TABLE bank_sync_connection DROP COLUMN %s', $column));
        }
        if (array_key_exists('name', $this->columns('bank_import_profile'))) {
            $this->addSql('ALTER TABLE bank_import_profile DROP COLUMN name');
        }
    }

    /** Le nom des reglages d'import revient vide: il n'est garde nulle part, et rien ne le lit. */
    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE bank_import_profile ADD COLUMN name VARCHAR(120) DEFAULT '' NOT NULL");
        $this->addSql("ALTER TABLE bank_sync_connection ADD COLUMN remote_accounts CLOB DEFAULT '[]' NOT NULL");
        $this->addSql('ALTER TABLE bank_sync_connection ADD COLUMN last_error VARCHAR(255) DEFAULT NULL');
        foreach ($this->connection->fetchAllAssociative('SELECT id, encrypted_remote_accounts, encrypted_last_error FROM bank_sync_connection') as $row) {
            $this->addSql('UPDATE bank_sync_connection SET remote_accounts = ?, last_error = ? WHERE id = ?', [
                json_encode($this->connection->convertToPHPValue($row['encrypted_remote_accounts'], 'encrypted_json'), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                $this->connection->convertToPHPValue($row['encrypted_last_error'], 'encrypted_text'),
                $row['id'],
            ]);
        }
    }

    /** @return array<string, ?string> valeur par defaut de chaque colonne */
    private function columns(string $table): array
    {
        return $this->connection->fetchAllKeyValue('SELECT name, dflt_value FROM pragma_table_info(?)', [$table]);
    }
}
