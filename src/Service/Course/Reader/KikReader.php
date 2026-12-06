<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Model\CourseParsedReceipt;

/**
 * Ticket KiK (Allemagne): numero d'article, libelle, puis "1x 9.99 9.99".
 */
final class KikReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'kik';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/\bKiK\b/', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $end = $this->indexOf($lines, '/^Summe\b/i') ?? count($lines);
        $items = [];
        $label = null;
        for ($index = 0; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?<qty>\d{1,3})\s?x\s*(?<unit>' . self::M . ')\s+(?<total>-?\s?' . self::M . ')$/i', $line, $m) === 1) {
                if ($label !== null) {
                    $items[] = $this->product($label, (float) $m['qty'], CourseProduct::UNIT_PIECE, $this->money($m['unit']), $this->money($m['total']));
                }
                $label = null;
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')$/u', $line, $m) === 1) {
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
                continue;
            }
            if (preg_match('/^[\d. ]{8,}$/', $line) === 1) {
                continue;
            }
            $label = $this->label($line);
        }

        $total = isset($lines[$end]) && preg_match('/(' . self::M . ')/', $lines[$end], $m) === 1 ? $this->money($m[1]) : null;
        $payments = [];
        for ($index = $end + 1, $stop = min(count($lines), $end + 5); $index < $stop; ++$index) {
            if (preg_match('/^(?<label>ec Karte|Karte|Bar|Barzahlung|Gutschein|Kartenzahlung)\s+(?<amount>' . self::M . ')$/i', $lines[$index], $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        $payments = $this->withChange($payments, $this->changeIn($lines, $end + 1, $end + 7));

        $city = $this->cityFromPostalLine($lines, 5);

        return new CourseParsedReceipt($city !== null ? 'KiK ' . $city : 'KiK', $this->date($lines), $total, $items, $payments, 'KiK', 'DE', $this->name());
    }
}
