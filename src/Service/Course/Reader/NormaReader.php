<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Ticket Norma: "libelle  prix  code de TVA", detail du poids ou de la quantite sur la ligne qui precede l'article
 * ("0.720 kg * 0,95 EUR/Kg"), remise sur la ligne qui le suit.
 */
final class NormaReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'norma';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/\bnorma\b/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $start = ($this->indexOf($lines, '/Horaires|Lu\s*-\s*Sa/i') ?? -1) + 1;
        $start = max($start, ($this->indexOf($lines, '/Lu\s*-\s*Sa/i') ?? -1) + 1);
        $end = $this->indexOf($lines, '/^S\s?\/?\s?Total\b/i', $start) ?? count($lines);

        $items = [];
        $detail = null;
        for ($index = $start; $index < $end; ++$index) {
            // Deux-points parasites de la lecture optique dans les montants ("5:, 10: 1").
            $line = preg_replace('/(?<=[\d,.])\s?[:;]+|[:;]+(?=[\d,.])/', '', $lines[$index]) ?? $lines[$index];
            if (preg_match('/^(?<qty>\d{1,3}(?:[.,]\d{1,3})?)\s*(?<unit>kg|g|l|Qte)\s*[*x]\s*(?<price>' . self::M . ')\s*EUR/iu', $line, $m) === 1) {
                $detail = ['quantity' => $this->money($m['qty']), 'unit' => strtolower($m['unit']) === 'qte' ? CourseProduct::UNIT_PIECE : strtolower($m['unit']), 'price' => $this->money($m['price'])];
                continue;
            }
            if (preg_match('/Remise.*?-\s?(?<amount>' . self::M . ')(?:\s*[12Il|]?|' . self::VAT_CODE . ')\s*$/iu', $line, $m) === 1) {
                $this->discount($items, $this->money($m['amount']));
                continue;
            }
            // Le code de TVA est souvent colle au montant par la lecture optique ("1,291" = 1,29 puis 1).
            if (preg_match('/^(?<label>.+?)\s+(?<total>\d{1,3}\s?[.,]\s?\d{2})(?:[\s,.]*[12Il|]?|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $total = $this->money($m['total']);
                $label = $this->label($m['label']);
                // Un montant imprime ne commence jamais par un zero suivi d'un chiffre: lecture douteuse.
                $doubtful = preg_match('/^0\d/', $m['total']) === 1;
                if ($detail !== null && CourseParsedLine::multiplies($detail['quantity'], $detail['unit'], $detail['price'], $total)) {
                    $items[] = $this->product($label, $detail['quantity'], $detail['unit'], $detail['price'], $total, CourseReceiptLine::CONFIDENCE_HIGH);
                } elseif ($detail !== null && $detail['quantity'] > 0) {
                    // Le detail imprime ne redonne pas le montant: il est garde tel quel, a verifier.
                    $items[] = $this->product($label, $detail['quantity'], $detail['unit'], $detail['price'], $total, CourseReceiptLine::CONFIDENCE_LOW);
                } else {
                    $items[] = $this->piece($label, $total, $detail !== null || $doubtful ? CourseReceiptLine::CONFIDENCE_LOW : null);
                }
                $detail = null;
                continue;
            }
            if (($unreadable = $this->unreadable($line)) !== null) {
                $items[] = $unreadable;
                $detail = null;
            }
        }

        $total = null;
        $payments = [];
        for ($index = $end, $count = count($lines); $index < $count; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^S\s?\/?\s?Total\s+EURO?\s+(' . self::M . ')/i', $line, $m) === 1) {
                $total = $this->money($m[1]);
            } elseif (preg_match('/^(?<label>CB|Carte|Esp[eè]ces|Ch[eè]que|Titres?|TR|Bon|Avoir)\s+EURO?\s+(?<amount>' . self::M . ')/iu', $line, $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
                break;
            } elseif (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')$/u', $line, $m) === 1) {
                $this->namedDiscount($items, $this->label($m['label']), $this->money($m['amount']));
            }
        }

        $payments = $this->withChange($payments, $this->changeIn($lines, $end, count($lines)));

        $city = $this->cityFromPostalLine($lines, 6);

        return new CourseParsedReceipt($city !== null ? 'Norma ' . $city : 'Norma', $this->date($lines), $total, $items, $payments, 'Norma', 'FR', $this->name());
    }

}
