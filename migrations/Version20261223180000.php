<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, « Budget courses »: l'objectif de depenses en vigueur a partir d'une periode de paie. Une table nouvelle,
 * rien d'existant n'est touche.
 */
final class Version20261223180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : objectif de dépenses par période de paie, avec son historique (nouvelle table course_budget).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_budget (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, period_key VARCHAR(7) NOT NULL, amount_cents INTEGER DEFAULT NULL, excluded_families CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , family_amounts CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , updated_at DATETIME NOT NULL, CONSTRAINT FK_DDCA3636A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_BUDGET_USER_PERIOD ON course_budget (user_id, period_key)');
        $this->addSql('CREATE INDEX IDX_DDCA3636A76ED395 ON course_budget (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_budget');
    }
}
