<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * course_label_reading creee avant que Version20261223190000 n'ecrive le type de ses deux dates: la table est refaite
 * a l'identique, avec ses lignes, pour que doctrine:schema:validate la reconnaisse. Sans effet sur une base neuve.
 */
final class Version20261223220000 extends AbstractMigration
{
    private const COLUMNS = 'id, user_id, product_id, store_id, public_id, reading, taken_at, created_at';

    public function getDescription(): string
    {
        return 'Courses : type des dates de course_label_reading inscrit dans la base (aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_label_reading AS SELECT ' . self::COLUMNS . ' FROM course_label_reading');
        $this->addSql('DROP TABLE course_label_reading');
        $this->addSql('CREATE TABLE course_label_reading (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL, store_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, reading CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , taken_at DATETIME NOT NULL --(DC2Type:datetime_immutable)
        , created_at DATETIME NOT NULL --(DC2Type:datetime_immutable)
        , CONSTRAINT FK_BE1611B1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BE1611B14584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BE1611B1B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_label_reading (' . self::COLUMNS . ') SELECT ' . self::COLUMNS . ' FROM __temp__course_label_reading');
        $this->addSql('DROP TABLE __temp__course_label_reading');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BE1611B1B5B48B91 ON course_label_reading (public_id)');
        $this->addSql('CREATE INDEX IDX_BE1611B1A76ED395 ON course_label_reading (user_id)');
        $this->addSql('CREATE INDEX IDX_BE1611B14584665A ON course_label_reading (product_id)');
        $this->addSql('CREATE INDEX IDX_BE1611B1B092A811 ON course_label_reading (store_id)');
    }

    public function down(Schema $schema): void
    {
        // Rien a defaire: la table garde les memes colonnes et les memes lignes.
        $this->addSql('SELECT 1');
    }
}
