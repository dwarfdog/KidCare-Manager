<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, chantier de novembre 2026 (lot 1): remises et consigne sur les lignes d'un ticket,
 * reglement en plusieurs parties (table course_receipt_payment) dont chacune porte une operation de la
 * Banque creee ou rattachee, total et paiements lus sur le ticket, pays du magasin, code-barres,
 * contenance et nom allemand du produit.
 *
 * Donnees: l'ancien lien direct ticket -> operation (course_receipt.bank_transaction_id) est remplace
 * par les paiements. Un ticket deja confirme recoit un paiement par carte du montant du ticket, sur son
 * compte et son operation d'origine.
 */
final class Version20261130153938 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: remises, consigne, paiements en plusieurs parties, rattachement aux operations de la Banque.';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE course_receipt_payment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, receipt_id INTEGER NOT NULL, user_id INTEGER NOT NULL, account_id INTEGER DEFAULT NULL, bank_transaction_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, kind VARCHAR(16) NOT NULL, amount NUMERIC(12, 2) NOT NULL, attached_existing BOOLEAN DEFAULT 0 NOT NULL, previous_state CLOB DEFAULT NULL --(DC2Type:json)
        , position INTEGER DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_5F2919A12B5CA896 FOREIGN KEY (receipt_id) REFERENCES course_receipt (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5F2919A1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5F2919A19B6B5FBA FOREIGN KEY (account_id) REFERENCES bank_account (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5F2919A1B898B7D6 FOREIGN KEY (bank_transaction_id) REFERENCES bank_transaction (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5F2919A1B5B48B91 ON course_receipt_payment (public_id)');
        $this->addSql('CREATE INDEX IDX_5F2919A1A76ED395 ON course_receipt_payment (user_id)');
        $this->addSql('CREATE INDEX IDX_5F2919A19B6B5FBA ON course_receipt_payment (account_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_PAYMENT_RECEIPT ON course_receipt_payment (receipt_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_PAYMENT_TRANSACTION ON course_receipt_payment (bank_transaction_id)');
        // Avant de perdre la colonne bank_transaction_id: un paiement par ticket deja confirme.
        $this->addSql("INSERT INTO course_receipt_payment (receipt_id, user_id, account_id, bank_transaction_id, public_id, kind, amount, attached_existing, previous_state, position, created_at) SELECT id, user_id, account_id, bank_transaction_id, 'M' || substr(public_id, 2), 'card', total_amount, 0, NULL, 0, created_at FROM course_receipt WHERE status = 'confirmed' AND account_id IS NOT NULL");
        $this->addSql('ALTER TABLE course_product ADD COLUMN content_unit VARCHAR(12) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN barcode VARCHAR(14) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN encrypted_german_name VARCHAR(2048) DEFAULT NULL');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_receipt AS SELECT id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, processing_errors, confirmed_at, archived_at, created_at, updated_at, encrypted_store_name_guess FROM course_receipt');
        $this->addSql('DROP TABLE course_receipt');
        $this->addSql('CREATE TABLE course_receipt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, store_id INTEGER DEFAULT NULL, account_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, purchase_date DATE DEFAULT NULL, total_amount NUMERIC(12, 2) NOT NULL, source_format VARCHAR(24) NOT NULL, status VARCHAR(24) NOT NULL, encrypted_ocr_raw_text CLOB DEFAULT NULL, processing_errors CLOB NOT NULL --(DC2Type:json)
        , confirmed_at DATETIME DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, encrypted_store_name_guess VARCHAR(2048) DEFAULT NULL, store_chain_guess VARCHAR(60) DEFAULT NULL, store_country_guess VARCHAR(2) DEFAULT NULL, reading_format VARCHAR(60) DEFAULT NULL, detected_total NUMERIC(12, 2) DEFAULT NULL, detected_payments CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , reading_notes CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , CONSTRAINT FK_5B5AB3A9A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A9B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A99B6B5FBA FOREIGN KEY (account_id) REFERENCES bank_account (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_receipt (id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, processing_errors, confirmed_at, archived_at, created_at, updated_at, encrypted_store_name_guess) SELECT id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, processing_errors, confirmed_at, archived_at, created_at, updated_at, encrypted_store_name_guess FROM __temp__course_receipt');
        $this->addSql('DROP TABLE __temp__course_receipt');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_ARCHIVE ON course_receipt (user_id, archived_at)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_STORE ON course_receipt (user_id, store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_STATUS_DATE ON course_receipt (user_id, status, purchase_date)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A99B6B5FBA ON course_receipt (account_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9B092A811 ON course_receipt (store_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9A76ED395 ON course_receipt (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5B5AB3A9B5B48B91 ON course_receipt (public_id)');
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN kind VARCHAR(12) DEFAULT \'product\' NOT NULL');
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN discount_amount NUMERIC(12, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE course_receipt_line ADD COLUMN barcode VARCHAR(14) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_store ADD COLUMN country VARCHAR(2) DEFAULT \'FR\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE course_receipt_payment');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_product AS SELECT id, user_id, category_id, public_id, encrypted_name, default_unit, package_quantity, archived_at, created_at FROM course_product');
        $this->addSql('DROP TABLE course_product');
        $this->addSql('CREATE TABLE course_product (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, category_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, encrypted_name VARCHAR(2048) NOT NULL, default_unit VARCHAR(12) NOT NULL, package_quantity NUMERIC(10, 3) DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_DB890141A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_DB89014112469DE2 FOREIGN KEY (category_id) REFERENCES course_category (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_product (id, user_id, category_id, public_id, encrypted_name, default_unit, package_quantity, archived_at, created_at) SELECT id, user_id, category_id, public_id, encrypted_name, default_unit, package_quantity, archived_at, created_at FROM __temp__course_product');
        $this->addSql('DROP TABLE __temp__course_product');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_DB890141B5B48B91 ON course_product (public_id)');
        $this->addSql('CREATE INDEX IDX_DB890141A76ED395 ON course_product (user_id)');
        $this->addSql('CREATE INDEX IDX_DB89014112469DE2 ON course_product (category_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRODUCT_USER_ARCHIVE ON course_product (user_id, archived_at)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRODUCT_USER_CATEGORY ON course_product (user_id, category_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_receipt AS SELECT id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, encrypted_store_name_guess, processing_errors, confirmed_at, archived_at, created_at, updated_at FROM course_receipt');
        $this->addSql('DROP TABLE course_receipt');
        $this->addSql('CREATE TABLE course_receipt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, store_id INTEGER DEFAULT NULL, account_id INTEGER DEFAULT NULL, bank_transaction_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, purchase_date DATE DEFAULT NULL, total_amount NUMERIC(12, 2) NOT NULL, source_format VARCHAR(24) NOT NULL, status VARCHAR(24) NOT NULL, encrypted_ocr_raw_text CLOB DEFAULT NULL, encrypted_store_name_guess VARCHAR(2048) DEFAULT NULL, processing_errors CLOB NOT NULL --(DC2Type:json)
        , confirmed_at DATETIME DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_5B5AB3A9A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A9B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A99B6B5FBA FOREIGN KEY (account_id) REFERENCES bank_account (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5B5AB3A9B898B7D6 FOREIGN KEY (bank_transaction_id) REFERENCES bank_transaction (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_receipt (id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, encrypted_store_name_guess, processing_errors, confirmed_at, archived_at, created_at, updated_at) SELECT id, user_id, store_id, account_id, public_id, purchase_date, total_amount, source_format, status, encrypted_ocr_raw_text, encrypted_store_name_guess, processing_errors, confirmed_at, archived_at, created_at, updated_at FROM __temp__course_receipt');
        $this->addSql('DROP TABLE __temp__course_receipt');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5B5AB3A9B5B48B91 ON course_receipt (public_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9A76ED395 ON course_receipt (user_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9B092A811 ON course_receipt (store_id)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A99B6B5FBA ON course_receipt (account_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_STATUS_DATE ON course_receipt (user_id, status, purchase_date)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_STORE ON course_receipt (user_id, store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_RECEIPT_USER_ARCHIVE ON course_receipt (user_id, archived_at)');
        $this->addSql('CREATE INDEX IDX_5B5AB3A9B898B7D6 ON course_receipt (bank_transaction_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_receipt_line AS SELECT id, receipt_id, user_id, product_id, category_id, public_id, encrypted_raw_label, quantity, unit, unit_price, line_total, confidence, created_at FROM course_receipt_line');
        $this->addSql('DROP TABLE course_receipt_line');
        $this->addSql('CREATE TABLE course_receipt_line (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, receipt_id INTEGER NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, category_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, encrypted_raw_label VARCHAR(2048) NOT NULL, quantity NUMERIC(10, 3) NOT NULL, unit VARCHAR(12) NOT NULL, unit_price NUMERIC(10, 4) DEFAULT NULL, line_total NUMERIC(12, 2) NOT NULL, confidence VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_C6A5F7872B5CA896 FOREIGN KEY (receipt_id) REFERENCES course_receipt (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C6A5F787A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C6A5F7874584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C6A5F78712469DE2 FOREIGN KEY (category_id) REFERENCES course_category (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_receipt_line (id, receipt_id, user_id, product_id, category_id, public_id, encrypted_raw_label, quantity, unit, unit_price, line_total, confidence, created_at) SELECT id, receipt_id, user_id, product_id, category_id, public_id, encrypted_raw_label, quantity, unit, unit_price, line_total, confidence, created_at FROM __temp__course_receipt_line');
        $this->addSql('DROP TABLE __temp__course_receipt_line');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C6A5F787B5B48B91 ON course_receipt_line (public_id)');
        $this->addSql('CREATE INDEX IDX_C6A5F787A76ED395 ON course_receipt_line (user_id)');
        $this->addSql('CREATE INDEX IDX_C6A5F7874584665A ON course_receipt_line (product_id)');
        $this->addSql('CREATE INDEX IDX_C6A5F78712469DE2 ON course_receipt_line (category_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_LINE_USER_PRODUCT ON course_receipt_line (user_id, product_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_LINE_RECEIPT ON course_receipt_line (receipt_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_store AS SELECT id, user_id, public_id, encrypted_name, chain, encrypted_address, archived_at, created_at FROM course_store');
        $this->addSql('DROP TABLE course_store');
        $this->addSql('CREATE TABLE course_store (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, encrypted_name VARCHAR(2048) NOT NULL, chain VARCHAR(120) DEFAULT NULL, encrypted_address VARCHAR(2048) DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_16FC5F9FA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_store (id, user_id, public_id, encrypted_name, chain, encrypted_address, archived_at, created_at) SELECT id, user_id, public_id, encrypted_name, chain, encrypted_address, archived_at, created_at FROM __temp__course_store');
        $this->addSql('DROP TABLE __temp__course_store');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_16FC5F9FB5B48B91 ON course_store (public_id)');
        $this->addSql('CREATE INDEX IDX_16FC5F9FA76ED395 ON course_store (user_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_STORE_USER_ARCHIVE ON course_store (user_id, archived_at)');
        $this->addSql('CREATE INDEX IDX_COURSE_STORE_USER_CHAIN ON course_store (user_id, chain)');
    }
}
