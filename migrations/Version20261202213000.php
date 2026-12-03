<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les familles de produits creees par defaut l'avaient ete sans accents ("Epicerie salee"). Seules
 * celles qui portent encore exactement leur nom d'origine sont corrigees: une famille renommee par
 * l'utilisateur n'est pas touchee.
 */
final class Version20261202213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: accents des noms des familles de produits creees par defaut.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Fruits & Légumes', 'Fruits & Legumes']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Crèmerie & Produits laitiers', 'Cremerie & Produits laitiers']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Épicerie salée', 'Epicerie salee']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Épicerie sucrée', 'Epicerie sucree']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Surgelés', 'Surgeles']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Hygiène & Beauté', 'Hygiene & Beaute']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Bébé', 'Bebe']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Vêtements', 'Vetements']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Maison & Décoration', 'Maison & Decoration']);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Fruits & Legumes', 'Fruits & Légumes']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Cremerie & Produits laitiers', 'Crèmerie & Produits laitiers']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Epicerie salee', 'Épicerie salée']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Epicerie sucree', 'Épicerie sucrée']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Surgeles', 'Surgelés']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Hygiene & Beaute', 'Hygiène & Beauté']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Bebe', 'Bébé']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Vetements', 'Vêtements']);
        $this->addSql('UPDATE course_category SET name = ? WHERE name = ? AND is_default = 1', ['Maison & Decoration', 'Maison & Décoration']);
    }
}
