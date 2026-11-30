<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Service\UlidGenerator;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partie Nounou, evolutions de novembre 2026: versements et reliquats, enfant garde, reglages par
 * nounou (compte et jour de paiement, cycle de semaines), vignettes de creneau, calendrier scolaire,
 * region de l'utilisateur.
 *
 * Donnees: chaque mois deja paye recoit un versement du montant enregistre (relie a son operation de
 * banque quand elle existe). Les ecarts de calcul des anciens mois sont ensuite portes en reliquat par
 * la commande app:kidcare:ledger (voir docs/commands.md).
 */
final class Version20261130090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KidCare: versements, reliquats, vignettes, cycle de semaines, enfant garde, calendrier scolaire.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE care_slot_preset (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, nanny_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, label VARCHAR(80) DEFAULT NULL, start_time VARCHAR(5) NOT NULL, end_time VARCHAR(5) NOT NULL, meals_count SMALLINT DEFAULT 0 NOT NULL, position INTEGER DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, archived_at DATETIME DEFAULT NULL, CONSTRAINT FK_1E1EEA2FA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1E1EEA2F16497E83 FOREIGN KEY (nanny_id) REFERENCES nanny (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1E1EEA2FB5B48B91 ON care_slot_preset (public_id)');
        $this->addSql('CREATE INDEX IDX_1E1EEA2FA76ED395 ON care_slot_preset (user_id)');
        $this->addSql('CREATE INDEX IDX_1E1EEA2F16497E83 ON care_slot_preset (nanny_id)');
        $this->addSql('CREATE INDEX IDX_CARE_PRESET_USER ON care_slot_preset (user_id, archived_at)');
        $this->addSql('CREATE TABLE monthly_payment_adjustment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, target_payment_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, nanny_snapshot_key VARCHAR(26) NOT NULL, kind VARCHAR(16) NOT NULL, origin_month VARCHAR(7) DEFAULT NULL, label VARCHAR(255) DEFAULT NULL, amount NUMERIC(10, 2) NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_772FA577A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_772FA577362F7B2A FOREIGN KEY (target_payment_id) REFERENCES monthly_payment (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_772FA577B5B48B91 ON monthly_payment_adjustment (public_id)');
        $this->addSql('CREATE INDEX IDX_772FA577A76ED395 ON monthly_payment_adjustment (user_id)');
        $this->addSql('CREATE INDEX IDX_772FA577362F7B2A ON monthly_payment_adjustment (target_payment_id)');
        $this->addSql('CREATE INDEX IDX_PAYMENT_ADJUSTMENT_ORIGIN ON monthly_payment_adjustment (user_id, nanny_snapshot_key, origin_month)');
        $this->addSql('CREATE TABLE monthly_payment_installment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, payment_id INTEGER NOT NULL, bank_transaction_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, amount NUMERIC(10, 2) NOT NULL, paid_on DATE NOT NULL, mode VARCHAR(16) DEFAULT NULL, note CLOB DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_713C0DDEA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_713C0DDE4C3A3BB FOREIGN KEY (payment_id) REFERENCES monthly_payment (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_713C0DDEB898B7D6 FOREIGN KEY (bank_transaction_id) REFERENCES bank_transaction (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_713C0DDEB5B48B91 ON monthly_payment_installment (public_id)');
        $this->addSql('CREATE INDEX IDX_713C0DDEA76ED395 ON monthly_payment_installment (user_id)');
        $this->addSql('CREATE INDEX IDX_713C0DDE4C3A3BB ON monthly_payment_installment (payment_id)');
        $this->addSql('CREATE INDEX IDX_713C0DDEB898B7D6 ON monthly_payment_installment (bank_transaction_id)');
        $this->addSql('CREATE INDEX IDX_PAYMENT_INSTALLMENT_PAYMENT ON monthly_payment_installment (payment_id, paid_on)');
        $this->addSql('CREATE TABLE school_holiday_period (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, zone VARCHAR(8) NOT NULL, label VARCHAR(120) NOT NULL, starts_on DATE NOT NULL, ends_on DATE NOT NULL, school_year VARCHAR(9) DEFAULT NULL, fetched_at DATETIME NOT NULL)');
        $this->addSql('CREATE INDEX IDX_SCHOOL_HOLIDAY_ZONE_START ON school_holiday_period (zone, starts_on)');
        $this->addSql('ALTER TABLE bank_household_member ADD COLUMN is_cared_child BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TEMPORARY TABLE __temp__care AS SELECT id, user_id, nanny_id, public_id, nanny_display_name, nanny_snapshot_key, date, start_time, end_time, meals_count, hours_count, month, segment_group, segment_index, segment_total, created_at, status, status_locked, remunerated_override, non_realization_reason, notes, archived_at FROM care');
        $this->addSql('DROP TABLE care');
        $this->addSql('CREATE TABLE care (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, nanny_id INTEGER DEFAULT NULL, member_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, nanny_display_name VARCHAR(255) NOT NULL, nanny_snapshot_key VARCHAR(26) DEFAULT NULL, date DATE NOT NULL, start_time TIME NOT NULL, end_time TIME NOT NULL, meals_count SMALLINT DEFAULT 0 NOT NULL, hours_count NUMERIC(10, 2) DEFAULT \'0.00\' NOT NULL, month VARCHAR(7) NOT NULL, segment_group VARCHAR(26) DEFAULT NULL, segment_index INTEGER DEFAULT 1 NOT NULL, segment_total INTEGER DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, status VARCHAR(20) DEFAULT \'planned\' NOT NULL, status_locked BOOLEAN DEFAULT 0 NOT NULL, remunerated_override BOOLEAN DEFAULT 0 NOT NULL, non_realization_reason VARCHAR(32) DEFAULT NULL, notes CLOB DEFAULT NULL, archived_at DATETIME DEFAULT NULL, CONSTRAINT FK_6113A845A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6113A84516497E83 FOREIGN KEY (nanny_id) REFERENCES nanny (id) ON UPDATE NO ACTION ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6113A8457597D3FE FOREIGN KEY (member_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO care (id, user_id, nanny_id, public_id, nanny_display_name, nanny_snapshot_key, date, start_time, end_time, meals_count, hours_count, month, segment_group, segment_index, segment_total, created_at, status, status_locked, remunerated_override, non_realization_reason, notes, archived_at) SELECT id, user_id, nanny_id, public_id, nanny_display_name, nanny_snapshot_key, date, start_time, end_time, meals_count, hours_count, month, segment_group, segment_index, segment_total, created_at, status, status_locked, remunerated_override, non_realization_reason, notes, archived_at FROM __temp__care');
        $this->addSql('DROP TABLE __temp__care');
        $this->addSql('CREATE INDEX IDX_CARE_USER_MONTH ON care (user_id, month)');
        $this->addSql('CREATE INDEX IDX_CARE_USER_NANNY_SNAPSHOT_MONTH ON care (user_id, nanny_snapshot_key, month)');
        $this->addSql('CREATE INDEX IDX_CARE_USER_NANNY_DATE ON care (user_id, nanny_id, date)');
        $this->addSql('CREATE INDEX IDX_6113A84516497E83 ON care (nanny_id)');
        $this->addSql('CREATE INDEX IDX_6113A845A76ED395 ON care (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6113A845B5B48B91 ON care (public_id)');
        $this->addSql('CREATE INDEX IDX_6113A8457597D3FE ON care (member_id)');
        $this->addSql('ALTER TABLE monthly_payment ADD COLUMN adjustment_amount NUMERIC(10, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE monthly_payment ADD COLUMN paid_amount NUMERIC(10, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('CREATE TEMPORARY TABLE __temp__nanny_assignment AS SELECT id, user_id, nanny_id, public_id, attached_at, detached_at FROM nanny_assignment');
        $this->addSql('DROP TABLE nanny_assignment');
        $this->addSql('CREATE TABLE nanny_assignment (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, nanny_id INTEGER NOT NULL, default_child_id INTEGER DEFAULT NULL, payment_account_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, attached_at DATETIME NOT NULL, detached_at DATETIME DEFAULT NULL, payment_day SMALLINT DEFAULT NULL, week_mode VARCHAR(16) DEFAULT \'flexible\' NOT NULL, cycle CLOB DEFAULT NULL --(DC2Type:json)
, cycle_start DATE DEFAULT NULL, cycle_weeks_ahead SMALLINT DEFAULT 4 NOT NULL, cycle_skip_holidays BOOLEAN DEFAULT 0 NOT NULL, cycle_generated_until DATE DEFAULT NULL, CONSTRAINT FK_3C041C7EA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C041C7E16497E83 FOREIGN KEY (nanny_id) REFERENCES nanny (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C041C7EDB26F255 FOREIGN KEY (default_child_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C041C7EAE9DDE6F FOREIGN KEY (payment_account_id) REFERENCES bank_account (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO nanny_assignment (id, user_id, nanny_id, public_id, attached_at, detached_at) SELECT id, user_id, nanny_id, public_id, attached_at, detached_at FROM __temp__nanny_assignment');
        $this->addSql('DROP TABLE __temp__nanny_assignment');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_NANNY_ASSIGNMENT_USER_NANNY ON nanny_assignment (user_id, nanny_id)');
        $this->addSql('CREATE INDEX IDX_3C041C7E16497E83 ON nanny_assignment (nanny_id)');
        $this->addSql('CREATE INDEX IDX_3C041C7EA76ED395 ON nanny_assignment (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_3C041C7EB5B48B91 ON nanny_assignment (public_id)');
        $this->addSql('CREATE INDEX IDX_3C041C7EDB26F255 ON nanny_assignment (default_child_id)');
        $this->addSql('CREATE INDEX IDX_3C041C7EAE9DDE6F ON nanny_assignment (payment_account_id)');
        $this->addSql('ALTER TABLE user ADD COLUMN school_zone VARCHAR(8) DEFAULT NULL');
        $this->addSql('ALTER TABLE user ADD COLUMN alsace_moselle BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('UPDATE monthly_payment SET paid_amount = total_amount WHERE is_paid = 1');
    }

    public function postUp(Schema $schema): void
    {
        $payments = $this->connection->fetchAllAssociative('SELECT id, user_id, total_amount, paid_at, updated_at FROM monthly_payment WHERE is_paid = 1 ORDER BY month, id');
        foreach ($payments as $payment) {
            $transaction = $this->connection->fetchOne('SELECT id FROM bank_transaction WHERE monthly_payment_id = ? AND archived_at IS NULL ORDER BY id LIMIT 1', [$payment['id']]);
            $this->connection->insert('monthly_payment_installment', [
                'user_id' => $payment['user_id'],
                'payment_id' => $payment['id'],
                'bank_transaction_id' => $transaction !== false ? $transaction : null,
                'public_id' => UlidGenerator::generate(),
                'amount' => $payment['total_amount'],
                'paid_on' => substr((string) ($payment['paid_at'] ?? $payment['updated_at']), 0, 10),
                'mode' => null,
                'note' => null,
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les versements et les reliquats ne peuvent pas etre retires sans perte: restaurer la sauvegarde.');
    }
}
