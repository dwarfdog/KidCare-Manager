<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fin du chiffrement des textes des Courses: retire les colonnes lisibles remplacees par les colonnes chiffrees
 * (Version20261224000000 et Version20261224010000) et porte les index sur les empreintes.
 *
 * Refuse tant qu'une seule valeur lisible reste: app:courses:encrypt-texts --clear-readable ne les vide qu'apres
 * avoir tout chiffre et relu. Le fichier garde encore les anciennes pages: les retirer demande un VACUUM.
 */
final class Version20261224020000 extends AbstractMigration
{
    /** Colonnes lisibles, par table. */
    public const READABLE = [
        'course_shopping_list' => ['name', 'prices_note'],
        'course_store' => ['chain', 'osm_ref', 'latitude', 'longitude'],
        'course_store_alias' => ['normalized_label'],
        'course_product_alias' => ['normalized_label'],
        'course_chain' => ['name', 'chain_key'],
        'course_category' => ['name'],
        'course_subcategory' => ['name'],
        'course_offer' => ['note'],
        'course_settings' => ['search_places'],
        'course_receipt' => ['store_chain_guess', 'reading_format', 'detected_payments', 'reading_notes', 'processing_errors'],
        'course_label_reading' => ['reading'],
        'course_offline_action' => ['result'],
        'course_price_observation' => ['source_label', 'place_name', 'source_url'],
        'course_product' => ['image_url', 'research_url', 'compare_label', 'barcode'],
        'course_receipt_line' => ['barcode'],
        'course_product_group' => ['compare_label'],
        'course_picture' => ['source_url', 'data'],
        'course_receipt_format' => ['name', 'detect_text', 'config'],
        'course_import_profile' => ['name', 'mapping'],
        'course_line_hint' => ['chain_key', 'label_hash'],
    ];

    /** Index refaits sur les empreintes: nom => [table, colonnes, unique]. */
    private const INDEXES = [
        'IDX_COURSE_STORE_ALIAS_USER_LABEL' => ['course_store_alias', 'user_id, label_key', false],
        'UNIQ_COURSE_PRODUCT_ALIAS_USER_STORE_LABEL' => ['course_product_alias', 'user_id, store_id, label_key', true],
        'UNIQ_COURSE_CHAIN_USER_KEY' => ['course_chain', 'user_id, name_key', true],
        'UNIQ_COURSE_LINE_HINT_LABEL' => ['course_line_hint', 'user_id, hint_key', true],
        'IDX_COURSE_PRODUCT_USER_BARCODE' => ['course_product', 'user_id, barcode_key', false],
        'IDX_COURSE_LINE_USER_BARCODE' => ['course_receipt_line', 'user_id, barcode_key', false],
    ];

    /** Empreintes sans lesquelles une fiche ne se retrouve plus. */
    private const KEYS = ['course_store_alias' => 'label_key', 'course_product_alias' => 'label_key', 'course_chain' => 'name_key', 'course_line_hint' => 'hint_key'];

    public function getDescription(): string
    {
        return 'Courses : retire les textes lisibles, remplacés par leurs colonnes chiffrées (refusé tant qu\'une valeur lisible reste).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('PRAGMA foreign_keys') !== 0, 'Le contrôle des clés étrangères de SQLite est actif : cette migration n\'a pas été prévue pour ce cas.');
        foreach (self::READABLE as $table => $columns) {
            foreach ($columns as $column) {
                $left = (int) $this->connection->fetchOne(sprintf("SELECT COUNT(*) FROM %1\$s WHERE %2\$s IS NOT NULL AND %2\$s NOT IN ('', '[]', '{}')", $table, $column));
                $this->abortIf($left > 0, sprintf('%d valeur(s) encore lisible(s) dans %s.%s : lancez d\'abord app:courses:encrypt-texts --clear-readable. Rien n\'a été modifié.', $left, $table, $column));
            }
        }
        foreach (self::KEYS as $table => $key) {
            $missing = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s IS NULL', $table, $key));
            $this->abortIf($missing > 0, sprintf('%d ligne(s) sans empreinte dans %s : lancez d\'abord app:courses:encrypt-texts. Rien n\'a été modifié.', $missing, $table));
        }

        // Le premier ne servait a aucune recherche; le second doublait l'index unique des memes colonnes.
        $this->addSql('DROP INDEX IF EXISTS IDX_COURSE_STORE_USER_CHAIN');
        $this->addSql('DROP INDEX IF EXISTS IDX_COURSE_PRODUCT_ALIAS_USER_STORE_LABEL');
        foreach (array_keys(self::INDEXES) as $name) {
            $this->addSql('DROP INDEX IF EXISTS ' . $name);
        }
        foreach (self::READABLE as $table => $columns) {
            foreach ($columns as $column) {
                $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column));
            }
        }
        foreach (self::INDEXES as $name => [$table, $columns, $unique]) {
            $this->addSql(sprintf('CREATE %sINDEX %s ON %s (%s)', $unique ? 'UNIQUE ' : '', $name, $table, $columns));
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les textes lisibles n\'existent plus : revenir en arrière se fait en restaurant la sauvegarde faite juste avant, avec le code qui allait avec.');
    }
}
