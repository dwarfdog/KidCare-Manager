<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reglages du parcours de courses (nombre maximal de magasins, gain minimal qui justifie un magasin de
 * plus) et case « avance » qui montre la recherche payante des prix du jour par Claude.
 */
final class Version20261203160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: reglages du parcours (magasins au plus, gain minimal) et recherche des prix du jour reservee au mode avance.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_settings ADD COLUMN route_max_stores INTEGER DEFAULT 2 NOT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN route_min_gain_cents INTEGER DEFAULT 300 NOT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN day_prices_enabled BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_settings DROP COLUMN route_max_stores');
        $this->addSql('ALTER TABLE course_settings DROP COLUMN route_min_gain_cents');
        $this->addSql('ALTER TABLE course_settings DROP COLUMN day_prices_enabled');
    }
}
