<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Tient le releve des prix (App\Entity\CoursePriceObservation) a jour pour ce qui se deduit d'autres
 * donnees: les prix « ticket » (une ligne par ligne de ticket confirme) et les prix « offer » (une ligne
 * par offre saisie non archivee).
 *
 * Aucun appel direct n'est necessaire: App\EventListener\CoursePriceObservationListener le declenche a chaque
 * enregistrement d'un ticket, d'une ligne ou d'une offre. Il ecrit directement en SQL (jamais par Doctrine), pour
 * pouvoir tourner juste apres un enregistrement.
 *
 * Un prix « ticket » existe quand: le ticket est confirme, non archive et date; la ligne est un article
 * (ni consigne, ni remise), rattachee a un produit, de quantite et de prix positifs.
 *
 * Le contenu saisi sur une ligne de ticket (poids, volume ou nombre de pieces de cet achat) suit le prix:
 * un poids ou un volume dans content_quantity / content_unit, un nombre de pieces dans unit_count. Sans poids ni volume
 * saisi, content_quantity porte celui garde sur la ligne a la reunion de deux articles (kept_quantity); sans nombre de
 * pieces saisi, unit_count porte le nombre d'unites garde de meme. Le
 * lecteur (CoursePriceBook) le fait passer devant le contenu lu sur le libelle et celui de l'article.
 */
final class CoursePriceObservationWriter
{
    /** Colonnes comparees par verification(): tout ce qui se deduit du ticket ou de l'offre. */
    private const DERIVED = ['user_id', 'product_id', 'store_id', 'receipt_id', 'observed_on', 'valid_until', 'unit', 'unit_price', 'paid_unit_price', 'discounted', 'quantity', 'total_amount', 'paid_amount', 'encrypted_label', 'content_quantity', 'content_unit', 'unit_count'];

    /** Change a chaque ecriture: les lecteurs s'en servent pour oublier ce qu'ils ont garde en memoire. */
    private int $generation = 0;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function generation(): int
    {
        return $this->generation;
    }

    /** A appeler apres une mise a jour en masse du releve faite ailleurs (fusion de produits, de magasins). */
    public function touch(): void
    {
        ++$this->generation;
    }

    /**
     * Refait les prix « ticket » de ces tickets, d'apres leur etat enregistre.
     *
     * @param int[] $receiptIds
     */
    public function syncReceipts(array $receiptIds): void
    {
        foreach (array_chunk(array_values(array_unique(array_map('intval', $receiptIds))), 400) as $ids) {
            $this->connection->executeStatement('DELETE FROM course_price_observation WHERE source = ? AND receipt_id IN (?)', [CoursePriceObservation::SOURCE_TICKET, $ids], [\PDO::PARAM_STR, ArrayParameterType::INTEGER]);
            $this->insert($this->expectedTickets($ids, null));
        }
        ++$this->generation;
    }

    /**
     * Refait les prix « offer » de ces offres.
     *
     * @param int[] $offerIds
     */
    public function syncOffers(array $offerIds): void
    {
        foreach (array_chunk(array_values(array_unique(array_map('intval', $offerIds))), 400) as $ids) {
            $this->connection->executeStatement('DELETE FROM course_price_observation WHERE source = ? AND offer_id IN (?)', [CoursePriceObservation::SOURCE_OFFER, $ids], [\PDO::PARAM_STR, ArrayParameterType::INTEGER]);
            $this->insert($this->expectedOffers($ids, null));
        }
        ++$this->generation;
    }

    /**
     * Refait tous les prix « ticket » et « offer » (d'un compte, ou de tous). Les prix publics et ceux du
     * web ne se deduisent de rien: ils ne sont pas touches.
     *
     * @return array{tickets: int, offers: int} lignes ecrites
     */
    public function rebuild(?int $userId = null): array
    {
        return $this->connection->transactional(function () use ($userId): array {
            $where = $userId !== null ? ' AND user_id = ' . $userId : '';
            $this->connection->executeStatement('DELETE FROM course_price_observation WHERE source IN (?, ?)' . $where, [CoursePriceObservation::SOURCE_TICKET, CoursePriceObservation::SOURCE_OFFER]);
            $tickets = $this->expectedTickets(null, $userId);
            $offers = $this->expectedOffers(null, $userId);
            $this->insert($tickets);
            $this->insert($offers);
            ++$this->generation;

            return ['tickets' => count($tickets), 'offers' => count($offers)];
        });
    }

    /**
     * Verification: compare le releve a ce qu'il devrait contenir d'apres les tickets et les offres.
     * Une liste vide veut dire que tout concorde. Rien n'est ecrit.
     *
     * @return list<string> ecarts, en clair
     */
    public function drift(?int $userId = null): array
    {
        $where = $userId !== null ? ' AND user_id = ' . $userId : '';
        $differences = [];
        foreach ([
            ['ticket', 'receipt_line_id', 'ligne de ticket', $this->expectedTickets(null, $userId)],
            ['offer', 'offer_id', 'offre', $this->expectedOffers(null, $userId)],
        ] as [$source, $key, $what, $expected]) {
            $expected = array_column($expected, null, $key);
            $seen = [];
            foreach ($this->connection->fetchAllAssociative('SELECT * FROM course_price_observation WHERE source = ?' . $where, [$source]) as $row) {
                $id = $row[$key] !== null ? (int) $row[$key] : 0;
                if (!isset($expected[$id]) || isset($seen[$id])) {
                    $differences[] = sprintf('prix « %s » en trop (%s n° %d, relevé n° %d)', $source, $what, $id, $row['id']);
                    continue;
                }
                $seen[$id] = true;
                foreach (self::DERIVED as $column) {
                    if (self::same($expected[$id][$column] ?? null, $row[$column] ?? null) === false) {
                        $differences[] = sprintf('prix « %s » différent (%s n° %d) : %s vaut %s, attendu %s', $source, $what, $id, $column, $column === 'encrypted_label' ? '(libellé)' : var_export($row[$column], true), $column === 'encrypted_label' ? '(libellé)' : var_export($expected[$id][$column] ?? null, true));
                    }
                }
            }
            foreach (array_diff_key($expected, $seen) as $id => $row) {
                $differences[] = sprintf('prix « %s » manquant (%s n° %d)', $source, $what, $id);
            }
        }

        return $differences;
    }

    /**
     * Ecrit des lignes du releve, plusieurs par requete (toutes portent les memes colonnes).
     *
     * @param list<array<string, mixed>> $rows
     */
    private function insert(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_keys($rows[0]);
        $one = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, 40) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $values[] = $row[$column];
                }
            }
            $this->connection->executeStatement('INSERT INTO course_price_observation (' . implode(', ', $columns) . ') VALUES ' . implode(', ', array_fill(0, count($chunk), $one)), $values);
        }
    }

    private static function same(mixed $expected, mixed $actual): bool
    {
        if ($expected === null || $actual === null) {
            return $expected === $actual;
        }

        return is_numeric($expected) && is_numeric($actual) ? abs((float) $expected - (float) $actual) < 0.00005 : (string) $expected === (string) $actual;
    }

    /**
     * Les prix « ticket » tels qu'ils doivent etre, d'apres les tickets enregistres.
     *
     * @param int[]|null $receiptIds seulement ces tickets
     *
     * @return list<array<string, mixed>> lignes pretes a inserer
     */
    private function expectedTickets(?array $receiptIds, ?int $userId): array
    {
        if ($receiptIds === []) {
            return [];
        }
        $sql = 'SELECT l.id AS line_id, l.user_id, l.product_id, l.quantity, l.unit, l.unit_price, l.line_total, l.discount_amount, l.encrypted_raw_label, l.content_quantity, l.content_unit, l.kept_quantity, l.kept_unit, l.unit_count, r.id AS receipt_id, r.store_id, r.purchase_date'
            . ' FROM course_receipt_line l INNER JOIN course_receipt r ON r.id = l.receipt_id'
            . ' WHERE r.status = ? AND r.archived_at IS NULL AND r.purchase_date IS NOT NULL AND l.kind = ? AND l.product_id IS NOT NULL';
        $params = [CourseReceipt::STATUS_CONFIRMED, CourseReceiptLine::KIND_PRODUCT];
        $types = [\PDO::PARAM_STR, \PDO::PARAM_STR];
        if ($receiptIds !== null) {
            $sql .= ' AND r.id IN (?)';
            $params[] = $receiptIds;
            $types[] = ArrayParameterType::INTEGER;
        }
        if ($userId !== null) {
            $sql .= ' AND l.user_id = ?';
            $params[] = $userId;
            $types[] = \PDO::PARAM_INT;
        }
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($this->connection->fetchAllAssociative($sql . ' ORDER BY l.id ASC', $params, $types) as $line) {
            $price = self::ticketPrice($line['quantity'], $line['unit_price'], $line['line_total'], $line['discount_amount']);
            if ($price === null) {
                continue;
            }
            $typed = $line['content_quantity'] !== null && $line['content_unit'] !== null && (float) $line['content_quantity'] > 0 ? number_format((float) $line['content_quantity'], 3, '.', '') : null;
            $pieces = $typed !== null && $line['content_unit'] === CourseProduct::UNIT_PIECE;
            // Le poids ou le volume saisi, sinon celui garde a la reunion de deux articles.
            $weight = $typed !== null && !$pieces ? [$typed, (string) $line['content_unit']] : ($line['kept_quantity'] !== null && $line['kept_unit'] !== null ? [number_format((float) $line['kept_quantity'], 3, '.', ''), (string) $line['kept_unit']] : [null, null]);
            $rows[] = [
                'user_id' => (int) $line['user_id'],
                'product_id' => (int) $line['product_id'],
                'store_id' => $line['store_id'] !== null ? (int) $line['store_id'] : null,
                'receipt_id' => (int) $line['receipt_id'],
                'receipt_line_id' => (int) $line['line_id'],
                'source' => CoursePriceObservation::SOURCE_TICKET,
                'observed_on' => substr((string) $line['purchase_date'], 0, 10),
                'unit' => (string) $line['unit'],
                'unit_price' => number_format($price['unitPrice'], 4, '.', ''),
                'paid_unit_price' => number_format($price['paidUnitPrice'], 4, '.', ''),
                'discounted' => $price['discounted'] ? 1 : 0,
                'quantity' => number_format($price['quantity'], 3, '.', ''),
                'total_amount' => number_format($price['total'], 2, '.', ''),
                'paid_amount' => number_format($price['paid'], 2, '.', ''),
                'encrypted_label' => (string) $line['encrypted_raw_label'],
                'content_quantity' => $weight[0],
                'content_unit' => $weight[1],
                'unit_count' => $pieces ? $typed : $line['unit_count'],
                'currency' => 'EUR',
                'recorded_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Le prix que porte une ligne de ticket, ou null si elle n'en porte pas (quantite ou prix nuls).
     * Seul endroit ou ce calcul est fait: l'ecriture du releve des prix et le controle d'un prix a la
     * relecture passent tous deux par ici.
     *
     * @return array{quantity: float, unitPrice: float, paidUnitPrice: float, discounted: bool, total: float, paid: float}|null
     */
    public static function ticketPrice(float|string|int|null $quantity, float|string|int|null $unitPrice, float|string|int|null $lineTotal, float|string|int|null $discount): ?array
    {
        $quantity = (float) $quantity;
        if ($quantity <= 0) {
            return null;
        }
        $total = (float) $lineTotal;
        $normal = $unitPrice !== null ? (float) $unitPrice : round($total / $quantity, 4);
        if ($normal <= 0) {
            return null;
        }
        // Une remise ne depasse jamais le montant de la ligne (la relecture le refuse): bornee ici aussi, pour
        // qu'aucun prix paye negatif n'entre dans le releve si une ligne arrivait par un autre chemin.
        $discount = min(max(0.0, (float) $discount), max(0.0, $total));
        $paid = round($total - $discount, 2);

        return ['quantity' => $quantity, 'unitPrice' => $normal, 'paidUnitPrice' => round($paid / $quantity, 4), 'discounted' => $discount > 0, 'total' => $total, 'paid' => $paid];
    }

    /**
     * @param int[]|null $offerIds
     *
     * @return list<array<string, mixed>>
     */
    private function expectedOffers(?array $offerIds, ?int $userId): array
    {
        if ($offerIds === []) {
            return [];
        }
        $sql = 'SELECT id, user_id, product_id, store_id, unit_price, unit, starts_on, ends_on, content_quantity, content_unit, unit_count FROM course_offer WHERE archived_at IS NULL';
        $params = [];
        $types = [];
        if ($offerIds !== null) {
            $sql .= ' AND id IN (?)';
            $params[] = $offerIds;
            $types[] = ArrayParameterType::INTEGER;
        }
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
            $types[] = \PDO::PARAM_INT;
        }
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($this->connection->fetchAllAssociative($sql . ' ORDER BY id ASC', $params, $types) as $offer) {
            $rows[] = [
                'user_id' => (int) $offer['user_id'],
                'product_id' => (int) $offer['product_id'],
                'store_id' => (int) $offer['store_id'],
                'offer_id' => (int) $offer['id'],
                'source' => CoursePriceObservation::SOURCE_OFFER,
                'observed_on' => substr((string) $offer['starts_on'], 0, 10),
                'valid_until' => substr((string) $offer['ends_on'], 0, 10),
                'unit' => (string) $offer['unit'],
                'unit_price' => number_format((float) $offer['unit_price'], 4, '.', ''),
                'discounted' => 0,
                'content_quantity' => $offer['content_quantity'],
                'content_unit' => $offer['content_unit'],
                'unit_count' => $offer['unit_count'],
                'currency' => 'EUR',
                'recorded_at' => $now,
            ];
        }

        return $rows;
    }
}
