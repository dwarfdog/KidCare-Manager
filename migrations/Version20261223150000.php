<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses: « Ce prix est juste » (liste « Prix à vérifier »), garde sur l'article. Une colonne nouvelle, rien d'autre.
 */
final class Version20261223150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: date a laquelle l\'utilisateur a confirme le prix d\'un article (course_product.price_checked_at).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN price_checked_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN price_checked_at');
    }
}
