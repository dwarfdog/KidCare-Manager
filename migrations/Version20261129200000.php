<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Service\UlidGenerator;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Module Bank: changements de schema et de donnees decrits par getDescription().
 */
final class Version20261129200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bank: nature des entrees (revenu, remboursement, emprunt recu, retrait d\'epargne) et operations exceptionnelles, personnes du foyer, virements recurrents, historique des constats de pret et assurance, controle du solde, synchronisation bancaire, objectif alimente par une recurrence, seuil de solde bas. Retire: rapprochement par fichier, vues favorites, types de compte "carte differee" et "especes", frequences hebdomadaire et "tous les X jours", categorie "A determiner".';
    }

    public function preUp(Schema $schema): void
    {
        // Reglages supprimes par cette migration: elle est refusee plutot que de changer sans avertissement le rythme
        // d'une recurrence ou le type d'un compte.
        $rules = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM bank_recurring_rule WHERE frequency IN ('weekly', 'custom_days')");
        $this->abortIf($rules > 0, sprintf('%d recurrence(s) hebdomadaire(s) ou "tous les X jours" existent: passe-les en mensuel ou supprime-les avant de migrer.', $rules));
        $accounts = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM bank_account WHERE type IN ('deferred_card', 'cash')");
        $this->abortIf($accounts > 0, sprintf('%d compte(s) de type "carte differee" ou "especes" existent: change leur type avant de migrer.', $accounts));
    }

    public function up(Schema $schema): void
    {
        // Structure: instructions calculees par Doctrine pour SQLite (les tables modifiees sont reconstruites).
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_balance_check (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, account_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, check_date DATE NOT NULL, bank_balance NUMERIC(12, 2) NOT NULL, computed_balance NUMERIC(12, 2) NOT NULL, verified_count INTEGER DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_285D4C4AA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_285D4C4A9B6B5FBA FOREIGN KEY (account_id) REFERENCES bank_account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_285D4C4AB5B48B91 ON bank_balance_check (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_285D4C4AA76ED395 ON bank_balance_check (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_285D4C4A9B6B5FBA ON bank_balance_check (account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_BALANCE_CHECK_ACCOUNT_DATE ON bank_balance_check (account_id, check_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_household_member (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, name VARCHAR(80) NOT NULL, color VARCHAR(24) NOT NULL, share_percent NUMERIC(5, 2) DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_50A3EB74A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_50A3EB74B5B48B91 ON bank_household_member (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50A3EB74A76ED395 ON bank_household_member (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_MEMBER_USER_ARCHIVE ON bank_household_member (user_id, archived_at)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_loan_statement (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, account_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, statement_date DATE NOT NULL, capital NUMERIC(12, 2) NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_16D01135A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_16D011359B6B5FBA FOREIGN KEY (account_id) REFERENCES bank_account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_16D01135B5B48B91 ON bank_loan_statement (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_16D01135A76ED395 ON bank_loan_statement (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_16D011359B6B5FBA ON bank_loan_statement (account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_BANK_LOAN_STATEMENT_DATE ON bank_loan_statement (account_id, statement_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_sync_connection (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, bank_name VARCHAR(120) NOT NULL, country VARCHAR(2) NOT NULL, status VARCHAR(16) NOT NULL, state VARCHAR(64) DEFAULT NULL, session_id VARCHAR(80) DEFAULT NULL, valid_until DATETIME DEFAULT NULL, remote_accounts CLOB NOT NULL --(DC2Type:json)
            , last_sync_at DATETIME DEFAULT NULL, last_error VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_F1B197DFA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_F1B197DFB5B48B91 ON bank_sync_connection (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_F1B197DFA76ED395 ON bank_sync_connection (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_SYNC_CONNECTION_USER_STATUS ON bank_sync_connection (user_id, status)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_sync_credential (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, application_id VARCHAR(64) NOT NULL, encrypted_private_key CLOB NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_DD39F9F2A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_DD39F9F2B5B48B91 ON bank_sync_credential (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_BANK_SYNC_CREDENTIAL_USER ON bank_sync_credential (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE bank_analytics_favorite
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE bank_reconciliation_batch
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__bank_account AS SELECT id, user_id, loan_debit_account_id, loan_category_id, public_id, encrypted_name, type, initial_balance, initial_balance_date, encrypted_iban, loan_initial_capital, loan_reference_capital, loan_annual_rate, loan_end_date, archived_at, created_at, updated_at, loan_monthly_payment, loan_payment_day, loan_reference_date FROM bank_account
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE bank_account
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_account (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, loan_debit_account_id INTEGER DEFAULT NULL, loan_category_id INTEGER DEFAULT NULL, owner_member_id INTEGER DEFAULT NULL, default_member_id INTEGER DEFAULT NULL, sync_connection_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, encrypted_name VARCHAR(1024) NOT NULL, type VARCHAR(32) NOT NULL, initial_balance NUMERIC(12, 2) DEFAULT '0.00' NOT NULL, initial_balance_date DATE NOT NULL, encrypted_iban VARCHAR(1024) DEFAULT NULL, loan_initial_capital NUMERIC(12, 2) DEFAULT NULL, loan_reference_capital NUMERIC(12, 2) DEFAULT NULL, loan_annual_rate NUMERIC(6, 3) DEFAULT NULL, loan_end_date DATE DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, loan_monthly_payment NUMERIC(12, 2) DEFAULT NULL, loan_payment_day INTEGER DEFAULT NULL, loan_reference_date DATE DEFAULT NULL, loan_insurance_monthly NUMERIC(12, 2) DEFAULT NULL, low_balance_threshold NUMERIC(12, 2) DEFAULT NULL, sync_account_uid VARCHAR(80) DEFAULT NULL, FOREIGN KEY (loan_debit_account_id) REFERENCES bank_account (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_ACCOUNT_USER FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_53A23E0AB687C2A6 FOREIGN KEY (loan_category_id) REFERENCES bank_category (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_53A23E0A77ECA04D FOREIGN KEY (owner_member_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_53A23E0AE4F5FB59 FOREIGN KEY (default_member_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_53A23E0A784C9E97 FOREIGN KEY (sync_connection_id) REFERENCES bank_sync_connection (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO bank_account (id, user_id, loan_debit_account_id, loan_category_id, public_id, encrypted_name, type, initial_balance, initial_balance_date, encrypted_iban, loan_initial_capital, loan_reference_capital, loan_annual_rate, loan_end_date, archived_at, created_at, updated_at, loan_monthly_payment, loan_payment_day, loan_reference_date) SELECT id, user_id, loan_debit_account_id, loan_category_id, public_id, encrypted_name, type, initial_balance, initial_balance_date, encrypted_iban, loan_initial_capital, loan_reference_capital, loan_annual_rate, loan_end_date, archived_at, created_at, updated_at, loan_monthly_payment, loan_payment_day, loan_reference_date FROM __temp__bank_account
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE __temp__bank_account
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_53A23E0AB687C2A6 ON bank_account (loan_category_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_ACCOUNT_USER_ARCHIVE ON bank_account (user_id, archived_at)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_53A23E0AA76ED395 ON bank_account (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_53A23E0AB5B48B91 ON bank_account (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_53A23E0A44572A4D ON bank_account (loan_debit_account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_53A23E0A77ECA04D ON bank_account (owner_member_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_53A23E0AE4F5FB59 ON bank_account (default_member_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_53A23E0A784C9E97 ON bank_account (sync_connection_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_category ADD COLUMN income_nature VARCHAR(16) DEFAULT NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__bank_goal AS SELECT id, user_id, linked_account_id, public_id, name, target_amount, current_amount, target_date, status, created_at, updated_at FROM bank_goal
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE bank_goal
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_goal (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, linked_account_id INTEGER DEFAULT NULL, linked_rule_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, name VARCHAR(140) NOT NULL, target_amount NUMERIC(12, 2) NOT NULL, current_amount NUMERIC(12, 2) NOT NULL, target_date DATE DEFAULT NULL, status VARCHAR(24) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_BANK_GOAL_USER FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_56BCB9A0CAF84FD FOREIGN KEY (linked_account_id) REFERENCES bank_account (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_56BCB9A01F063BC6 FOREIGN KEY (linked_rule_id) REFERENCES bank_recurring_rule (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO bank_goal (id, user_id, linked_account_id, public_id, name, target_amount, current_amount, target_date, status, created_at, updated_at) SELECT id, user_id, linked_account_id, public_id, name, target_amount, current_amount, target_date, status, created_at, updated_at FROM __temp__bank_goal
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE __temp__bank_goal
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_56BCB9A0CAF84FD ON bank_goal (linked_account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_GOAL_USER_STATUS ON bank_goal (user_id, status)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_56BCB9A0A76ED395 ON bank_goal (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_56BCB9A0B5B48B91 ON bank_goal (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_56BCB9A01F063BC6 ON bank_goal (linked_rule_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__bank_recurring_rule AS SELECT id, user_id, account_id, category_id, public_id, encrypted_label, amount, frequency, interval_days, start_date, end_date, is_active, created_at, updated_at, is_salary_reference, period_attachment FROM bank_recurring_rule
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE bank_recurring_rule
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_recurring_rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, account_id INTEGER NOT NULL, category_id INTEGER DEFAULT NULL, member_id INTEGER DEFAULT NULL, transfer_account_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, encrypted_label VARCHAR(2048) NOT NULL, amount NUMERIC(12, 2) NOT NULL, frequency VARCHAR(24) NOT NULL, start_date DATE NOT NULL, end_date DATE DEFAULT NULL, is_active BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, is_salary_reference BOOLEAN DEFAULT 0 NOT NULL, period_attachment VARCHAR(16) DEFAULT 'current' NOT NULL, CONSTRAINT FK_BANK_RECURRING_USER FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_RECURRING_ACCOUNT FOREIGN KEY (account_id) REFERENCES bank_account (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_RECURRING_CATEGORY FOREIGN KEY (category_id) REFERENCES bank_category (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7E6D7D047597D3FE FOREIGN KEY (member_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_7E6D7D0441A66153 FOREIGN KEY (transfer_account_id) REFERENCES bank_account (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO bank_recurring_rule (id, user_id, account_id, category_id, public_id, encrypted_label, amount, frequency, start_date, end_date, is_active, created_at, updated_at, is_salary_reference, period_attachment) SELECT id, user_id, account_id, category_id, public_id, encrypted_label, amount, frequency, start_date, end_date, is_active, created_at, updated_at, is_salary_reference, period_attachment FROM __temp__bank_recurring_rule
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE __temp__bank_recurring_rule
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_RECURRING_USER_ACTIVE_START ON bank_recurring_rule (user_id, is_active, start_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_7E6D7D04A76ED395 ON bank_recurring_rule (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_7E6D7D049B6B5FBA ON bank_recurring_rule (account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_7E6D7D0412469DE2 ON bank_recurring_rule (category_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_7E6D7D04B5B48B91 ON bank_recurring_rule (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_7E6D7D047597D3FE ON bank_recurring_rule (member_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_7E6D7D0441A66153 ON bank_recurring_rule (transfer_account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__bank_transaction AS SELECT id, user_id, account_id, category_id, import_batch_id, recurring_rule_id, monthly_payment_id, mirror_transaction_id, loan_account_id, public_id, transaction_date, encrypted_label, amount, type, status, source, import_hash, transfer_group, archived_at, created_at, updated_at, verified_at, imported_state_hash, occurrence_date, manually_edited_at FROM bank_transaction
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE bank_transaction
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_transaction (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, account_id INTEGER NOT NULL, category_id INTEGER DEFAULT NULL, import_batch_id INTEGER DEFAULT NULL, recurring_rule_id INTEGER DEFAULT NULL, monthly_payment_id INTEGER DEFAULT NULL, mirror_transaction_id INTEGER DEFAULT NULL, loan_account_id INTEGER DEFAULT NULL, member_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, transaction_date DATE NOT NULL, encrypted_label VARCHAR(2048) NOT NULL, amount NUMERIC(12, 2) NOT NULL, type VARCHAR(24) NOT NULL, status VARCHAR(24) NOT NULL, source VARCHAR(24) NOT NULL, import_hash VARCHAR(64) DEFAULT NULL, transfer_group VARCHAR(26) DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, verified_at DATETIME DEFAULT NULL, imported_state_hash VARCHAR(64) DEFAULT NULL, occurrence_date DATE DEFAULT NULL, manually_edited_at DATETIME DEFAULT NULL, nature VARCHAR(16) DEFAULT NULL, is_exceptional BOOLEAN DEFAULT 0 NOT NULL, FOREIGN KEY (loan_account_id) REFERENCES bank_account (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_USER FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_ACCOUNT FOREIGN KEY (account_id) REFERENCES bank_account (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_CATEGORY FOREIGN KEY (category_id) REFERENCES bank_category (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_IMPORT_BATCH FOREIGN KEY (import_batch_id) REFERENCES bank_import_batch (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_RECURRING FOREIGN KEY (recurring_rule_id) REFERENCES bank_recurring_rule (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_PAYMENT FOREIGN KEY (monthly_payment_id) REFERENCES monthly_payment (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_TRANSACTION_MIRROR FOREIGN KEY (mirror_transaction_id) REFERENCES bank_transaction (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_50BCB3AE7597D3FE FOREIGN KEY (member_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO bank_transaction (id, user_id, account_id, category_id, import_batch_id, recurring_rule_id, monthly_payment_id, mirror_transaction_id, loan_account_id, public_id, transaction_date, encrypted_label, amount, type, status, source, import_hash, transfer_group, archived_at, created_at, updated_at, verified_at, imported_state_hash, occurrence_date, manually_edited_at) SELECT id, user_id, account_id, category_id, import_batch_id, recurring_rule_id, monthly_payment_id, mirror_transaction_id, loan_account_id, public_id, transaction_date, encrypted_label, amount, type, status, source, import_hash, transfer_group, archived_at, created_at, updated_at, verified_at, imported_state_hash, occurrence_date, manually_edited_at FROM __temp__bank_transaction
            SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE __temp__bank_transaction
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_BANK_TRANSACTION_LOAN_OCCURRENCE ON bank_transaction (loan_account_id, occurrence_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_BANK_TRANSACTION_RULE_OCCURRENCE ON bank_transaction (recurring_rule_id, occurrence_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_TRANSACTION_USER_VERIFIED ON bank_transaction (user_id, verified_at)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_TRANSACTION_USER_STATUS_DATE ON bank_transaction (user_id, status, transaction_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_TRANSACTION_USER_CATEGORY_DATE ON bank_transaction (user_id, category_id, transaction_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_BANK_TRANSACTION_USER_ACCOUNT_DATE ON bank_transaction (user_id, account_id, transaction_date)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_BANK_TRANSACTION_IMPORT_HASH ON bank_transaction (user_id, account_id, import_hash)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AEA76ED395 ON bank_transaction (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AE9B6B5FBA ON bank_transaction (account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AE12469DE2 ON bank_transaction (category_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AE5A310080 ON bank_transaction (import_batch_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AEACB896D8 ON bank_transaction (recurring_rule_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AECDDEC33E ON bank_transaction (monthly_payment_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AE544901D2 ON bank_transaction (mirror_transaction_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_50BCB3AEB5B48B91 ON bank_transaction (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AE8BF076DC ON bank_transaction (loan_account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_50BCB3AE7597D3FE ON bank_transaction (member_id)
            SQL);

        // Une operation "rapprochee" devient une operation reelle.
        $this->addSql("UPDATE bank_transaction SET status = 'real' WHERE status = 'reconciled'");

        // Categorie "A determiner": elle equivaut a "sans categorie". Tout ce qui la designait perd sa categorie.
        foreach (['bank_transaction' => 'category_id', 'bank_recurring_rule' => 'category_id', 'bank_transaction_split' => 'category_id', 'bank_account' => 'loan_category_id', 'course_category' => 'parent_category_id'] as $table => $column) {
            $this->addSql(sprintf("UPDATE %s SET %s = NULL WHERE %s IN (SELECT id FROM bank_category WHERE name = 'A déterminer')", $table, $column, $column));
        }
        foreach (['bank_budget', 'bank_category_rule'] as $table) {
            $this->addSql(sprintf("DELETE FROM %s WHERE category_id IN (SELECT id FROM bank_category WHERE name = 'A déterminer')", $table));
        }
        $this->addSql("DELETE FROM bank_category WHERE name = 'A déterminer'");

        // Nature des entrees deja saisies, d'apres leur categorie: « Prêts divers » = emprunt recu, "Epargne" = retrait
        // d'epargne, toute autre categorie de depense = remboursement, le reste = revenu.
        $this->addSql("UPDATE bank_category SET income_nature = 'loan' WHERE name = 'Prêts divers'");
        $this->addSql("UPDATE bank_category SET income_nature = 'savings' WHERE name = 'Epargne'");
        $this->addSql(<<<'SQL'
            UPDATE bank_transaction
            SET nature = COALESCE(
                (SELECT COALESCE(c.income_nature, CASE WHEN c.type = 'expense' THEN 'refund' ELSE 'income' END)
                 FROM bank_category c WHERE c.id = bank_transaction.category_id),
                'income'
            )
            WHERE type = 'income'
            SQL);

        // Les simulations "et si" n'ont pas d'equivalent dans le scenario de tresorerie.
        $this->addSql('UPDATE bank_simulation SET archived_at = CURRENT_TIMESTAMP WHERE archived_at IS NULL');
    }

    public function postUp(Schema $schema): void
    {
        // Le constat de capital porte par chaque pret ouvre son historique.
        $loans = $this->connection->fetchAllAssociative(
            "SELECT id, user_id, loan_reference_capital, loan_reference_date FROM bank_account WHERE type = 'loan' AND loan_reference_capital IS NOT NULL AND loan_reference_date IS NOT NULL",
        );
        foreach ($loans as $loan) {
            $this->connection->insert('bank_loan_statement', [
                'user_id' => $loan['user_id'],
                'account_id' => $loan['id'],
                'public_id' => UlidGenerator::generate(),
                'statement_date' => substr((string) $loan['loan_reference_date'], 0, 10),
                'capital' => $loan['loan_reference_capital'],
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Cette migration retire des colonnes et des tables: restaure la sauvegarde de la base pour revenir en arriere.');
    }
}
