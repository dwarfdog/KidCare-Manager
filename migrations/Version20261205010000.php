<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Banque, charges anticipees: depenses attendues sans date fixe (table bank_anticipated_charge), periodes
 * ou elles n'auront pas lieu (bank_anticipated_skip), et lien d'une operation a sa charge et a sa periode de paie.
 * Les operations existantes ne changent pas: les deux colonnes ajoutees ici sont vides.
 */
final class Version20261205010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Banque: charges anticipées (réservées dans le reste à vivre jusqu\'à la dépense réelle).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_anticipated_charge (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, account_id INTEGER NOT NULL, category_id INTEGER DEFAULT NULL, member_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, encrypted_label VARCHAR(2048) NOT NULL, amount NUMERIC(12, 2) NOT NULL, frequency VARCHAR(24) NOT NULL, month SMALLINT DEFAULT NULL, start_date DATE NOT NULL, end_date DATE DEFAULT NULL, is_active BOOLEAN DEFAULT 1 NOT NULL, stopped_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_BANK_ANTICIPATED_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_ANTICIPATED_ACCOUNT FOREIGN KEY (account_id) REFERENCES bank_account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_ANTICIPATED_CATEGORY FOREIGN KEY (category_id) REFERENCES bank_category (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_ANTICIPATED_MEMBER FOREIGN KEY (member_id) REFERENCES bank_household_member (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_38EF6423B5B48B91 ON bank_anticipated_charge (public_id)');
        $this->addSql('CREATE INDEX IDX_BANK_ANTICIPATED_USER_ACTIVE ON bank_anticipated_charge (user_id, is_active)');
        $this->addSql('CREATE INDEX IDX_38EF6423A76ED395 ON bank_anticipated_charge (user_id)');
        $this->addSql('CREATE INDEX IDX_38EF64239B6B5FBA ON bank_anticipated_charge (account_id)');
        $this->addSql('CREATE INDEX IDX_38EF642312469DE2 ON bank_anticipated_charge (category_id)');
        $this->addSql('CREATE INDEX IDX_38EF64237597D3FE ON bank_anticipated_charge (member_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_anticipated_skip (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, charge_id INTEGER NOT NULL, period VARCHAR(7) NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_BANK_ANTICIPATED_SKIP_CHARGE FOREIGN KEY (charge_id) REFERENCES bank_anticipated_charge (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BANK_ANTICIPATED_SKIP_PERIOD ON bank_anticipated_skip (charge_id, period)');
        $this->addSql('CREATE INDEX IDX_6FB7570155284914 ON bank_anticipated_skip (charge_id)');
        $this->addSql('ALTER TABLE bank_transaction ADD COLUMN anticipated_charge_id INTEGER DEFAULT NULL REFERENCES bank_anticipated_charge (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE bank_transaction ADD COLUMN anticipated_period VARCHAR(7) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_BANK_TRANSACTION_ANTICIPATED ON bank_transaction (anticipated_charge_id, anticipated_period)');
    }

    public function down(Schema $schema): void
    {
        // SQLite ne supprime pas une colonne portant une cle etrangere (bank_transaction.anticipated_charge_id).
        $this->throwIrreversibleMigrationException('Restaurer la sauvegarde de la base faite avant la migration.');
    }
}
