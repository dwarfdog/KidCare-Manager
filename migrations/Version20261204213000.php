<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses: l'unite de comparaison d'un article qui n'a pas de nom usuel est gardee sur l'article lui-meme
 * (piece, kg ou l; null = automatique). Quand l'article recoit un nom usuel, elle passe a ce nom.
 */
final class Version20261204213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: colonne course_product.compare_unit (unite de comparaison d\'un article sans nom usuel).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN compare_unit VARCHAR(10) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN compare_unit');
    }
}
