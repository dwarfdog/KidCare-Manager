<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Origine de l'unite de comparaison gardee sur un article sans type de produit: choisie a la main (vrai) ou reprise
 * d'un type dont l'unite avait ete posee par un traitement automatique (faux). L'origine des unites deja enregistrees
 * n'est pas connue: elles restent considerees comme choisies a la main.
 */
final class Version20261224081500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : origine de l\'unité de comparaison d\'un article sans type de produit (une colonne ajoutée, aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN compare_by_user BOOLEAN DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product DROP COLUMN compare_by_user');
    }
}
