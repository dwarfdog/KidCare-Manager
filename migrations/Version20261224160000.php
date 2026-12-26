<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Poids ou volume garde par un achat quand son article est reuni a un autre dont le contenu differe. Il tient lieu de
 * contenu de fiche pour cet achat; content_quantity et content_unit ne portent que ce qui est saisi sur la ligne.
 * Vide: le contenu se lit sur la ligne, dans le libelle, sinon sur la fiche de l'article.
 */
final class Version20261224160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : contenu gardé par un achat repris par une autre fiche, à part du contenu saisi (deux colonnes ajoutées, aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN kept_quantity NUMERIC(10, 3) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN kept_unit VARCHAR(12) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_receipt_line DROP COLUMN kept_unit');
        $this->addSql('ALTER TABLE course_receipt_line DROP COLUMN kept_quantity');
    }
}
