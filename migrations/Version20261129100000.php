<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Socle de donnees du module Bank (audit de novembre 2026).
 */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bank: date d\'occurrence theorique et marqueur de retouche manuelle sur les operations (unicite par recurrence et par pret), capital de reference date sur les prets, famille besoins/envies/epargne sur les categories, alertes reduites a "operation a verifier", origine des operations retablie apres edition, type de compte "Credit" fusionne dans "Pret", table bank_recurring_exception (jamais utilisee) supprimee.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bank_transaction ADD COLUMN occurrence_date DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE bank_transaction ADD COLUMN manually_edited_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE bank_account RENAME COLUMN loan_remaining_capital TO loan_reference_capital');
        $this->addSql('ALTER TABLE bank_account ADD COLUMN loan_reference_date DATE DEFAULT NULL');
        $this->addSql('DROP TABLE bank_recurring_exception');
        $this->addSql('ALTER TABLE bank_category ADD COLUMN budget_family VARCHAR(16) DEFAULT NULL');

        // Alertes: seule l'alerte "operation a verifier" subsiste. Les anciens reglages (solde, budget,
        // recurrence prochaine ou absente) disparaissent, avec leurs notifications encore non lues.
        $this->addSql('DELETE FROM bank_alert_setting');
        $this->addSql("DELETE FROM user_notification WHERE read_at IS NULL AND (dedupe_key LIKE 'bank_low:%' OR dedupe_key LIKE 'bank_budget:%' OR dedupe_key LIKE 'bank_recurring_upcoming:%' OR dedupe_key LIKE 'bank_recurring_missing:%')");

        // Le type "Credit" n'avait aucun suivi propre: seul "Pret" subsiste.
        $this->addSql("UPDATE bank_account SET type = 'loan' WHERE type = 'credit'");

        // L'edition d'une operation remettait son origine a "manual". Elle est retablie d'apres les liens
        // encore presents, et l'operation est marquee "retouchee a la main" a la date de sa derniere modification.
        $this->addSql("UPDATE bank_transaction SET source = 'recurring', manually_edited_at = updated_at WHERE source = 'manual' AND recurring_rule_id IS NOT NULL");
        $this->addSql("UPDATE bank_transaction SET source = 'loan', manually_edited_at = updated_at WHERE source = 'manual' AND loan_account_id IS NOT NULL");
        $this->addSql("UPDATE bank_transaction SET source = 'kidcare' WHERE source = 'manual' AND monthly_payment_id IS NOT NULL");
        $this->addSql("UPDATE bank_transaction SET source = 'courses' WHERE source = 'manual' AND id IN (SELECT bank_transaction_id FROM course_receipt WHERE bank_transaction_id IS NOT NULL)");
        $this->addSql("UPDATE bank_transaction SET source = 'transfer' WHERE source = 'manual' AND mirror_transaction_id IS NOT NULL AND transfer_group IS NOT NULL");
        $this->addSql("UPDATE bank_transaction SET source = 'import' WHERE source = 'manual' AND import_batch_id IS NOT NULL");

        // Le capital restant stocke etait a jour des echeances realisees: il devient le capital de
        // reference, date de la derniere echeance realisee (a defaut, de la creation du suivi).
        $this->addSql(<<<'SQL'
            UPDATE bank_account
            SET loan_reference_date = COALESCE(
                (SELECT MAX(t.transaction_date) FROM bank_transaction t
                 WHERE t.loan_account_id = bank_account.id AND t.archived_at IS NULL AND t.status IN ('real', 'reconciled')),
                initial_balance_date
            )
            WHERE type = 'loan' AND loan_reference_capital IS NOT NULL
            SQL);
    }

    public function postUp(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, frequency, interval_days, start_date FROM bank_recurring_rule') as $rule) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, transaction_date, archived_at FROM bank_transaction WHERE recurring_rule_id = ? ORDER BY transaction_date, id',
                [$rule['id']],
            );
            $this->assignOccurrences(
                $rows,
                fn (string $date): string => $this->nearestRuleDate($rule, $date),
                fn (string $theoretical): string => $this->ruleSlot($rule, $theoretical),
                $this->ruleTolerance($rule),
                'recurring_rule_id',
            );
        }

        foreach ($this->connection->fetchAllAssociative("SELECT id, loan_payment_day FROM bank_account WHERE type = 'loan'") as $loan) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, transaction_date, archived_at FROM bank_transaction WHERE loan_account_id = ? ORDER BY transaction_date, id',
                [$loan['id']],
            );
            $day = $loan['loan_payment_day'] !== null ? (int) $loan['loan_payment_day'] : null;
            $this->assignOccurrences(
                $rows,
                fn (string $date): string => $day !== null ? $this->nearestMonthlyDate($day, $date) : $date,
                static fn (string $theoretical): string => substr($theoretical, 0, 7),
                15,
                'loan_account_id',
            );
        }

        $this->connection->executeStatement('CREATE UNIQUE INDEX UNIQ_BANK_TRANSACTION_RULE_OCCURRENCE ON bank_transaction (recurring_rule_id, occurrence_date)');
        $this->connection->executeStatement('CREATE UNIQUE INDEX UNIQ_BANK_TRANSACTION_LOAN_OCCURRENCE ON bank_transaction (loan_account_id, occurrence_date)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_BANK_TRANSACTION_RULE_OCCURRENCE');
        $this->addSql('DROP INDEX UNIQ_BANK_TRANSACTION_LOAN_OCCURRENCE');
        $this->addSql('ALTER TABLE bank_transaction DROP COLUMN occurrence_date');
        $this->addSql('ALTER TABLE bank_transaction DROP COLUMN manually_edited_at');
        $this->addSql('ALTER TABLE bank_account DROP COLUMN loan_reference_date');
        $this->addSql('ALTER TABLE bank_category DROP COLUMN budget_family');
        $this->addSql('ALTER TABLE bank_account RENAME COLUMN loan_reference_capital TO loan_remaining_capital');
        $this->addSql('CREATE TABLE bank_recurring_exception (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, rule_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, exception_date DATE NOT NULL, "action" VARCHAR(24) NOT NULL, override_date DATE DEFAULT NULL, override_amount NUMERIC(12, 2) DEFAULT NULL, override_encrypted_label VARCHAR(2048) DEFAULT NULL, CONSTRAINT FK_BANK_RECURRING_EXCEPTION_USER FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_BANK_RECURRING_EXCEPTION_RULE FOREIGN KEY (rule_id) REFERENCES bank_recurring_rule (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BANK_RECURRING_EXCEPTION_DATE ON bank_recurring_exception (rule_id, exception_date)');
        $this->addSql('CREATE INDEX IDX_EC4E738BA76ED395 ON bank_recurring_exception (user_id)');
        $this->addSql('CREATE INDEX IDX_EC4E738B744E0351 ON bank_recurring_exception (rule_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_EC4E738BB5B48B91 ON bank_recurring_exception (public_id)');
    }

    /**
     * Rattache chaque operation a l'occurrence theorique la plus proche. Une periode ne porte qu'une
     * occurrence: les operations non archivees passent d'abord, de la mieux placee a la moins bien placee;
     * une operation vivante sans periode libre est detachee et redevient une operation ordinaire. Une
     * operation archivee n'occupe une periode (occurrence sautee) que si aucune operation vivante ne la tient.
     *
     * @param list<array<string, mixed>> $rows
     * @param callable(string): string   $nearest
     * @param callable(string): string   $slot
     */
    private function assignOccurrences(array $rows, callable $nearest, callable $slot, int $tolerance, string $linkColumn): void
    {
        $candidates = [];
        foreach ($rows as $row) {
            $date = substr((string) $row['transaction_date'], 0, 10);
            $theoretical = $nearest($date);
            $candidates[] = [
                'id' => (int) $row['id'],
                'date' => $date,
                'archived' => $row['archived_at'] !== null,
                'theoretical' => $theoretical,
                'gap' => abs($this->daysBetween($theoretical, $date)),
            ];
        }
        usort($candidates, static fn (array $left, array $right): int => [$left['archived'], $left['gap'], $left['date'], $left['id']] <=> [$right['archived'], $right['gap'], $right['date'], $right['id']]);

        $taken = [];
        foreach ($candidates as $candidate) {
            $key = $slot($candidate['theoretical']);
            if ($candidate['gap'] <= $tolerance && !isset($taken[$key])) {
                $taken[$key] = true;
                $this->connection->executeStatement('UPDATE bank_transaction SET occurrence_date = ? WHERE id = ?', [$candidate['theoretical'], $candidate['id']]);
                continue;
            }
            if (!$candidate['archived']) {
                $this->connection->executeStatement(
                    'UPDATE bank_transaction SET ' . $linkColumn . " = NULL, source = 'manual', manually_edited_at = NULL WHERE id = ?",
                    [$candidate['id']],
                );
            }
        }
    }

    /** @param array<string, mixed> $rule */
    private function nearestRuleDate(array $rule, string $date): string
    {
        $start = substr((string) $rule['start_date'], 0, 10);
        switch ($rule['frequency']) {
            case 'weekly':
            case 'custom_days':
                $step = $rule['frequency'] === 'weekly' ? 7 : max(1, (int) ($rule['interval_days'] ?? 1));
                $index = (int) round($this->daysBetween($start, $date) / $step);

                return (new \DateTimeImmutable($start))->modify(sprintf('%+d days', $index * $step))->format('Y-m-d');
            case 'yearly':
                $best = null;
                $year = (int) substr($date, 0, 4);
                foreach ([$year - 1, $year, $year + 1] as $candidateYear) {
                    $candidate = $this->clamp($candidateYear, (int) substr($start, 5, 2), (int) substr($start, 8, 2));
                    if ($best === null || abs($this->daysBetween($candidate, $date)) < abs($this->daysBetween($best, $date))) {
                        $best = $candidate;
                    }
                }

                return (string) $best;
            default:
                return $this->nearestMonthlyDate((int) substr($start, 8, 2), $date);
        }
    }

    private function nearestMonthlyDate(int $day, string $date): string
    {
        $month = new \DateTimeImmutable(substr($date, 0, 7) . '-01');
        $best = null;
        foreach (['-1 month', '+0 month', '+1 month'] as $shift) {
            $shifted = $month->modify($shift);
            $candidate = $this->clamp((int) $shifted->format('Y'), (int) $shifted->format('m'), $day);
            if ($best === null || abs($this->daysBetween($candidate, $date)) < abs($this->daysBetween($best, $date))) {
                $best = $candidate;
            }
        }

        return (string) $best;
    }

    /** @param array<string, mixed> $rule */
    private function ruleSlot(array $rule, string $theoretical): string
    {
        return match ($rule['frequency']) {
            'weekly', 'custom_days' => $theoretical,
            'yearly' => substr($theoretical, 0, 4),
            default => substr($theoretical, 0, 7),
        };
    }

    /** @param array<string, mixed> $rule */
    private function ruleTolerance(array $rule): int
    {
        return match ($rule['frequency']) {
            'weekly' => 3,
            'custom_days' => intdiv(max(1, (int) ($rule['interval_days'] ?? 1)), 2),
            'yearly' => 182,
            default => 15,
        };
    }

    private function clamp(int $year, int $month, int $day): string
    {
        $first = (new \DateTimeImmutable())->setDate($year, $month, 1);

        return $first->setDate($year, $month, min($day, (int) $first->format('t')))->format('Y-m-d');
    }

    private function daysBetween(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    }
}
