<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Ticket papier Super U / Hyper U / U Express.
 *
 * Chaque article tient sur deux ou trois lignes:
 *  - "LIBELLE  1,36 € 11" (le "11" est un code de TVA), puis "1 x 1,36 EUR";
 *  - ou "LIBELLE  7,72 € 11", "Pesee manuelle", "0,596 kg x 12,95 €/kg".
 * Les titres de rayon ("BISCUITS SUCRES") sont des lignes sans montant, ignorees. Quand le prix de
 * droite n'a pas pu etre lu, celui de la ligne "1 x 1,36 EUR" le remplace.
 */
final class SuperUReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'super_u';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/CARTE\s+U\b|magasins?\s?[.,]?\s+U\s+participant|\b(SUPER|HYPER)\s?U\b|U\s+EXPRESS|magasins-u/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $start = ($this->indexOf($lines, '/VENTE/') ?? -1) + 1;
        $end = $this->indexOf($lines, '/(Nombre de lignes|No[mn]bre de l|TOTAL\s*\[|SOUS-TOTAL)/i', $start) ?? count($lines);

        $items = [];
        /** @var array{label:string, price:?float}|null $pending article en attente de sa ligne de quantite */
        $pending = null;
        $weighing = false;
        $flush = function () use (&$items, &$pending): void {
            // Un libelle sans prix et sans ligne de quantite est un titre de rayon: il est oublie.
            if ($pending !== null && $pending['price'] !== null) {
                $items[] = $this->piece($pending['label'], $pending['price'], CourseReceiptLine::CONFIDENCE_LOW);
            }
            $pending = null;
        };

        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/pes[ée]e/iu', $line) === 1) {
                $weighing = true;
                continue;
            }
            if ($pending !== null && preg_match('/(?<qty>\d{1,2}\s?[.,]\s?\d{1,3})\s*kg\s*x\s*(?<price>\d{1,3}\s?[.,]\s?\d{1,2})/iu', $line, $m) === 1) {
                $quantity = $this->money($m['qty']);
                $price = $this->money($m['price']);
                $total = $pending['price'] ?? round($quantity * $price, 2);
                // Un montant illisible, calcule d'apres le poids, est a verifier.
                $items[] = $this->product($pending['label'], $quantity, CourseProduct::UNIT_KG, $price, $total, $pending['price'] === null ? CourseReceiptLine::CONFIDENCE_MEDIUM : null);
                $pending = null;
                $weighing = false;
                continue;
            }
            if ($pending !== null && !$weighing && preg_match('/^(?<prefix>.{0,8}?)\s*(?<unit>\d{1,3}\s?[.,]\s?\d{1,2})\s*EUR$/iu', $line, $m) === 1) {
                $quantity = preg_match('/(\d{1,2})\s*[xX%]/', $m['prefix'], $q) === 1 && (int) $q[1] > 0 ? (float) $q[1] : 1.0;
                $unit = $this->money($m['unit']);
                $computed = round($quantity * $unit, 2);
                $price = $pending['price'];
                if ($price === null) {
                    // Un seul chiffre apres la virgule: un chiffre a disparu a la lecture, montant a verifier.
                    $precise = preg_match('/[.,]\s?\d{2}$/', trim($m['unit'])) === 1;
                    $items[] = $this->product($pending['label'], $quantity, CourseProduct::UNIT_PIECE, $unit, $computed, $precise ? CourseReceiptLine::CONFIDENCE_MEDIUM : CourseReceiptLine::CONFIDENCE_LOW);
                } elseif (CourseParsedLine::multiplies($quantity, CourseProduct::UNIT_PIECE, $unit, $price)) {
                    $items[] = $this->product($pending['label'], $quantity, CourseProduct::UNIT_PIECE, $unit, $price, CourseReceiptLine::CONFIDENCE_HIGH);
                } else {
                    // La quantite et le prix lus ne redonnent pas le montant de droite: tout est garde tel quel, a verifier.
                    $items[] = $this->product($pending['label'], $quantity, CourseProduct::UNIT_PIECE, $unit, $price, CourseReceiptLine::CONFIDENCE_LOW);
                }
                $pending = null;
                continue;
            }
            if (preg_match('/^(?<label>.{2,80}?)\s+-\s?(?<amount>' . self::M . ')\s*€?(?:\s*[\dIl|]{0,3}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $flush();
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
                continue;
            }
            if (preg_match('/^(?<label>.{2,80}?)\s+(?<price>\d{1,3}\s?[.,]\s?\d{2})\s*[€&e6]?(?:\s*[\dIlNM|H!\]\[]{0,3}|' . self::VAT_CODE . ')$/u', $line, $m) === 1 && preg_match('/\p{L}{3}/u', $m['label']) === 1) {
                $flush();
                $pending = ['label' => $this->label($m['label']), 'price' => $this->money($m['price'])];
                $weighing = false;
                continue;
            }
            if (preg_match('/\p{L}{3}/u', $line) === 1) {
                $flush();
                // Reste d'un prix illisible en fin de libelle ("... 100G 31€ 1"): retire du libelle.
                $pending = ['label' => $this->label(preg_replace('/\s+\S*[€&]\s*\S{0,3}$/u', '', $line) ?? $line), 'price' => null];
                $weighing = false;
            }
        }
        $flush();

        $total = null;
        $payments = [];
        for ($index = $end, $stop = min(count($lines), $end + 14); $index < $stop; ++$index) {
            $line = $lines[$index];
            if ($total === null && preg_match('/TOTAL\s*\[?\s?\d*\s?\]?\s*Articles?\s+(' . self::M . ')/i', $line, $m) === 1) {
                $total = $this->money($m[1]);
            } elseif (preg_match('/(?:^|\s)(?<label>CB|Carte bancaire|Esp[eè]ces|Ch[eè]que|Titres?[ -]restaurant|Bon de r[ée]duction|Bon d\'achat|Avoir)\s+(?<amount>' . self::M . ')\s*€?$/iu', $line, $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        $payments = $this->withChange($payments, $this->changeIn($lines, $end, $end + 16));

        $city = $this->cityFromPostalLine($lines, 8);

        return new CourseParsedReceipt($city !== null ? 'Super U ' . $city : 'Super U', $this->date($lines), $total, $items, $payments, 'Super U', 'FR', $this->name());
    }
}
