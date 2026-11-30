<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Ticket papier Auchan (magasin): "*LIBELLE..  prix", puis un bloc "Articles avec Remise" ou chaque
 * produit est suivi de sa remise, puis "Total" et les lignes "Recu <moyen> <montant>".
 */
final class AuchanReader extends AbstractReceiptReader
{
    public function name(): string
    {
        return 'auchan';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/auchan/i', $text) === 1
            && preg_match('/drive/i', $text) !== 1
            && preg_match('/h[oô]te\(?sse|accueilli|waaoh|Re[çc]u\s+CARTE/iu', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $start = ($this->indexOf($lines, '/H[oô6]te\s?\(?s?se/iu') ?? $this->indexOf($lines, '/Caisse\s*:/i') ?? -1) + 1;
        $end = $this->indexOf($lines, '/^(TOTAL REMISES|Total\s+' . self::M . ')/i', $start) ?? count($lines);

        $items = [];
        $inDiscounts = false;
        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/Articles? avec Remise/i', $line) === 1) {
                $inDiscounts = true;
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<qty>\d{1,3})\s?[*x#]\s?(?<unit>' . self::M . ')\s+(?<paid>' . self::M . ')$/u', $line, $m) === 1) {
                $quantity = (float) $m['qty'];
                $unit = $this->money($m['unit']);
                $paid = $this->money($m['paid']);
                $normal = round($quantity * $unit, 2);
                $items[] = $this->product($this->label($m['label']), $quantity, CourseProduct::UNIT_PIECE, $unit, max($normal, $paid), null, max(0.0, $normal - $paid));
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')[\s|]*$/u', $line, $m) === 1) {
                $amount = $this->money($m['amount']);
                $last = array_key_last($items);
                if (!$inDiscounts) {
                    $this->discount($items, $amount, $this->label($m['label']));
                } elseif ($last !== null && $items[$last]->discount < 0.005) {
                    // Bloc des remises: le montant lu au-dessus est le prix paye, remise deja deduite.
                    // Quand le detail "1*5,99" de cette ligne n'a pas pu etre lu, le prix normal se
                    // retrouve en ajoutant la remise au prix paye.
                    $item = $items[$last];
                    $normal = round($item->lineTotal + $amount, 2);
                    $items[$last] = $this->product($item->rawLabel, $item->quantity, $item->unit, $item->quantity > 0 ? round($normal / $item->quantity, 4) : $normal, $normal, CourseReceiptLine::CONFIDENCE_MEDIUM, $amount);
                }
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<total>' . self::M . ')$/u', $line, $m) === 1) {
                $label = $m['label'];
                $total = $this->money($m['total']);
                $quantity = 1.0;
                // Quantite ecrite avant le montant mais mal lue ("2x] ,66 3,32", "145,99 4,99").
                if (preg_match('/^(?<label>.+?\.\.?)\s+(?<detail>\S*\d\S*(?:\s+[^\s\p{L}]+)?)$/u', $label, $d) === 1) {
                    $label = $d['label'];
                    if (preg_match('/^(\d{1,2})\s?[x*#]/', $d['detail'], $q) === 1 && (int) $q[1] > 0) {
                        $quantity = (float) $q[1];
                    }
                }
                $label = $this->label($label);
                if ($label !== '' && preg_match('/\p{L}{2}/u', $label) === 1) {
                    $items[] = $this->product($label, $quantity, CourseProduct::UNIT_PIECE, round($total / $quantity, 4), $total, CourseReceiptLine::CONFIDENCE_MEDIUM);
                }
            }
        }

        $total = null;
        $payments = [];
        $change = 0.0;
        for ($index = $end, $count = count($lines); $index < $count; ++$index) {
            $line = $lines[$index];
            if ($total === null && preg_match('/^Total\s+(' . self::M . ')/i', $line, $m) === 1) {
                $total = $this->money($m[1]);
            } elseif (preg_match('/^Re[çcg][uü]\s+(?<label>.+?)\s+(?<amount>' . self::M . ')$/iu', $line, $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            } elseif (preg_match('/^Rendu\s+.*?(' . self::M . ')$/i', $line, $m) === 1) {
                $change += $this->money($m[1]);
            }
        }

        return new CourseParsedReceipt('Auchan', $this->writtenDate($lines) ?? $this->date($lines), $total, $items, $this->withChange($payments, $change), 'Auchan', 'FR', $this->name());
    }
}
