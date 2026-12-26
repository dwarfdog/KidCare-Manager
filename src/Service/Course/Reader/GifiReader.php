<?php

namespace App\Service\Course\Reader;

use App\Model\CourseParsedReceipt;

/**
 * Ticket Gifi: "LIBELLE 6.99E", puis "code interne / code-barres".
 *
 * L'eco-participation ("DEEE") est ajoutee au prix du produit qui la precede: c'est le prix affiche en rayon.
 */
final class GifiReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'gifi';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/\bGIFI\b/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $end = $this->indexOf($lines, '/^=?\s?' . self::TOTAL_WORD . '/i') ?? count($lines);
        $items = [];
        for ($index = 0; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?<label>.+?)\s+(?<sign>-)?(?<total>' . self::M . ')\s?[E€]' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $label = $this->label($m['label']);
                $amount = $this->money($m['total']);
                $last = array_key_last($items);
                if (($m['sign'] ?? '') === '-') {
                    $this->discount($items, $amount, $label);
                } elseif ($last !== null && preg_match('/^(DEEE|ECO)/i', $label) === 1) {
                    $item = $items[$last];
                    $total = round($item->lineTotal + $amount, 2);
                    $items[$last] = $this->product($item->rawLabel, $item->quantity, $item->unit, $item->quantity > 0 ? round($total / $item->quantity, 4) : $total, $total, $item->confidence, $item->discount, $item->barcode);
                } else {
                    $items[] = $this->piece($label, $amount);
                }
                continue;
            }
            if (preg_match('/^\d{8,13}\s*\/\s*(?<barcode>\d{13})$/', $line, $m) === 1) {
                $last = array_key_last($items);
                if ($last !== null && $items[$last]->barcode === null && !str_starts_with($m['barcode'], '399')) {
                    $item = $items[$last];
                    $items[$last] = $this->product($item->rawLabel, $item->quantity, $item->unit, $item->unitPrice, $item->lineTotal, $item->confidence, $item->discount, $m['barcode']);
                }
            }
        }

        $total = isset($lines[$end]) && preg_match('/(' . self::THOUSANDS . '|' . self::M . ')\s?[E€]?$/u', $lines[$end], $m) === 1 ? $this->money($m[1]) : null;
        $payments = [];
        for ($index = $end + 1, $stop = min(count($lines), $end + 5); $index < $stop; ++$index) {
            if (preg_match('/^(?<label>CB|Carte|Esp[eè]ces|Ch[eè]que|Bon|Avoir)[^\d]*\s+(?<amount>' . self::M . ')\s?[E€]?$/iu', $lines[$index], $m) === 1) {
                // Le libelle est la ligne sans son montant. (Retirer les lettres « E » des deux bouts changerait
                // « ESPECES » en « SPECES » et « CARTE » en « CART »: le moyen de paiement ne serait pas reconnu.)
                $payments[] = $this->payment(trim(preg_replace('/\s*' . self::M . '\s?[E€]?$/u', '', $lines[$index]) ?? $m['label']), $this->money($m['amount']));
            }
        }

        $payments = $this->withChange($payments, $this->changeIn($lines, $end + 1, $end + 7));

        $city = $this->cityFromPostalLine($lines, 6);

        return new CourseParsedReceipt($city !== null ? 'Gifi ' . $city : 'Gifi', $this->date($lines), $total, $items, $payments, 'Gifi', 'FR', $this->name());
    }
}
