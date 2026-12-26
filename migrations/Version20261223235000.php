<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rangement complet du catalogue par lot (Message Batches): les rangements, leurs demandes, et ce qui a ete paye au
 * tarif du lot.
 */
final class Version20261223235000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : rangement complet du catalogue par lot (deux tables nouvelles) et demandes payées au tarif du lot (une colonne, fausse pour toutes les demandes existantes).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_tidy_run (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, status VARCHAR(12) NOT NULL, summary CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , created_at DATETIME NOT NULL --(DC2Type:datetime_immutable)
        , checked_at DATETIME DEFAULT NULL --(DC2Type:datetime_immutable)
        , ended_at DATETIME DEFAULT NULL --(DC2Type:datetime_immutable)
        , CONSTRAINT FK_A15C89B7A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A15C89B7B5B48B91 ON course_tidy_run (public_id)');
        $this->addSql('CREATE INDEX IDX_A15C89B7A76ED395 ON course_tidy_run (user_id)');
        $this->addSql('CREATE TABLE course_tidy_request (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, run_id INTEGER NOT NULL, category_id INTEGER DEFAULT NULL, ai_usage_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, part SMALLINT NOT NULL, parts SMALLINT NOT NULL, products CLOB NOT NULL --(DC2Type:json)
        , model VARCHAR(40) NOT NULL, status VARCHAR(10) NOT NULL, resent BOOLEAN DEFAULT 0 NOT NULL, batch_id VARCHAR(80) DEFAULT NULL, sent_at DATETIME DEFAULT NULL --(DC2Type:datetime_immutable)
        , paid NUMERIC(10, 4) DEFAULT \'0.0000\' NOT NULL, encrypted_types CLOB DEFAULT NULL, encrypted_notes CLOB DEFAULT NULL, error VARCHAR(500) DEFAULT NULL, CONSTRAINT FK_583BCCAB84E3FEC4 FOREIGN KEY (run_id) REFERENCES course_tidy_run (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_583BCCAB12469DE2 FOREIGN KEY (category_id) REFERENCES course_category (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_583BCCAB3EB660FA FOREIGN KEY (ai_usage_id) REFERENCES course_ai_usage (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_583BCCABB5B48B91 ON course_tidy_request (public_id)');
        $this->addSql('CREATE INDEX IDX_583BCCAB84E3FEC4 ON course_tidy_request (run_id)');
        $this->addSql('CREATE INDEX IDX_583BCCAB12469DE2 ON course_tidy_request (category_id)');
        $this->addSql('CREATE INDEX IDX_583BCCAB3EB660FA ON course_tidy_request (ai_usage_id);');
        $this->addSql('ALTER TABLE course_ai_usage ADD COLUMN by_batch BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_tidy_request');
        $this->addSql('DROP TABLE course_tidy_run');
        $this->addSql('ALTER TABLE course_ai_usage DROP COLUMN by_batch');
    }
}
