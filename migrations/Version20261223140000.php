<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses sans reseau: les actions recues d'un appareil (jamais refaites deux fois) et les conflits a resoudre sur
 * l'ecran « Conflits ». Deux tables nouvelles, rien d'existant n'est touche.
 */
final class Version20261223140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses sans réseau : actions reçues d\'un appareil et conflits à trancher (deux nouvelles tables).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_offline_action (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, action_id VARCHAR(40) NOT NULL, op VARCHAR(30) NOT NULL, outcome VARCHAR(10) NOT NULL, result CLOB DEFAULT NULL, made_at_ms BIGINT NOT NULL, received_at DATETIME NOT NULL, CONSTRAINT FK_C5420284A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_OFFLINE_ACTION ON course_offline_action (user_id, action_id)');
        $this->addSql('CREATE INDEX IDX_C5420284A76ED395 ON course_offline_action (user_id)');
        $this->addSql('CREATE TABLE course_offline_conflict (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, kind VARCHAR(10) NOT NULL, op VARCHAR(30) NOT NULL, target_kind VARCHAR(10) NOT NULL, target_id VARCHAR(40) DEFAULT NULL, action_id VARCHAR(40) NOT NULL, field VARCHAR(40) DEFAULT NULL, encrypted_label CLOB NOT NULL, encrypted_mine CLOB DEFAULT NULL, encrypted_theirs CLOB DEFAULT NULL, encrypted_message CLOB DEFAULT NULL, encrypted_payload CLOB DEFAULT NULL, made_at DATETIME NOT NULL, detected_at DATETIME NOT NULL, resolved_at DATETIME DEFAULT NULL, resolution VARCHAR(10) DEFAULT NULL, CONSTRAINT FK_5BE204D1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5BE204D1B5B48B91 ON course_offline_conflict (public_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_OFFLINE_CONFLICT_OPEN ON course_offline_conflict (user_id, resolved_at)');
        $this->addSql('CREATE INDEX IDX_5BE204D1A76ED395 ON course_offline_conflict (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_offline_conflict');
        $this->addSql('DROP TABLE course_offline_action');
    }
}
