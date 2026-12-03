<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Liste utilisable sans reseau: gestes deja recus (un envoi rejoue n'ajoute rien deux fois; le geste le plus
 * recent l'emporte entre deux appareils) et compteur de version de chaque liste.
 */
final class Version20261203180400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: gestes recus sur les listes et compteur de version des listes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_shop_gesture (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, shopping_list_id INTEGER NOT NULL, gesture_id VARCHAR(40) NOT NULL, item_public_id VARCHAR(26) DEFAULT NULL, op VARCHAR(10) NOT NULL, made_at_ms BIGINT NOT NULL, received_at DATETIME NOT NULL, CONSTRAINT FK_217982E7A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_217982E723245BF9 FOREIGN KEY (shopping_list_id) REFERENCES course_shopping_list (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_COURSE_SHOP_GESTURE_ITEM ON course_shop_gesture (shopping_list_id, item_public_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_SHOP_GESTURE ON course_shop_gesture (user_id, gesture_id)');
        $this->addSql('CREATE INDEX IDX_217982E7A76ED395 ON course_shop_gesture (user_id)');
        $this->addSql('CREATE INDEX IDX_217982E723245BF9 ON course_shop_gesture (shopping_list_id)');
        $this->addSql('ALTER TABLE course_shopping_list ADD COLUMN version INTEGER DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_shop_gesture');
        $this->addSql('ALTER TABLE course_shopping_list DROP COLUMN version');
    }
}
