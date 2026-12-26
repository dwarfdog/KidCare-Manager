<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * bank_transaction.receipt_split: l'empreinte posee par Version20261223210000 ne porte que les montants (40
 * caracteres). Elle recoit ici sa seconde partie, celle des libelles, comme
 * App\Service\Course\CourseBankBridge::fingerprint(). Sans elle, un libelle est compare au nom actuel de sa categorie:
 * renommer une categorie de la Banque ferait passer toutes ces ventilations pour modifiees manuellement.
 *
 * Un ticket nomme chaque ligne comme sa categorie: l'empreinte prend ce nom, sans lire les libelles (chiffres). Un
 * libelle ou un montant change manuellement n'y correspond pas et reste donc detecte. A passer avant de renommer une
 * categorie. Seule cette colonne technique change: aucun montant, aucune categorie, aucun libelle. Rejouee, elle ne
 * fait rien.
 */
final class Version20261224030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Banque : complète l\'empreinte des répartitions écrites par un ticket (colonne technique seule, aucun montant ni catégorie).';
    }

    public function up(Schema $schema): void
    {
        $labels = [];
        foreach ($this->connection->fetchAllAssociative('SELECT s.transaction_id, s.category_id, c.name FROM bank_transaction_split s LEFT JOIN bank_category c ON c.id = s.category_id') as $split) {
            $labels[(int) $split['transaction_id']][] = (int) $split['category_id'] . ':' . $split['name'];
        }
        $rows = $this->connection->fetchAllAssociative('SELECT id, receipt_split FROM bank_transaction WHERE LENGTH(receipt_split) = 40 ORDER BY id');
        foreach ($rows as $row) {
            $names = $labels[(int) $row['id']] ?? [];
            sort($names);
            $this->addSql('UPDATE bank_transaction SET receipt_split = ? WHERE id = ?', [$row['receipt_split'] . ':' . sha1(implode("\n", $names)), (int) $row['id']]);
        }
        $this->write(sprintf('%d répartition(s) complétée(s).', count($rows)));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE bank_transaction SET receipt_split = SUBSTR(receipt_split, 1, 40) WHERE LENGTH(receipt_split) = 81');
    }

    public function isTransactional(): bool
    {
        return true;
    }
}
