<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ecrite a la main, comme la precedente: SQLite n'ajoute une cle etrangere a une table existante que
 * par ADD COLUMN ... REFERENCES.
 */
final class Version20261202203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: sous-categories, unite de comparaison des noms usuels, images gardees dans la base, enseignes et logos, liste de courses par nom usuel, prix du jour.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_subcategory (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, category_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, name VARCHAR(120) NOT NULL, position INTEGER DEFAULT 0 NOT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_79B2949CA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_79B2949C12469DE2 FOREIGN KEY (category_id) REFERENCES course_category (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_79B2949CB5B48B91 ON course_subcategory (public_id)');
        $this->addSql('CREATE INDEX IDX_79B2949CA76ED395 ON course_subcategory (user_id)');
        $this->addSql('CREATE INDEX IDX_79B2949C12469DE2 ON course_subcategory (category_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_SUBCATEGORY_USER_CATEGORY ON course_subcategory (user_id, category_id)');
        $this->addSql('CREATE TABLE course_picture (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, mime VARCHAR(40) NOT NULL, data CLOB NOT NULL, width INTEGER NOT NULL, height INTEGER NOT NULL, source VARCHAR(20) NOT NULL, source_url VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_1E184A65A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1E184A65B5B48B91 ON course_picture (public_id)');
        $this->addSql('CREATE INDEX IDX_1E184A65A76ED395 ON course_picture (user_id)');
        $this->addSql('CREATE TABLE course_chain (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, name VARCHAR(120) NOT NULL, chain_key VARCHAR(120) NOT NULL, picture_ref VARCHAR(26) DEFAULT NULL, logo_checked_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_58A91F22A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_58A91F22B5B48B91 ON course_chain (public_id)');
        $this->addSql('CREATE INDEX IDX_58A91F22A76ED395 ON course_chain (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_CHAIN_USER_KEY ON course_chain (user_id, chain_key)');
        $this->addSql('ALTER TABLE course_product ADD COLUMN subcategory_id INTEGER DEFAULT NULL REFERENCES course_subcategory (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN unit_count NUMERIC(10, 3) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN picture_ref VARCHAR(26) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN content_source VARCHAR(10) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_DB8901415DC6FE57 ON course_product (subcategory_id)');
        $this->addSql('ALTER TABLE course_product_group ADD COLUMN compare_unit VARCHAR(8) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product_group ADD COLUMN compare_label VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product_group ADD COLUMN compare_by_user BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_product_group ADD COLUMN picture_ref VARCHAR(26) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_shopping_list_item ADD COLUMN product_group_id INTEGER DEFAULT NULL REFERENCES course_product_group (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE course_shopping_list_item ADD COLUMN encrypted_brand VARCHAR(1024) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_D6181C3835E4B3D0 ON course_shopping_list_item (product_group_id)');
        $this->addSql('ALTER TABLE course_shopping_list ADD COLUMN prices_requested_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_shopping_list ADD COLUMN prices_refreshed_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_shopping_list ADD COLUMN prices_note VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE TABLE course_day_price (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_group_id INTEGER DEFAULT NULL, product_id INTEGER DEFAULT NULL, store_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, chain VARCHAR(120) NOT NULL, source VARCHAR(20) NOT NULL, label VARCHAR(255) NOT NULL, price NUMERIC(10, 4) NOT NULL, unit VARCHAR(12) NOT NULL, content_quantity NUMERIC(10, 3) DEFAULT NULL, content_unit VARCHAR(12) DEFAULT NULL, unit_count NUMERIC(10, 3) DEFAULT NULL, discounted BOOLEAN DEFAULT 0 NOT NULL, source_url VARCHAR(500) DEFAULT NULL, confidence VARCHAR(8) NOT NULL, observed_on DATE NOT NULL, fetched_at DATETIME NOT NULL, CONSTRAINT FK_F1A4DE91A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1A4DE9135E4B3D0 FOREIGN KEY (product_group_id) REFERENCES course_product_group (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1A4DE914584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1A4DE91B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F1A4DE91B5B48B91 ON course_day_price (public_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE91A76ED395 ON course_day_price (user_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE9135E4B3D0 ON course_day_price (product_group_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE914584665A ON course_day_price (product_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE91B092A811 ON course_day_price (store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_DAY_PRICE_USER_GROUP ON course_day_price (user_id, product_group_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_DAY_PRICE_USER_PRODUCT ON course_day_price (user_id, product_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restaurer la sauvegarde de la base faite avant la migration.');
    }
}
