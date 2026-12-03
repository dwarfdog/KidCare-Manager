<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les deux anciennes tables de prix disparaissent: tous les prix sont dans le releve unique
 * (course_price_observation) depuis la migration Version20261203150000, et plus aucun code ne les lit.
 * Elles etaient vides.
 */
final class Version20261203170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: suppression des anciennes tables de prix course_external_price et course_day_price, remplacees par le releve unique.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_external_price');
        $this->addSql('DROP TABLE course_day_price');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_external_price (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL, store_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, source VARCHAR(20) NOT NULL, source_id VARCHAR(40) NOT NULL, price NUMERIC(10, 4) NOT NULL, currency VARCHAR(3) DEFAULT \'EUR\' NOT NULL, discounted BOOLEAN DEFAULT 0 NOT NULL, observed_on DATE NOT NULL, place_name VARCHAR(160) DEFAULT NULL, fetched_at DATETIME NOT NULL, CONSTRAINT FK_749B66EA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_749B66E4584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_749B66EB092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_749B66EB5B48B91 ON course_external_price (public_id)');
        $this->addSql('CREATE INDEX IDX_749B66EA76ED395 ON course_external_price (user_id)');
        $this->addSql('CREATE INDEX IDX_749B66E4584665A ON course_external_price (product_id)');
        $this->addSql('CREATE INDEX IDX_749B66EB092A811 ON course_external_price (store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_EXT_PRICE_USER_PRODUCT ON course_external_price (user_id, product_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COURSE_EXT_PRICE_SOURCE ON course_external_price (user_id, source, source_id)');
        $this->addSql('CREATE TABLE course_day_price (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_group_id INTEGER DEFAULT NULL, product_id INTEGER DEFAULT NULL, store_id INTEGER DEFAULT NULL, public_id VARCHAR(26) NOT NULL, chain VARCHAR(120) NOT NULL, source VARCHAR(20) NOT NULL, label VARCHAR(255) NOT NULL, price NUMERIC(10, 4) NOT NULL, unit VARCHAR(12) NOT NULL, content_quantity NUMERIC(10, 3) DEFAULT NULL, content_unit VARCHAR(12) DEFAULT NULL, unit_count NUMERIC(10, 3) DEFAULT NULL, discounted BOOLEAN DEFAULT 0 NOT NULL, source_url VARCHAR(500) DEFAULT NULL, confidence VARCHAR(8) NOT NULL, observed_on DATE NOT NULL, fetched_at DATETIME NOT NULL, CONSTRAINT FK_F1A4DE91A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1A4DE9135E4B3D0 FOREIGN KEY (product_group_id) REFERENCES course_product_group (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1A4DE914584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1A4DE91B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F1A4DE91B5B48B91 ON course_day_price (public_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE91A76ED395 ON course_day_price (user_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE9135E4B3D0 ON course_day_price (product_group_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE914584665A ON course_day_price (product_id)');
        $this->addSql('CREATE INDEX IDX_F1A4DE91B092A811 ON course_day_price (store_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_DAY_PRICE_USER_GROUP ON course_day_price (user_id, product_group_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_DAY_PRICE_USER_PRODUCT ON course_day_price (user_id, product_id)');
    }
}
