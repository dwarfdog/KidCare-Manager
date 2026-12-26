<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedReceipt;

/**
 * Ticket dm-drogerie markt (Allemagne): "libelle  prix  code de TVA", quantite en tete de ligne
 * ("4x 5,75 libelle 23,00 1").
 */
final class DmReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'dm';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/dm-drogerie/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $end = $this->indexOf($lines, '/^SUMME\b/i') ?? count($lines);
        $start = 0;
        for ($index = 0; $index < $end; ++$index) {
            if (preg_match('/^(BELEG|BONNUMMER|KASSE|ORIGINALBELEG)|\d{2}\.\d{2}\.\d{4}\s+\d{2}:\d{2}|NACHERFASSUNG/i', $lines[$index]) === 1) {
                $start = $index + 1;
            }
        }

        $items = [];
        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?<qty>\d{1,3})\s?x\s+(?<unit>' . self::M . ')\s+(?<label>.+?)\s+(?<total>' . self::M . ')(?:[\s.,|\]\[\dIlAÀ]{0,5}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $items[] = $this->product($this->label($m['label']), (float) $m['qty'], CourseProduct::UNIT_PIECE, $this->money($m['unit']), $this->money($m['total']));
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<sign>-)?(?<total>' . self::M . ')(?:[\s.,|\]\[\dIlAÀ]{0,5}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                if (($m['sign'] ?? '') === '-') {
                    $this->discount($items, $this->money($m['total']), $this->label($m['label']));
                } else {
                    $items[] = $this->piece($this->label($m['label']), $this->money($m['total']));
                }
                continue;
            }
            // Un chiffre a disparu a la lecture ("1,4 1"): la ligne est gardee, a verifier.
            if (preg_match('/^(?<label>.+?)\s+(?<total>\d{1,3},\d)\s+\d$/u', $line, $m) === 1) {
                $items[] = $this->piece($this->label($m['label']), $this->money($m['total']), CourseReceiptLine::CONFIDENCE_LOW);
                continue;
            }
            if (($unreadable = $this->unreadable($line)) !== null) {
                $items[] = $unreadable;
            }
        }

        $total = isset($lines[$end]) ? $this->amountIn($lines[$end]) : null;
        $payments = [];
        for ($index = $end + 1, $stop = min(count($lines), $end + 5); $index < $stop; ++$index) {
            if (preg_match('/^(?<label>[\p{L} .-]{2,24}?)\s+EUR\s+-?\s?(?<amount>' . self::M . ')$/u', $lines[$index], $m) === 1 && preg_match('/^(MwSt|Summe|R[uü]ckgeld)/iu', $m['label']) !== 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        // « Rückgeld EUR -17,05 » est la monnaie rendue, pas un paiement de plus.
        $payments = $this->withChange($payments, $this->changeIn($lines, $end + 1, $end + 7));

        $city = $this->cityFromPostalLine($lines, 6);

        return new CourseParsedReceipt($city !== null ? 'dm ' . $city : 'dm', $this->date($lines), $total, $items, $payments, 'dm', 'DE', $this->name());
    }
}
