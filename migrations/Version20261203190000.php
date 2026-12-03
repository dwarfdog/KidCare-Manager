<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les deux anciens plafonds en nombre d'appels (lectures automatiques par mois, produits recherches
 * automatiquement par mois) disparaissent: le budget Claude du compte (palier, garde-fou) les remplace.
 */
final class Version20261203190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: suppression des anciens plafonds en nombre d\'appels, remplaces par le budget Claude.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_settings DROP COLUMN ai_monthly_cap');
        $this->addSql('ALTER TABLE course_settings DROP COLUMN product_research_monthly_cap');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_settings ADD COLUMN ai_monthly_cap INTEGER DEFAULT 50 NOT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN product_research_monthly_cap INTEGER DEFAULT 0 NOT NULL');
    }
}
