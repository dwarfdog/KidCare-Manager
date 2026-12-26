<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reference par identifiant de la categorie de la Banque prise par defaut par les Courses.
 * course_settings: categorie du compte. course_receipt: categorie propre a un ticket.
 * course_settings est initialisee avec l'unique categorie active nommee « Alimentation »; a defaut, ou en cas de
 * doublon, la colonne reste vide. course_receipt n'est pas initialisee.
 */
final class Version20261224060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : catégorie de la Banque de repli retenue par son identifiant (deux colonnes ajoutées, aucun montant ne change).';
    }

    public function up(Schema $schema): void
    {
        foreach (['course_settings' => 'IDX_4CF1CD933F6A8FCD', 'course_receipt' => 'IDX_5B5AB3A93F6A8FCD'] as $table => $index) {
            $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN fallback_bank_category_id INTEGER DEFAULT NULL REFERENCES bank_category (id) ON DELETE SET NULL', $table));
            $this->addSql(sprintf('CREATE INDEX %s ON %s (fallback_bank_category_id)', $index, $table));
        }
        $named = "FROM bank_category c WHERE c.user_id = course_settings.user_id AND LOWER(c.name) = 'alimentation' AND c.archived_at IS NULL";
        $this->addSql(sprintf('UPDATE course_settings SET fallback_bank_category_id = (SELECT c.id %1$s) WHERE (SELECT COUNT(*) %1$s) = 1', $named));
    }

    public function down(Schema $schema): void
    {
        foreach (['course_settings' => 'IDX_4CF1CD933F6A8FCD', 'course_receipt' => 'IDX_5B5AB3A93F6A8FCD'] as $table => $index) {
            $this->addSql(sprintf('DROP INDEX %s', $index));
            $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN fallback_bank_category_id', $table));
        }
    }
}
