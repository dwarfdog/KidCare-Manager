<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Releve unique des prix: une ligne par prix observe (ticket, offre saisie, releve public, prix du web).
 * La table est remplie ici meme a partir de l'existant; ensuite l'application la tient a jour seule.
 * Les anciennes tables des prix publics et des prix du jour sont laissees en place (elles ne sont plus lues).
 */
final class Version20261203150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: releve unique des prix observes (course_price_observation), rempli a partir des tickets confirmes, des offres, des prix publics et des prix du jour.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_price_observation (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER DEFAULT NULL, product_group_id INTEGER DEFAULT NULL, store_id INTEGER DEFAULT NULL, receipt_id INTEGER DEFAULT NULL, receipt_line_id INTEGER DEFAULT NULL, offer_id INTEGER DEFAULT NULL, source VARCHAR(12) NOT NULL, origin VARCHAR(20) DEFAULT NULL, origin_ref VARCHAR(40) DEFAULT NULL, observed_on DATE NOT NULL, valid_until DATE DEFAULT NULL, unit VARCHAR(12) NOT NULL, unit_price NUMERIC(10, 4) NOT NULL, paid_unit_price NUMERIC(10, 4) DEFAULT NULL, discounted BOOLEAN DEFAULT 0 NOT NULL, quantity NUMERIC(10, 3) DEFAULT NULL, total_amount NUMERIC(12, 2) DEFAULT NULL, paid_amount NUMERIC(12, 2) DEFAULT NULL, content_quantity NUMERIC(10, 3) DEFAULT NULL, content_unit VARCHAR(12) DEFAULT NULL, unit_count NUMERIC(10, 3) DEFAULT NULL, encrypted_label VARCHAR(2048) DEFAULT NULL, source_label VARCHAR(255) DEFAULT NULL, place_name VARCHAR(160) DEFAULT NULL, source_url VARCHAR(500) DEFAULT NULL, confidence VARCHAR(8) DEFAULT NULL, currency VARCHAR(3) DEFAULT \'EUR\' NOT NULL, recorded_at DATETIME NOT NULL, CONSTRAINT FK_622031F5A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_622031F54584665A FOREIGN KEY (product_id) REFERENCES course_product (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_622031F535E4B3D0 FOREIGN KEY (product_group_id) REFERENCES course_product_group (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_622031F5B092A811 FOREIGN KEY (store_id) REFERENCES course_store (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_622031F52B5CA896 FOREIGN KEY (receipt_id) REFERENCES course_receipt (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_622031F55E31D0BC FOREIGN KEY (receipt_line_id) REFERENCES course_receipt_line (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_622031F553C674EE FOREIGN KEY (offer_id) REFERENCES course_offer (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_622031F55E31D0BC ON course_price_observation (receipt_line_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_622031F553C674EE ON course_price_observation (offer_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRICE_OBS_USER_SOURCE ON course_price_observation (user_id, source)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRICE_OBS_USER_PRODUCT ON course_price_observation (user_id, product_id)');
        $this->addSql('CREATE INDEX IDX_COURSE_PRICE_OBS_ORIGIN ON course_price_observation (user_id, origin, origin_ref)');
        $this->addSql('CREATE INDEX IDX_622031F5A76ED395 ON course_price_observation (user_id)');
        $this->addSql('CREATE INDEX IDX_622031F54584665A ON course_price_observation (product_id)');
        $this->addSql('CREATE INDEX IDX_622031F535E4B3D0 ON course_price_observation (product_group_id)');
        $this->addSql('CREATE INDEX IDX_622031F5B092A811 ON course_price_observation (store_id)');
        $this->addSql('CREATE INDEX IDX_622031F52B5CA896 ON course_price_observation (receipt_id)');

        // Prix publics (Open Prices) et prix du jour (web): recopies tels quels.
        $this->addSql("INSERT INTO course_price_observation (user_id, product_id, store_id, source, origin, origin_ref, observed_on, unit, unit_price, discounted, place_name, currency, recorded_at) SELECT user_id, product_id, store_id, 'public', source, source_id, observed_on, 'piece', price, discounted, place_name, currency, fetched_at FROM course_external_price");
        $this->addSql("INSERT INTO course_price_observation (user_id, product_id, product_group_id, store_id, source, observed_on, unit, unit_price, discounted, content_quantity, content_unit, unit_count, source_label, source_url, confidence, currency, recorded_at) SELECT user_id, product_id, product_group_id, store_id, 'web', observed_on, unit, price, discounted, content_quantity, content_unit, unit_count, label, source_url, confidence, 'EUR', fetched_at FROM course_day_price");
        // Offres saisies non archivees.
        $this->addSql("INSERT INTO course_price_observation (user_id, product_id, store_id, offer_id, source, observed_on, valid_until, unit, unit_price, discounted, currency, recorded_at) SELECT user_id, product_id, store_id, id, 'offer', starts_on, ends_on, unit, unit_price, 0, 'EUR', CURRENT_TIMESTAMP FROM course_offer WHERE archived_at IS NULL");
    }

    /**
     * Prix des tickets confirmes: une ligne par ligne d'article rattachee a un produit. Le calcul est celui
     * de App\Service\Course\CoursePriceObservationWriter::ticketPrice(), recopie ici pour que la migration
     * reste rejouable telle quelle meme si ce service change un jour.
     */
    public function postUp(Schema $schema): void
    {
        $lines = $this->connection->fetchAllAssociative(
            "SELECT l.id AS line_id, l.user_id, l.product_id, l.quantity, l.unit, l.unit_price, l.line_total, l.discount_amount, l.encrypted_raw_label, r.id AS receipt_id, r.store_id, r.purchase_date"
            . " FROM course_receipt_line l INNER JOIN course_receipt r ON r.id = l.receipt_id"
            . " WHERE r.status = 'confirmed' AND r.archived_at IS NULL AND r.purchase_date IS NOT NULL AND l.kind = 'product' AND l.product_id IS NOT NULL ORDER BY l.id ASC"
        );
        $now = date('Y-m-d H:i:s');
        foreach ($lines as $line) {
            $quantity = (float) $line['quantity'];
            if ($quantity <= 0) {
                continue;
            }
            $total = (float) $line['line_total'];
            $unitPrice = $line['unit_price'] !== null ? (float) $line['unit_price'] : round($total / $quantity, 4);
            if ($unitPrice <= 0) {
                continue;
            }
            $paid = round($total - (float) $line['discount_amount'], 2);
            $this->connection->insert('course_price_observation', [
                'user_id' => (int) $line['user_id'],
                'product_id' => (int) $line['product_id'],
                'store_id' => $line['store_id'] !== null ? (int) $line['store_id'] : null,
                'receipt_id' => (int) $line['receipt_id'],
                'receipt_line_id' => (int) $line['line_id'],
                'source' => 'ticket',
                'observed_on' => substr((string) $line['purchase_date'], 0, 10),
                'unit' => (string) $line['unit'],
                'unit_price' => number_format($unitPrice, 4, '.', ''),
                'paid_unit_price' => number_format(round($paid / $quantity, 4), 4, '.', ''),
                'discounted' => (float) $line['discount_amount'] > 0 ? 1 : 0,
                'quantity' => number_format($quantity, 3, '.', ''),
                'total_amount' => number_format($total, 2, '.', ''),
                'paid_amount' => number_format($paid, 2, '.', ''),
                'encrypted_label' => (string) $line['encrypted_raw_label'],
                'currency' => 'EUR',
                'recorded_at' => $now,
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_price_observation');
    }
}
