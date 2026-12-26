<?php

namespace App\Service\Course\Reader;

use App\Model\CourseParsedReceipt;

/** Ticket Stokomani: "DESCRIPTION  code-barres  prix  code de TVA". */
final class StokomaniReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'stokomani';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/stoko[mn]an/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $end = $this->indexOf($lines, '/^' . self::TOTAL_WORD . '\b/i') ?? count($lines);
        $items = [];
        for ($index = 0; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?<label>.+?)\s+(?<barcode>\d{13})\s+(?<total>' . self::M . ')(?:\s*\S{0,2}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $items[] = $this->piece($this->label($m['label']), $this->money($m['total']), null, $m['barcode']);
            } elseif (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')(?:\s*\S{0,2}|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
            }
        }

        $total = isset($lines[$end]) ? $this->amountIn($lines[$end]) : null;
        $payments = [];
        for ($index = $end + 1, $stop = min(count($lines), $end + 5); $index < $stop; ++$index) {
            if (preg_match('/^(?<label>Carte Bancaire|CB|Carte|Esp[eè]ces|Ch[eè]que|Bon|Avoir)[^\d]*\s+(?<amount>' . self::M . ')$/iu', $lines[$index], $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        $payments = $this->withChange($payments, $this->changeIn($lines, $end + 1, $end + 7));

        $city = $this->cityFromPostalLine($lines, 6);

        return new CourseParsedReceipt($city !== null ? 'Stokomani ' . $city : 'Stokomani', $this->date($lines), $total, $items, $payments, 'Stokomani', 'FR', $this->name());
    }
}
