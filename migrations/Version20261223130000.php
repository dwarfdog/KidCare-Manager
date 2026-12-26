<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses: ce que Claude propose pour un libelle de ticket qu'aucun article ne reconnait (type de produit, marque,
 * precision, contenu, famille), garde par compte, enseigne et empreinte du libelle. Une table nouvelle, rien d'autre.
 */
final class Version20261223130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: indices de Claude pour les lignes de ticket non reconnues (nouvelle table course_line_hint).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_line_hint (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, chain_key VARCHAR(80) DEFAULT \'\' NOT NULL, label_hash VARCHAR(64) NOT NULL, encrypted_hint CLOB NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_3D2AB026A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_3D2AB026B5B48B91 ON course_line_hint (public_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_LINE_HINT_LABEL ON course_line_hint (user_id, chain_key, label_hash)');
        $this->addSql('CREATE INDEX IDX_3D2AB026A76ED395 ON course_line_hint (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_line_hint');
    }
}
