<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Seconde etape de connexion: secret de l'application d'authentification (chiffre) et codes de secours
 * (haches, en JSON), par compte. Vides tant que le compte ne l'a pas activee.
 */
final class Version20261203180100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comptes: seconde etape de connexion (secret chiffre, codes de secours haches).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user ADD COLUMN totp_secret VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE user ADD COLUMN backup_codes CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP COLUMN totp_secret');
        $this->addSql('ALTER TABLE user DROP COLUMN backup_codes');
    }
}
