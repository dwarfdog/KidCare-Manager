<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reference par identifiant de deux categories de la Banque, pour chaque compte: celle des virements internes et celle
 * des versements de garde reportes dans la Banque. Chaque colonne est initialisee avec l'unique categorie active du
 * compte portant le nom fourni a la creation du compte; a defaut, ou en cas de doublon, elle reste vide.
 */
final class Version20261224070000 extends AbstractMigration
{
    /** Colonne: [index, nom de la categorie en minuscules]. */
    private const COLUMNS = [
        'transfer_bank_category_id' => ['IDX_8D93D6491BAEE10D', 'virement interne'],
        'nanny_bank_category_id' => ['IDX_8D93D649753C8332', 'nounou'],
    ];

    public function getDescription(): string
    {
        return 'Banque et Nounou : catégories des virements internes et des versements de garde retenues par leur identifiant (deux colonnes ajoutées, aucune opération ne change).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::COLUMNS as $column => [$index, $name]) {
            $this->addSql(sprintf('ALTER TABLE "user" ADD COLUMN %s INTEGER DEFAULT NULL REFERENCES bank_category (id) ON DELETE SET NULL', $column));
            $this->addSql(sprintf('CREATE INDEX %s ON "user" (%s)', $index, $column));
            $named = sprintf('FROM bank_category c WHERE c.user_id = "user".id AND LOWER(c.name) = \'%s\' AND c.archived_at IS NULL', $name);
            $this->addSql(sprintf('UPDATE "user" SET %1$s = (SELECT c.id %2$s) WHERE (SELECT COUNT(*) %2$s) = 1', $column, $named));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::COLUMNS as $column => [$index]) {
            $this->addSql(sprintf('DROP INDEX %s', $index));
            $this->addSql(sprintf('ALTER TABLE "user" DROP COLUMN %s', $column));
        }
    }
}
