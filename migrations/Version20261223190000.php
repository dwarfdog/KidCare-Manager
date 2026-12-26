<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, « Photo de l'étiquette »: les lectures d'etiquettes prises sans reseau, en attente de validation (table
 * nouvelle), et le contenu propre a une offre (« Pour ce prix seulement »), absent des offres existantes.
 */
final class Version20261223190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : étiquettes de rayon lues en attente de validation (nouvelle table course_label_reading) et contenu propre à une offre (3 colonnes facultatives).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_label_reading (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL, store_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, reading CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , taken_at DATETIME NOT NULL --(DC2Type:datetime_immutable)
        , created_at DATETIME NOT NULL --(DC2Type:datetime_immutable)
        , CONSTRAINT FK_BE1611B1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BE1611B14584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BE1611B1B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BE1611B1B5B48B91 ON course_label_reading (public_id)');
        $this->addSql('CREATE INDEX IDX_BE1611B1A76ED395 ON course_label_reading (user_id)');
        $this->addSql('CREATE INDEX IDX_BE1611B14584665A ON course_label_reading (product_id)');
        $this->addSql('CREATE INDEX IDX_BE1611B1B092A811 ON course_label_reading (store_id)');
        $this->addSql('ALTER TABLE course_offer ADD COLUMN content_quantity NUMERIC(10, 3) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_offer ADD COLUMN content_unit VARCHAR(12) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_offer ADD COLUMN unit_count NUMERIC(10, 3) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_label_reading');
        $this->addSql('ALTER TABLE course_offer DROP COLUMN content_quantity');
        $this->addSql('ALTER TABLE course_offer DROP COLUMN content_unit');
        $this->addSql('ALTER TABLE course_offer DROP COLUMN unit_count');
    }
}
