<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Jetons relus et ecrits dans le cache d'Anthropic, par demande a Claude. Vides pour les demandes anterieures a cette
 * migration: leurs jetons de cache n'ont pas ete comptes.
 */
final class Version20261223230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses : jetons relus et écrits dans le cache d\'Anthropic, par demande à Claude (aucune donnée ne change).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_ai_usage ADD COLUMN cache_read_tokens INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE course_ai_usage ADD COLUMN cache_write_tokens INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_ai_usage DROP COLUMN cache_read_tokens');
        $this->addSql('ALTER TABLE course_ai_usage DROP COLUMN cache_write_tokens');
    }
}
