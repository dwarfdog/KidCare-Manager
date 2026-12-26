<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, catalogue par « type de produit »:
 *  - un article porte une precision (« râpé », « demi-sel ») et, tant qu'il n'a pas de type, le nom de son
 *    unite comptee;
 *  - une ligne de ticket peut porter son propre poids, volume ou nombre de pieces (marchandise au poids
 *    variable dont le poids n'est pas imprime);
 *  - l'ancienne comparaison « a la piece » devient « à l'unité » sans nom d'unite (affichee « pièce »);
 *  - l'ancien contenu « lot de N » devient le nombre d'unites du paquet (quand celui-ci est vide), et
 *    l'unite « piece » disparait des contenus.
 * Les quatre mises a jour de donnees ne font rien la seconde fois (elles ne trouvent plus rien a changer).
 */
final class Version20261223090000 extends AbstractMigration
{
    /**
     * Les mises a jour de donnees, dans l'ordre. Sans effet la seconde fois.
     * (Exposees pour le test des regles: tests/Functional/CourseCatalogueModelTest.php.)
     */
    public const DATA_FIXES = [
        // « A la piece » devient « à l'unité » sans nom d'unite: le prix divise par le nombre d'unites du paquet.
        "UPDATE course_product_group SET compare_unit = 'unit', compare_label = NULL WHERE compare_unit = 'piece'",
        "UPDATE course_product SET compare_unit = 'unit' WHERE compare_unit = 'piece'",
        // « Lot de N »: N devient le nombre d'unites du paquet quand celui-ci n'est pas deja renseigne, puis
        // le contenu « piece » est retire (un contenu ne se donne plus qu'en g, kg, ml ou l).
        "UPDATE course_product SET unit_count = package_quantity WHERE content_unit = 'piece' AND unit_count IS NULL AND package_quantity IS NOT NULL AND package_quantity > 0",
        "UPDATE course_product SET package_quantity = NULL, content_unit = NULL WHERE content_unit = 'piece'",
        // Meme regle pour une proposition de Claude en attente et pour les prix releves hors ticket.
        "UPDATE course_product SET proposed_count = proposed_quantity WHERE proposed_unit = 'piece' AND proposed_count IS NULL AND proposed_quantity IS NOT NULL AND proposed_quantity > 0",
        "UPDATE course_product SET proposed_quantity = NULL, proposed_unit = NULL WHERE proposed_unit = 'piece'",
        "UPDATE course_price_observation SET unit_count = content_quantity WHERE content_unit = 'piece' AND unit_count IS NULL AND content_quantity IS NOT NULL AND content_quantity > 0",
        "UPDATE course_price_observation SET content_quantity = NULL, content_unit = NULL WHERE content_unit = 'piece'",
    ];

    public function getDescription(): string
    {
        return 'Courses: précision d\'un article, contenu d\'une ligne de ticket, comparaison « à la pièce » fondue dans « à l\'unité », « lot de N » devenu nombre d\'unités.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_product ADD COLUMN encrypted_precision VARCHAR(1024) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN compare_label VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN content_quantity NUMERIC(10, 3) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN content_unit VARCHAR(12) DEFAULT NULL');

        foreach (self::DATA_FIXES as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        // Les anciens « lot de N » et « a la piece » ne se distinguent plus de ce qu'ils sont devenus.
        $this->throwIrreversibleMigrationException('Restaurer la sauvegarde de la base faite avant la migration.');
    }
}
