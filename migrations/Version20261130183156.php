<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130183156 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: confirmation sans relecture des tickets sûrs active par defaut.';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_settings AS SELECT id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days, auto_confirm_sure FROM course_settings');
        $this->addSql('DROP TABLE course_settings');
        $this->addSql('CREATE TABLE course_settings (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, ai_auto_enabled BOOLEAN DEFAULT 1 NOT NULL, ai_model VARCHAR(40) DEFAULT \'claude-opus-5-5\' NOT NULL, ai_monthly_cap INTEGER DEFAULT 50 NOT NULL, search_places CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , search_radius_km INTEGER DEFAULT 10 NOT NULL, price_max_age_days INTEGER DEFAULT 180 NOT NULL, auto_confirm_sure BOOLEAN DEFAULT 1 NOT NULL, CONSTRAINT FK_4CF1CD93A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_settings (id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days, auto_confirm_sure) SELECT id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days, auto_confirm_sure FROM __temp__course_settings');
        $this->addSql('DROP TABLE __temp__course_settings');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_SETTINGS_USER ON course_settings (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4CF1CD93B5B48B91 ON course_settings (public_id)');
        // La confirmation sans relecture des tickets sûrs est active d'office (reglable dans Courses > Reglages > Reglages).
        $this->addSql('UPDATE course_settings SET auto_confirm_sure = 1');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__course_settings AS SELECT id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days, auto_confirm_sure FROM course_settings');
        $this->addSql('DROP TABLE course_settings');
        $this->addSql('CREATE TABLE course_settings (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, public_id VARCHAR(26) NOT NULL, ai_auto_enabled BOOLEAN DEFAULT 1 NOT NULL, ai_model VARCHAR(40) DEFAULT \'claude-opus-5-5\' NOT NULL, ai_monthly_cap INTEGER DEFAULT 50 NOT NULL, search_places CLOB DEFAULT \'[]\' NOT NULL --(DC2Type:json)
        , search_radius_km INTEGER DEFAULT 10 NOT NULL, price_max_age_days INTEGER DEFAULT 180 NOT NULL, auto_confirm_sure BOOLEAN DEFAULT 0 NOT NULL, CONSTRAINT FK_4CF1CD93A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO course_settings (id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days, auto_confirm_sure) SELECT id, user_id, public_id, ai_auto_enabled, ai_model, ai_monthly_cap, search_places, search_radius_km, price_max_age_days, auto_confirm_sure FROM __temp__course_settings');
        $this->addSql('DROP TABLE __temp__course_settings');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4CF1CD93B5B48B91 ON course_settings (public_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_SETTINGS_USER ON course_settings (user_id)');
    }
}
