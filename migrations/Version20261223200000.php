<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, « Consignes »: la consigne d'un article (null = inconnue, 0 = pas de consigne) et sa marque de saisie
 * manuelle. Aucun article existant ne change.
 */
final class Version20261223200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : consigne d\'un article (2 colonnes, vides pour les articles existants).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN deposit_amount NUMERIC(10, 2) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN deposit_by_user BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN deposit_amount');
        $this->addSql('ALTER TABLE course_product DROP COLUMN deposit_by_user');
    }
}
