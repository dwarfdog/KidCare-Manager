<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Budget de Claude par compte: palier choisi par l'utilisateur (5, 10 ou 15 dollars par mois), palier marque
 * paye par un administrateur avec sa date, et garde-fou en dollars applique aux comptes administrateurs.
 */
final class Version20261203180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: budget de Claude par compte (palier choisi, palier paye, date, garde-fou des administrateurs).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_settings ADD COLUMN ai_plan_chosen INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN ai_plan_paid INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN ai_plan_paid_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN ai_admin_cap INTEGER DEFAULT 100 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_settings DROP COLUMN ai_plan_chosen');
        $this->addSql('ALTER TABLE course_settings DROP COLUMN ai_plan_paid');
        $this->addSql('ALTER TABLE course_settings DROP COLUMN ai_plan_paid_at');
        $this->addSql('ALTER TABLE course_settings DROP COLUMN ai_admin_cap');
    }
}
