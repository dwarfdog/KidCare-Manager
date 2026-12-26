<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Migration ecrite manuellement: SQLite ne sait pas ajouter une cle etrangere a une table existante autrement que par
 * ADD COLUMN ... REFERENCES, et reconstruire course_product ferait jouer les suppressions en cascade de ses tables
 * filles.
 */
final class Version20261202174000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: nom usuel des produits, marque, photo, recherche par Claude, propositions de rapprochement.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_product_group (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, encrypted_name VARCHAR(2048) NOT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_F117B40A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F117B40B5B48B91 ON course_product_group (public_id);');
        $this->addSql('CREATE INDEX IDX_F117B40A76ED395 ON course_product_group (user_id);');
        $this->addSql('CREATE INDEX IDX_COURSE_PRODUCT_GROUP_USER_ARCHIVE ON course_product_group (user_id, archived_at);');
        $this->addSql('ALTER TABLE course_product ADD COLUMN product_group_id INTEGER DEFAULT NULL REFERENCES course_product_group (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN encrypted_brand VARCHAR(1024) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN image_url VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN category_by_user BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN researched_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN research_source VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN research_confidence VARCHAR(8) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN research_url VARCHAR(500) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_DB89014135E4B3D0 ON course_product (product_group_id)');
        $this->addSql('CREATE TABLE course_product_merge_suggestion (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL, target_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, encrypted_reason VARCHAR(2048) NOT NULL, status VARCHAR(10) NOT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, CONSTRAINT FK_BEC9CF4EA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BEC9CF4E4584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BEC9CF4E158E0B66 FOREIGN KEY (target_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BEC9CF4EB5B48B91 ON course_product_merge_suggestion (public_id);');
        $this->addSql('CREATE INDEX IDX_BEC9CF4EA76ED395 ON course_product_merge_suggestion (user_id);');
        $this->addSql('CREATE INDEX IDX_BEC9CF4E4584665A ON course_product_merge_suggestion (product_id);');
        $this->addSql('CREATE INDEX IDX_BEC9CF4E158E0B66 ON course_product_merge_suggestion (target_id);');
        $this->addSql('CREATE INDEX IDX_COURSE_MERGE_SUGGESTION_USER_STATUS ON course_product_merge_suggestion (user_id, status);');
        $this->addSql('ALTER TABLE course_ai_usage ADD COLUMN purpose VARCHAR(10) DEFAULT \'reading\' NOT NULL');
        $this->addSql('ALTER TABLE course_ai_usage ADD COLUMN web_searches INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_ai_usage ADD COLUMN products INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN product_research_auto BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN product_ai_model VARCHAR(40) DEFAULT \'claude-opus-5-5\' NOT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN product_research_monthly_cap INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('UPDATE course_product SET category_by_user = 1 WHERE public_id IN (SELECT entity_public_id FROM course_audit_log WHERE action = \'courses.product.update\' AND entity_type = \'course_product\')');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restaurer la sauvegarde de la base faite avant la migration.');
    }
}
