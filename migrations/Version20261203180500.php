<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Journal des changements proposes ou faits par Claude sur le catalogue, avec l'etat d'avant: ils peuvent
 * etre acceptes, refuses ou annules apres coup.
 */
final class Version20261203180500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: journal des changements de Claude.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_ai_change (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, batch_id VARCHAR(26) NOT NULL, kind VARCHAR(16) NOT NULL, status VARCHAR(10) NOT NULL, encrypted_before CLOB NOT NULL, encrypted_after CLOB NOT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, CONSTRAINT FK_C41CBCA8A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C41CBCA84584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C41CBCA8B5B48B91 ON course_ai_change (public_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_AI_CHANGE_USER_BATCH ON course_ai_change (user_id, batch_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_AI_CHANGE_USER_STATUS ON course_ai_change (user_id, status)');
        $this->addSql('CREATE INDEX IDX_C41CBCA8A76ED395 ON course_ai_change (user_id)');
        $this->addSql('CREATE INDEX IDX_C41CBCA84584665A ON course_ai_change (product_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_ai_change');
    }
}
