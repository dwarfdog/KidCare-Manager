<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Banque, prets:
 *  - un pret peut commencer plus tard (date de premiere echeance) ou avoir un differe (fonds verses le,
 *    duree, interets et assurance payes ou non pendant le differe, montant preleve pendant le differe);
 *  - une echeance peut etre reportee en fin de pret (table bank_loan_postponement).
 * Les prets existants ne changent pas: toutes les colonnes ajoutees ici sont vides ou a faux.
 */
final class Version20261204214000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Banque: prets qui commencent plus tard, differes, et reports d\'echeance en fin de pret.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_loan_postponement (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, loan_id INTEGER NOT NULL, transaction_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, month VARCHAR(7) NOT NULL, date DATE NOT NULL, amount NUMERIC(12, 2) NOT NULL, end_date_shifted BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_A031C277A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_A031C277CE73868F FOREIGN KEY (loan_id) REFERENCES bank_account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_A031C2772FC0CB0F FOREIGN KEY (transaction_id) REFERENCES bank_transaction (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_A031C277B5B48B91 ON bank_loan_postponement (public_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_BANK_LOAN_POSTPONEMENT_MONTH ON bank_loan_postponement (loan_id, month)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_A031C277A76ED395 ON bank_loan_postponement (user_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_A031C277CE73868F ON bank_loan_postponement (loan_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_A031C2772FC0CB0F ON bank_loan_postponement (transaction_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_first_payment_date DATE DEFAULT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_funds_date DATE DEFAULT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_deferral_months SMALLINT DEFAULT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_deferral_interest_paid BOOLEAN DEFAULT 0 NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_deferral_insurance_paid BOOLEAN DEFAULT 0 NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_deferral_insurance_to_capital BOOLEAN DEFAULT 0 NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bank_account ADD COLUMN loan_deferral_payment NUMERIC(12, 2) DEFAULT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE bank_loan_postponement');
        foreach (['loan_first_payment_date', 'loan_funds_date', 'loan_deferral_months', 'loan_deferral_interest_paid', 'loan_deferral_insurance_paid', 'loan_deferral_insurance_to_capital', 'loan_deferral_payment'] as $column) {
            $this->addSql('ALTER TABLE bank_account DROP COLUMN ' . $column);
        }
    }
}
