<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses, tickets:
 *  - course_attachment.missing_accepted_at: la perte du fichier d'origine d'un ticket est acceptee
 *    (app:courses:ticket-files --accept-missing);
 *  - course_product.proposed_source: d'ou vient le contenu propose a cote des champs d'un article (« ticket », ou
 *    null pour Claude);
 *  - bank_transaction.receipt_split: empreinte de la repartition qu'un ticket a ecrite sur l'operation. Si la
 *    repartition n'y ressemble plus, elle a ete retouchee dans la Banque: un changement de famille la garde.
 *
 * Seules les operations deja portees par un ticket confirme recoivent une valeur (leur repartition actuelle); aucun
 * montant, aucune categorie et aucune ventilation ne changent.
 */
final class Version20261223210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : perte acceptée d\'un fichier de ticket, origine d\'un contenu proposé, répartition écrite par un ticket (3 colonnes).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_attachment ADD COLUMN missing_accepted_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE course_product ADD COLUMN proposed_source VARCHAR(10) DEFAULT NULL');
        $this->addSql('ALTER TABLE bank_transaction ADD COLUMN receipt_split VARCHAR(81) DEFAULT NULL');

        $splits = [];
        foreach ($this->connection->fetchAllAssociative('SELECT transaction_id, category_id, amount FROM bank_transaction_split') as $split) {
            $splits[(int) $split['transaction_id']][] = (int) $split['category_id'] . ':' . (int) round(abs((float) $split['amount']) * 100);
        }
        $carried = $this->connection->fetchAllAssociative('SELECT DISTINCT t.id, t.category_id FROM bank_transaction t INNER JOIN course_receipt_payment p ON p.bank_transaction_id = t.id INNER JOIN course_receipt r ON r.id = p.receipt_id WHERE r.status = \'confirmed\' AND r.archived_at IS NULL AND t.archived_at IS NULL');
        foreach ($carried as $row) {
            // Meme calcul que App\Service\Course\CourseBankBridge::fingerprint(), sans les libelles (chiffres).
            $parts = $splits[(int) $row['id']] ?? [];
            sort($parts);
            $this->addSql('UPDATE bank_transaction SET receipt_split = ? WHERE id = ?', [sha1((int) $row['category_id'] . '|' . implode(',', $parts)), (int) $row['id']]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bank_transaction DROP COLUMN receipt_split');
        $this->addSql('ALTER TABLE course_product DROP COLUMN proposed_source');
        $this->addSql('ALTER TABLE course_attachment DROP COLUMN missing_accepted_at');
    }
}
