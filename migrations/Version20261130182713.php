<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130182713 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: rang du ticket dans son fichier, marque de confirmation sans relecture, reglage associe.';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE course_receipt ADD COLUMN file_part SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE course_receipt ADD COLUMN auto_confirmed_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_settings ADD COLUMN auto_confirm_sure BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_receipt AS SELECT id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, encrypted_store_name_guess, processing_errors, store_chain_guess, store_country_guess, reading_format, detected_total, detected_payments, reading_notes, confirmed_at, archived_at, created_at, updated_at FROM course_receipt');
        $this->addSql('DROP TABLE course_receipt');
        $this->addSql('CREATE TABLE course_receipt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, store_id INTEGER DEFAULT NULL, account_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, purchase_date DATE DEFAULT NULL, total_amount NUMERIC(12, 2) NOT NULL, source_format VARCHAR(24) NOT NULL, status VARCHAR(24) NOT NULL, encrypted_ocr_raw_text CLOB DEFAULT NULL, encrypted_store_name_guess VARCHAR(2048) DEFAULT NULL, processing_errors CLOB NOT NULL --(DC2Type:json)
        , store_chain_guess VARCHAR(60) DEFAULT NULL, store_country_guess VARCHAR(2) DEFAULT NULL, reading_format VARCHAR(60) DEFAULT NULL, detected_total NUMERIC(12, 2) DEFAULT NULL, detected_payments CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , reading_notes CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , confirmed_at DATETIME DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_5B5AB3A9A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A9B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A99B6B5FBA FOREIGN KEY (account_id) REFERENCES bank_account (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_receipt (id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, encrypted_store_name_guess, processing_errors, store_chain_guess, store_country_guess, reading_format, detected_total, detected_payments, reading_notes, confirmed_at, archived_at, created_at, updated_at) SELECT id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, encrypted_store_name_guess, processing_errors, store_chain_guess, store_country_guess, reading_format, detected_total, detected_payments, reading_notes, confirmed_at, archived_at, created_at, updated_at FROM __temp__course_receipt');
        $this->addSql('DROP TABLE __temp__course_receipt');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5B5AB3A9B5B48B91 ON course_receipt (public_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9A76ED395 ON course_receipt (user_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9B092A811 ON course_receipt (store_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A99B6B5FBA ON course_receipt (account_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_STATUS_DATE ON course_receipt (user_id, status, purchase_date)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_STORE ON course_receipt (user_id, store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_ARCHIVE ON course_receipt (user_id, archived_at)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_settings AS SELECT id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days FROM course_settings');
        $this->addSql('DROP TABLE course_settings');
        $this->addSql('CREATE TABLE course_settings (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, ai_auto_enabled BOOLEAN DEFAULT 1 NOT NULL, ai_model VARCHAR(40) DEFAULT \'claude-opus-5-5\' NOT NULL, ai_monthly_cap INTEGER DEFAULT 50 NOT NULL, search_places CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , search_radius_km INTEGER DEFAULT 10 NOT NULL, price_max_age_days INTEGER DEFAULT 180 NOT NULL, CONSTRAINT FK_4CF1CD93A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_settings (id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days) SELECT id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days FROM __temp__course_settings');
        $this->addSql('DROP TABLE __temp__course_settings');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4CF1CD93B5B48B91 ON course_settings (public_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_SETTINGS_USER ON course_settings (user_id)');
    }
}
