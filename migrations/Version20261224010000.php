<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Suite de Version20261224000000, meme principe: colonnes chiffrees, vides, pour les codes-barres (avec leur
 * empreinte), la position des magasins (coordonnees et identifiant OpenStreetMap) et le contenu des images gardees dans
 * la base. L'image en clair devient facultative. Rien n'est converti ni efface.
 */
final class Version20261224010000 extends AbstractMigration
{
    private const ADDED = [
        'course_product' => ['encrypted_barcode' => 'VARCHAR(255)', 'barcode_key' => 'VARCHAR(64)'],
        'course_receipt_line' => ['encrypted_barcode' => 'VARCHAR(255)', 'barcode_key' => 'VARCHAR(64)'],
        'course_store' => ['encrypted_osm_ref' => 'VARCHAR(255)', 'encrypted_position' => 'VARCHAR(255)'],
        'course_picture' => ['encrypted_data' => 'CLOB'],
    ];

    public function getDescription(): string
    {
        return 'Courses : colonnes chiffrées ajoutées, vides, pour les codes-barres, la position des magasins et les images (aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        // Avec le controle des cles etrangeres, refaire une table effacerait les lignes qui en dependent.
        $this->abortIf((int) $this->connection->fetchOne('PRAGMA foreign_keys') !== 0, 'Le contrôle des clés étrangères de SQLite est actif : cette migration ne peut pas refaire une table sans risque.');

        $this->relaxPictureData();
        foreach (self::ADDED as $table => $columns) {
            foreach ($columns as $column => $type) {
                $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN %s %s DEFAULT NULL', $table, $column, $type));
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM course_picture WHERE data IS NULL') > 0, 'Des images n\'existent plus que chiffrées : revenir en arrière les perdrait.');
        foreach (self::ADDED as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column));
            }
        }
    }

    /** SQLite ne sait pas rendre une colonne facultative: la table est refaite d'apres sa propre definition. */
    private function relaxPictureData(): void
    {
        $columns = $this->connection->fetchAllAssociative('PRAGMA table_info(course_picture)');
        if (!(bool) (array_column($columns, 'notnull', 'name')['data'] ?? 0)) {
            return;
        }
        $definition = (string) preg_replace('/\bdata CLOB NOT NULL/', 'data CLOB DEFAULT NULL', (string) $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'course_picture'"), 1, $changed);
        $this->abortIf($changed !== 1, 'Définition inattendue de course_picture.data : rien n\'a été modifié.');
        $indexes = $this->connection->fetchFirstColumn("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'course_picture' AND sql IS NOT NULL");
        $names = implode(', ', array_column($columns, 'name'));
        $sequence = $this->connection->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'course_picture'");

        $this->addSql('CREATE TEMPORARY TABLE __temp__course_picture AS SELECT ' . $names . ' FROM course_picture');
        $this->addSql('DROP TABLE course_picture');
        $this->addSql($definition);
        $this->addSql(sprintf('INSERT INTO course_picture (%1$s) SELECT %1$s FROM __temp__course_picture', $names));
        $this->addSql('DROP TABLE __temp__course_picture');
        foreach ($indexes as $index) {
            $this->addSql((string) $index);
        }
        if ($sequence !== false) {
            // Un numero deja servi n'est jamais redonne.
            $this->addSql("DELETE FROM sqlite_sequence WHERE name = 'course_picture'");
            $this->addSql(sprintf("INSERT INTO sqlite_sequence (name, seq) VALUES ('course_picture', %d)", (int) $sequence));
        }
    }
}
