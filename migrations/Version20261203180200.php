<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Origine du code-barres d'une fiche: « user » quand l'utilisateur l'a pose ou confirme lui-meme, « ai » quand
 * il vient de la recherche de Claude, vide quand on ne sait pas (fiches d'avant).
 */
final class Version20261203180200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: origine du code-barres d\'une fiche produit.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN barcode_source VARCHAR(8) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN barcode_source');
    }
}
