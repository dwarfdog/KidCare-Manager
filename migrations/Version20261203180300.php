<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ordre des rayons par magasin, appris des coches faites en mode « Au magasin »: rang moyen et nombre de
 * passages par famille.
 */
final class Version20261203180300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: ordre des rayons appris par magasin.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_store_aisle (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, store_id INTEGER NOT NULL, category_id INTEGER NOT NULL, last_list_id INTEGER DEFAULT NULL, rank_average NUMERIC(8, 3) DEFAULT \'0.000\' NOT NULL, passes INTEGER DEFAULT 0 NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_8E2910D1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8E2910D1B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8E2910D112469DE2 FOREIGN KEY (category_id) REFERENCES course_category (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_8E2910D15B222AC3 FOREIGN KEY (last_list_id) REFERENCES course_shopping_list (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_STORE_AISLE ON course_store_aisle (store_id, category_id)');
        $this->addSql('CREATE INDEX IDX_8E2910D1A76ED395 ON course_store_aisle (user_id)');
        $this->addSql('CREATE INDEX IDX_8E2910D1B092A811 ON course_store_aisle (store_id)');
        $this->addSql('CREATE INDEX IDX_8E2910D112469DE2 ON course_store_aisle (category_id)');
        $this->addSql('CREATE INDEX IDX_8E2910D15B222AC3 ON course_store_aisle (last_list_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_store_aisle');
    }
}
