<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Model\CourseParsedReceipt;

/** Ticket Action: "numero d'article  prix  quantite  code de TVA  montant", puis le libelle sur une ou deux lignes. */
final class ActionReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'action';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/Action France|action\.(f|com)/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $end = $this->indexOf($lines, '/^' . self::TOTAL_WORD . '\s+T[TI][CI]\b/i') ?? count($lines);
        $head = '/^(?<code>\d{5,9})\s+(?<unit>' . self::M . ')\s+(?<qty>\d{1,3})\s+\d\s+(?<total>-?' . self::M . ')' . self::VAT_CODE . '$/u';

        $items = [];
        $current = null;
        $flush = function () use (&$items, &$current): void {
            if ($current !== null) {
                $label = $this->label($current['label']);
                $items[] = $this->product($label !== '' ? $label : 'Article ' . $current['code'], $current['qty'], CourseProduct::UNIT_PIECE, $current['unit'], $current['total']);
            }
            $current = null;
        };
        for ($index = 0; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match($head, $line, $m) === 1) {
                $flush();
                $current = ['code' => $m['code'], 'unit' => $this->money($m['unit']), 'qty' => (float) $m['qty'], 'total' => $this->money($m['total']), 'label' => ''];
                continue;
            }
            if ($current === null) {
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $flush();
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
                continue;
            }
            $current['label'] = trim($current['label'] . ' ' . $line);
        }
        $flush();

        $total = isset($lines[$end]) ? $this->amountIn($lines[$end]) : null;
        $payments = [];
        for ($index = $end + 1, $stop = min(count($lines), $end + 6); $index < $stop; ++$index) {
            if (preg_match('/^(?<label>Carte|CB|Esp[eè]ces|Ch[eè]que|Bon|Avoir)[^\d]*\s+(?<amount>' . self::M . ')$/iu', $lines[$index], $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        $payments = $this->withChange($payments, $this->changeIn($lines, $end + 1, $end + 8));

        $place = '';
        foreach (array_slice($lines, 0, 5) as $line) {
            if (preg_match('/^\d+\/\d+\s+(\p{L}.+)$/u', $line, $m) === 1) {
                $place = ' ' . trim($m[1]);
                break;
            }
        }

        return new CourseParsedReceipt('Action' . $place, $this->date($lines), $total, $items, $payments, 'Action', 'FR', $this->name());
    }
}
