<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: contenance et nombre d\'unites proposes par Claude, a confirmer par l\'utilisateur.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN proposed_quantity NUMERIC(10, 3) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN proposed_unit VARCHAR(12) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN proposed_count NUMERIC(10, 3) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN proposed_quantity');
        $this->addSql('ALTER TABLE course_product DROP COLUMN proposed_unit');
        $this->addSql('ALTER TABLE course_product DROP COLUMN proposed_count');
    }
}
