<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retire le titre et le texte lisibles, remplaces par les colonnes chiffrees (Version20261224040000). Refuse tant
 * qu'une seule valeur lisible reste: app:courses:encrypt-texts --clear-readable ne les vide qu'apres avoir tout chiffre
 * et relu. Le fichier garde encore les anciennes pages: les retirer demande un VACUUM.
 */
final class Version20261224050000 extends AbstractMigration
{
    private const READABLE = ['title', 'message'];

    public function getDescription(): string
    {
        return 'Notifications : retire le titre et le texte lisibles, remplacés par leurs colonnes chiffrées (refusé tant qu\'une valeur lisible reste).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::READABLE as $column) {
            $left = (int) $this->connection->fetchOne(sprintf("SELECT COUNT(*) FROM user_notification WHERE %1\$s IS NOT NULL AND %1\$s <> ''", $column));
            $this->abortIf($left > 0, sprintf('%d valeur(s) encore lisible(s) dans user_notification.%s : lancez d\'abord app:courses:encrypt-texts --clear-readable. Rien n\'a été modifié.', $left, $column));
        }
        foreach (self::READABLE as $column) {
            $this->addSql('ALTER TABLE user_notification DROP COLUMN ' . $column);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les textes lisibles n\'existent plus : revenir en arrière se fait en restaurant la sauvegarde faite juste avant, avec le code qui allait avec.');
    }
}
