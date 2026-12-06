<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Supprime les deux plafonds en nombre d'appels (lectures automatiques par mois, produits recherches
 * automatiquement par mois): le budget Claude du compte (palier, garde-fou) limite les appels.
 */
final class Version20261203190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: suppression des plafonds en nombre d\'appels (le budget Claude limite les appels).';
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
