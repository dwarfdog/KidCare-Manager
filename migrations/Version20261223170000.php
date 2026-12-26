<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, « À racheter bientôt »: types et familles exclus des propositions. Deux colonnes nouvelles, rien d'autre.
 */
final class Version20261223170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: « Ne plus proposer » (course_product_group.rebuy_hidden_at) et familles exclues de « À racheter bientôt » (course_category.rebuy_excluded).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product_group ADD COLUMN rebuy_hidden_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_category ADD COLUMN rebuy_excluded BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product_group DROP COLUMN rebuy_hidden_at');
        $this->addSql('ALTER TABLE course_category DROP COLUMN rebuy_excluded');
    }
}
