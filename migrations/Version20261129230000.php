<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partie Nounou: les contraintes d'unicite en base comptaient aussi les elements archives.
 *
 * Supprimer un tarif puis en recreer un a la meme date, ou reprendre le nom d'un template archive,
 * provoquait une erreur. L'unicite (hors archives) est controlee par l'application; de simples index
 * remplacent les contraintes.
 */
final class Version20261129230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KidCare: unicite des tarifs et des templates controlee hors archives (index simples).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_TEMPLATE_USER_NANNY_NAME');
        $this->addSql('CREATE INDEX IDX_TEMPLATE_USER_NANNY_NAME ON care_template (user_id, nanny_id, name)');
        $this->addSql('DROP INDEX UNIQ_NANNY_RATE_EFFECTIVE_DATE');
        $this->addSql('DROP INDEX UNIQ_NANNY_RATE_SNAPSHOT_EFFECTIVE_DATE');
        $this->addSql('CREATE INDEX IDX_NANNY_RATE_EFFECTIVE_DATE ON nanny_rate (user_id, nanny_id, effective_from)');
        // Cet index etait jusque-la tenu par la contrainte d'unicite sur les memes colonnes.
        $this->addSql('CREATE INDEX IDX_NANNY_RATE_SNAPSHOT_DATE ON nanny_rate (user_id, nanny_snapshot_key, effective_from)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_TEMPLATE_USER_NANNY_NAME');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_TEMPLATE_USER_NANNY_NAME ON care_template (user_id, nanny_id, name)');
        $this->addSql('DROP INDEX IDX_NANNY_RATE_EFFECTIVE_DATE');
        $this->addSql('DROP INDEX IDX_NANNY_RATE_SNAPSHOT_DATE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_NANNY_RATE_EFFECTIVE_DATE ON nanny_rate (user_id, nanny_id, effective_from)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_NANNY_RATE_SNAPSHOT_EFFECTIVE_DATE ON nanny_rate (user_id, nanny_snapshot_key, effective_from)');
    }
}
