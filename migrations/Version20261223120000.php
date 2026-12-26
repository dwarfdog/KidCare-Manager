<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses: marques de saisie manuelle du type d'un article, de sa precision et du nom d'un type. Le rangement
 * automatique du catalogue par Claude ignore les champs marques.
 */
final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: type d\'un article, précision et nom d\'un type choisis par l\'utilisateur (Claude n\'y touche plus).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN precision_by_user BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN group_by_user BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_product_group ADD COLUMN name_by_user BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN precision_by_user');
        $this->addSql('ALTER TABLE course_product DROP COLUMN group_by_user');
        $this->addSql('ALTER TABLE course_product_group DROP COLUMN name_by_user');
    }
}
