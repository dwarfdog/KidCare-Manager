<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chiffrement des textes des Courses encore lisibles dans la base, premier temps sur trois: les colonnes chiffrees et
 * les empreintes sont ajoutees, vides, et les colonnes lisibles que le code associe a cette migration n'ecrit pas
 * deviennent facultatives. Rien n'est converti ni efface: la version precedente de l'application fonctionne sans
 * changement. Suite: app:courses:encrypt-texts (conversion), puis la migration qui retire les colonnes lisibles.
 */
final class Version20261224000000 extends AbstractMigration
{
    /** Colonnes ajoutees, toutes facultatives, par table. */
    private const ADDED = [
        'course_shopping_list' => ['encrypted_name' => 'VARCHAR(2048)', 'encrypted_prices_note' => 'VARCHAR(2048)'],
        'course_store' => ['encrypted_chain' => 'VARCHAR(2048)'],
        'course_store_alias' => ['encrypted_label' => 'VARCHAR(2048)', 'label_key' => 'VARCHAR(64)'],
        'course_product_alias' => ['encrypted_label' => 'VARCHAR(2048)', 'label_key' => 'VARCHAR(64)'],
        'course_chain' => ['encrypted_name' => 'VARCHAR(2048)', 'name_key' => 'VARCHAR(64)'],
        'course_category' => ['encrypted_name' => 'VARCHAR(2048)'],
        'course_subcategory' => ['encrypted_name' => 'VARCHAR(2048)'],
        'course_offer' => ['encrypted_note' => 'VARCHAR(2048)'],
        'course_settings' => ['encrypted_search_places' => 'CLOB'],
        'course_receipt' => ['encrypted_store_chain_guess' => 'VARCHAR(2048)', 'encrypted_reading_format' => 'VARCHAR(2048)', 'encrypted_detected_payments' => 'CLOB', 'encrypted_reading_notes' => 'CLOB', 'encrypted_processing_errors' => 'CLOB'],
        'course_line_hint' => ['hint_key' => 'VARCHAR(64)'],
        'course_label_reading' => ['encrypted_reading' => 'CLOB'],
        'course_offline_action' => ['encrypted_result' => 'CLOB'],
        'course_price_observation' => ['encrypted_source_label' => 'VARCHAR(2048)', 'encrypted_place_name' => 'VARCHAR(2048)', 'encrypted_source_url' => 'VARCHAR(2048)'],
        'course_product' => ['encrypted_image_url' => 'VARCHAR(2048)', 'encrypted_research_url' => 'VARCHAR(2048)', 'encrypted_compare_label' => 'VARCHAR(2048)'],
        'course_product_group' => ['encrypted_compare_label' => 'VARCHAR(2048)'],
        'course_picture' => ['encrypted_source_url' => 'VARCHAR(2048)'],
        'course_receipt_format' => ['encrypted_name' => 'VARCHAR(2048)', 'encrypted_detect_text' => 'VARCHAR(2048)', 'encrypted_config' => 'CLOB'],
        'course_import_profile' => ['encrypted_name' => 'VARCHAR(2048)', 'encrypted_mapping' => 'CLOB'],
    ];

    /** Colonnes lisibles obligatoires et sans valeur par defaut: elles deviennent facultatives. */
    private const RELAXED = [
        'course_shopping_list' => ['name'],
        'course_store_alias' => ['normalized_label'],
        'course_product_alias' => ['normalized_label'],
        'course_chain' => ['name', 'chain_key'],
        'course_category' => ['name'],
        'course_subcategory' => ['name'],
        'course_receipt' => ['processing_errors'],
        'course_line_hint' => ['label_hash'],
        'course_receipt_format' => ['name', 'detect_text', 'config'],
        'course_import_profile' => ['name', 'mapping'],
    ];

    public function getDescription(): string
    {
        return 'Courses : colonnes chiffrées ajoutées, vides, à côté des textes encore lisibles (aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        // Avec le controle des cles etrangeres, refaire une table effacerait les lignes qui en dependent.
        $this->abortIf((int) $this->connection->fetchOne('PRAGMA foreign_keys') !== 0, 'Le contrôle des clés étrangères de SQLite est actif : cette migration ne peut pas refaire les tables sans risque.');

        foreach (self::RELAXED as $table => $columns) {
            $this->relax($table, $columns);
        }
        foreach (self::ADDED as $table => $columns) {
            foreach ($columns as $column => $type) {
                $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN %s %s DEFAULT NULL', $table, $column, $type));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::RELAXED as $table => $columns) {
            foreach ($columns as $column) {
                $this->abortIf((int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s IS NULL', $table, $column)) > 0, sprintf('Des lignes de %s n\'existent plus que chiffrées : revenir en arrière les perdrait.', $table));
            }
        }
        // Les colonnes lisibles restent facultatives: sans effet sur la version precedente de l'application.
        foreach (self::ADDED as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column));
            }
        }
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
