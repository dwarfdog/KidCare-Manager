<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, chantier de novembre 2026 (suite): formats de ticket decrits par l'utilisateur, reglages
 * et compteur de la lecture par Claude, offres saisies, prix publics (Open Prices), magasins du secteur
 * (identifiant OpenStreetMap, position, magasin d'habitude), article libre dans une liste de courses,
 * fichiers de ticket chiffres.
 */
final class Version20261130154933 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: formats de ticket, lecture par Claude, offres, prix publics, magasins du secteur, article libre, fichiers chiffres.';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE course_ai_usage (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, receipt_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, model VARCHAR(40) NOT NULL, trigger_kind VARCHAR(8) NOT NULL, status VARCHAR(8) NOT NULL, input_tokens INTEGER DEFAULT 0 NOT NULL, output_tokens INTEGER DEFAULT 0 NOT NULL, estimated_cost NUMERIC(10, 4) DEFAULT \'0.0000\' NOT NULL, adopted BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_25E80863A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_25E808632B5CA896 FOREIGN KEY (receipt_id) REFERENCES course_receipt (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_25E80863B5B48B91 ON course_ai_usage (public_id)');
        $this->addSql('CREATE INDEX IDX_25E80863A76ED395 ON course_ai_usage (user_id)');
        $this->addSql('CREATE INDEX IDX_25E808632B5CA896 ON course_ai_usage (receipt_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_AI_USAGE_USER_DATE ON course_ai_usage (user_id, created_at)');
        $this->addSql('CREATE TABLE course_external_price (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL, store_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, source VARCHAR(20) NOT NULL, source_id VARCHAR(40) NOT NULL, price NUMERIC(10, 4) NOT NULL, currency VARCHAR(3) DEFAULT \'EUR\' NOT NULL, discounted BOOLEAN DEFAULT 0 NOT NULL, observed_on DATE NOT NULL, place_name VARCHAR(160) DEFAULT NULL, fetched_at DATETIME NOT NULL, CONSTRAINT FK_749B66EA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_749B66E4584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_749B66EB092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_749B66EB5B48B91 ON course_external_price (public_id)');
        $this->addSql('CREATE INDEX IDX_749B66EA76ED395 ON course_external_price (user_id)');
        $this->addSql('CREATE INDEX IDX_749B66E4584665A ON course_external_price (product_id)');
        $this->addSql('CREATE INDEX IDX_749B66EB092A811 ON course_external_price (store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_EXT_PRICE_USER_PRODUCT ON course_external_price (user_id, product_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_EXT_PRICE_SOURCE ON course_external_price (user_id, source, source_id)');
        $this->addSql('CREATE TABLE course_offer (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL, store_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, unit_price NUMERIC(10, 4) NOT NULL, unit VARCHAR(12) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, note VARCHAR(255) DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_C07D80D6A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C07D80D64584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C07D80D6B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C07D80D6B5B48B91 ON course_offer (public_id)');
        $this->addSql('CREATE INDEX IDX_C07D80D6A76ED395 ON course_offer (user_id)');
        $this->addSql('CREATE INDEX IDX_C07D80D6B092A811 ON course_offer (store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_OFFER_USER_END ON course_offer (user_id, ends_on)');
        $this->addSql('CREATE INDEX IDX_COURSE_OFFER_PRODUCT ON course_offer (product_id)');
        $this->addSql('CREATE TABLE course_receipt_format (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, name VARCHAR(120) NOT NULL, detect_text VARCHAR(120) NOT NULL, country VARCHAR(2) DEFAULT \'FR\' NOT NULL, config CLOB NOT NULL --(DC2Type:json)
        , archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_74B3DF3A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_74B3DF3B5B48B91 ON course_receipt_format (public_id)');
        $this->addSql('CREATE INDEX IDX_74B3DF3A76ED395 ON course_receipt_format (user_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_FORMAT_USER_ARCHIVE ON course_receipt_format (user_id, archived_at)');
        $this->addSql('CREATE TABLE course_settings (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, ai_auto_enabled BOOLEAN DEFAULT 1 NOT NULL, ai_model VARCHAR(40) DEFAULT \'claude-opus-5-5\' NOT NULL, ai_monthly_cap INTEGER DEFAULT 50 NOT NULL, search_places CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , search_radius_km INTEGER DEFAULT 10 NOT NULL, price_max_age_days INTEGER DEFAULT 180 NOT NULL, CONSTRAINT FK_4CF1CD93A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4CF1CD93B5B48B91 ON course_settings (public_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_SETTINGS_USER ON course_settings (user_id)');
        $this->addSql('ALTER TABLE course_attachment ADD COLUMN encrypted BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN off_checked_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_shopping_list_item AS SELECT id, shopping_list_id, product_id, public_id, desired_quantity, unit, checked, created_at FROM course_shopping_list_item');
        $this->addSql('DROP TABLE course_shopping_list_item');
        $this->addSql('CREATE TABLE course_shopping_list_item (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, shopping_list_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, desired_quantity NUMERIC(10, 3) NOT NULL, unit VARCHAR(12) NOT NULL, checked BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, encrypted_label VARCHAR(2048) DEFAULT NULL, CONSTRAINT FK_D6181C3823245BF9 FOREIGN KEY (shopping_list_id) REFERENCES course_shopping_list (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_D6181C384584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_shopping_list_item (id, shopping_list_id, product_id, public_id, desired_quantity, unit, checked, created_at) SELECT id, shopping_list_id, product_id, public_id, desired_quantity, unit, checked, created_at FROM __temp__course_shopping_list_item');
        $this->addSql('DROP TABLE __temp__course_shopping_list_item');
        $this->addSql('CREATE INDEX IDX_COURSE_LIST_ITEM_LIST ON course_shopping_list_item (shopping_list_id)');
        $this->addSql('CREATE INDEX IDX_D6181C384584665A ON course_shopping_list_item (product_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D6181C38B5B48B91 ON course_shopping_list_item (public_id)');
        $this->addSql('ALTER TABLE course_store ADD COLUMN osm_ref VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_store ADD COLUMN latitude NUMERIC(9, 6) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_store ADD COLUMN longitude NUMERIC(9, 6) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_store ADD COLUMN usual BOOLEAN DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE course_ai_usage');
        $this->addSql('DROP TABLE course_external_price');
        $this->addSql('DROP TABLE course_offer');
        $this->addSql('DROP TABLE course_receipt_format');
        $this->addSql('DROP TABLE course_settings');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_attachment AS SELECT id, user_id, receipt_id, public_id, encrypted_original_name, mime_type, size_bytes, content, content_hash, archived_at, created_at FROM course_attachment');
        $this->addSql('DROP TABLE course_attachment');
        $this->addSql('CREATE TABLE course_attachment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, receipt_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, encrypted_original_name VARCHAR(1024) NOT NULL, mime_type VARCHAR(120) NOT NULL, size_bytes INTEGER NOT NULL, content BLOB NOT NULL, content_hash VARCHAR(64) NOT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_A6BD9738A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_A6BD97382B5CA896 FOREIGN KEY (receipt_id) REFERENCES course_receipt (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_attachment (id, user_id, receipt_id, public_id, encrypted_original_name, mime_type, size_bytes, content, content_hash, archived_at, created_at) SELECT id, user_id, receipt_id, public_id, encrypted_original_name, mime_type, size_bytes, content, content_hash, archived_at, created_at FROM __temp__course_attachment');
        $this->addSql('DROP TABLE __temp__course_attachment');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A6BD9738B5B48B91 ON course_attachment (public_id)');
        $this->addSql('CREATE INDEX IDX_A6BD9738A76ED395 ON course_attachment (user_id)');
        $this->addSql('CREATE INDEX IDX_A6BD97382B5CA896 ON course_attachment (receipt_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_ATTACHMENT_USER_RECEIPT ON course_attachment (user_id, receipt_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_product AS SELECT id, user_id, category_id, public_id, encrypted_name, default_unit, package_quantity, content_unit, barcode, encrypted_german_name, archived_at, created_at FROM course_product');
        $this->addSql('DROP TABLE course_product');
        $this->addSql('CREATE TABLE course_product (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, category_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, encrypted_name VARCHAR(2048) NOT NULL, default_unit VARCHAR(12) NOT NULL, package_quantity NUMERIC(10, 3) DEFAULT NULL, content_unit VARCHAR(12) DEFAULT NULL, barcode VARCHAR(14) DEFAULT NULL, encrypted_german_name VARCHAR(2048) DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_DB890141A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_DB89014112469DE2 FOREIGN KEY (category_id) REFERENCES course_category (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_product (id, user_id, category_id, public_id, encrypted_name, default_unit, package_quantity, content_unit, barcode, encrypted_german_name, archived_at, created_at) SELECT id, user_id, category_id, public_id, encrypted_name, default_unit, package_quantity, content_unit, barcode, encrypted_german_name, archived_at, created_at FROM __temp__course_product');
        $this->addSql('DROP TABLE __temp__course_product');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_DB890141B5B48B91 ON course_product (public_id)');
        $this->addSql('CREATE INDEX IDX_DB890141A76ED395 ON course_product (user_id)');
        $this->addSql('CREATE INDEX IDX_DB89014112469DE2 ON course_product (category_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRODUCT_USER_ARCHIVE ON course_product (user_id, archived_at)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRODUCT_USER_CATEGORY ON course_product (user_id, category_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_shopping_list_item AS SELECT id, shopping_list_id, product_id, public_id, desired_quantity, unit, checked, created_at FROM course_shopping_list_item');
        $this->addSql('DROP TABLE course_shopping_list_item');
        $this->addSql('CREATE TABLE course_shopping_list_item (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, shopping_list_id INTEGER NOT NULL, product_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, desired_quantity NUMERIC(10, 3) NOT NULL, unit VARCHAR(12) NOT NULL, checked BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_D6181C3823245BF9 FOREIGN KEY (shopping_list_id) REFERENCES course_shopping_list (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_D6181C384584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_shopping_list_item (id, shopping_list_id, product_id, public_id, desired_quantity, unit, checked, created_at) SELECT id, shopping_list_id, product_id, public_id, desired_quantity, unit, checked, created_at FROM __temp__course_shopping_list_item');
        $this->addSql('DROP TABLE __temp__course_shopping_list_item');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D6181C38B5B48B91 ON course_shopping_list_item (public_id)');
        $this->addSql('CREATE INDEX IDX_D6181C384584665A ON course_shopping_list_item (product_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_LIST_ITEM_LIST ON course_shopping_list_item (shopping_list_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_store AS SELECT id, user_id, public_id, encrypted_name, chain, encrypted_address, country, archived_at, created_at FROM course_store');
        $this->addSql('DROP TABLE course_store');
        $this->addSql('CREATE TABLE course_store (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, encrypted_name VARCHAR(2048) NOT NULL, chain VARCHAR(120) DEFAULT NULL, encrypted_address VARCHAR(2048) DEFAULT NULL, country VARCHAR(2) DEFAULT \'FR\' NOT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_16FC5F9FA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_store (id, user_id, public_id, encrypted_name, chain, encrypted_address, country, archived_at, created_at) SELECT id, user_id, public_id, encrypted_name, chain, encrypted_address, country, archived_at, created_at FROM __temp__course_store');
        $this->addSql('DROP TABLE __temp__course_store');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_16FC5F9FB5B48B91 ON course_store (public_id)');
        $this->addSql('CREATE INDEX IDX_16FC5F9FA76ED395 ON course_store (user_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_STORE_USER_ARCHIVE ON course_store (user_id, archived_at)');
        $this->addSql('CREATE INDEX IDX_COURSE_STORE_USER_CHAIN ON course_store (user_id, chain)');
    }
}
