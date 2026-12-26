<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nombre d'unites propre a un achat, note sur sa ligne de ticket quand son article est reuni a un autre dont le paquet
 * compte un autre nombre d'unites. Vide: le nombre d'unites se lit dans le libelle, sinon sur la fiche de l'article.
 * Les lignes deja enregistrees restent vides.
 */
final class Version20261224140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : nombre d\'unités propre à un achat repris par une autre fiche (une colonne ajoutée, aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN unit_count NUMERIC(10, 3) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_receipt_line DROP COLUMN unit_count');
    }
}
