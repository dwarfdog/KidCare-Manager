<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Ticket Lidl (capture de l'application Lidl Plus ou ticket papier): colonnes
 * "Article / P.U. EUR / Qte / EUR", remise sur la ligne qui suit le produit.
 */
final class LidlReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'lidl';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/\blidl\b/i', $text) === 1 && preg_match('/P\.?\s?U\.?\s*EUR|Lidl Plus|lidl\.fr/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $start = ($this->indexOf($lines, '/^Article\b.*EUR/i') ?? -1) + 1;
        $end = $this->indexOf($lines, '/^(Nombre de lignes|[AÀ] payer)\b/iu', $start) ?? count($lines);

        $items = [];
        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<unit>' . self::M . ')\s+(?<qty>\d{1,3}(?:[.,]\d{1,3})?)\s+(?<total>' . self::M . ')(?:\s*[A-Z]{1,2}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $quantity = $this->money($m['qty']);
                $weighed = preg_match('/[.,]/', $m['qty']) === 1;
                $items[] = $this->product($this->label($m['label']), $quantity, $weighed ? CourseProduct::UNIT_KG : CourseProduct::UNIT_PIECE, $this->money($m['unit']), $this->money($m['total']));
                continue;
            }
            // Detail d'un produit au poids, sur la ligne qui suit son montant: "0,212 kg x 1,99 EUR/kg".
            if (preg_match('/^(?<weight>\d{1,3}[.,]\d{1,3})\s?kg\s?[x×*]\s?(?<unit>' . self::M . ')\s?(?:EUR|€)?\s?\/?\s?\w{0,4}$/iu', $line, $m) === 1) {
                $last = array_key_last($items);
                if ($last !== null && $items[$last]->kind === CourseReceiptLine::KIND_PRODUCT) {
                    $item = $items[$last];
                    $weight = $this->money($m['weight']);
                    $unitPrice = $this->money($m['unit']);
                    // Le detail imprime est garde tel quel; la ligne n'est sure que s'il redonne son montant, a un centime pres.
                    if ($weight > 0) {
                        $fits = abs(round($weight * $unitPrice, 2) - $item->lineTotal) < 0.02;
                        $items[$last] = new CourseParsedLine($item->rawLabel, $weight, CourseProduct::UNIT_KG, $unitPrice, $item->lineTotal, $fits ? CourseReceiptLine::CONFIDENCE_HIGH : CourseReceiptLine::CONFIDENCE_LOW, $item->discount, $item->kind, $item->barcode);
                    }
                }
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<total>' . self::M . ')(?:\s*[A-Z]{1,2}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $items[] = $this->piece($this->label($m['label']), $this->money($m['total']), CourseReceiptLine::CONFIDENCE_LOW);
                continue;
            }
            if (($unreadable = $this->unreadable($line)) !== null) {
                $items[] = $unreadable;
            }
        }

        $total = null;
        $payments = [];
        $change = 0.0;
        $stop = $this->indexOf($lines, '/^TVA\b/i', $end) ?? count($lines);
        for ($index = $end; $index < $stop; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^[AÀ] payer\s+(' . self::M . ')/iu', $line, $m) === 1) {
                $total = $this->money($m[1]);
            } elseif (preg_match('/^Rendu\s+-?\s?(' . self::M . ')/i', $line, $m) === 1) {
                $change += $this->money($m[1]);
            } elseif (preg_match('/^(?<label>Carte|CB|Esp[eè]ces|Titres?|Tickets?|Ch[eè]que|Bon|Avoir)(?<rest>[^\d]*)\s+(?<amount>' . self::M . ')$/iu', $line, $m) === 1) {
                $payments[] = $this->payment($m['label'] . $m['rest'], $this->money($m['amount']));
            }
        }

        $city = null;
        foreach (array_slice($lines, 0, 8) as $line) {
            if (preg_match('/^FR-\d{5}\s+(.+)$/i', $line, $m) === 1) {
                $city = $this->city($m[1]);
                break;
            }
        }

        return new CourseParsedReceipt($city !== null ? 'Lidl ' . $city : 'Lidl', $this->date($lines), $total, $items, $this->withChange($payments, $change), 'Lidl', 'FR', $this->name());
    }
}
