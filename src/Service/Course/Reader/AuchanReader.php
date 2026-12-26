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
    /**
     * Fin des articles: les remises, la ligne « Total » (son montant ou son mot peuvent etre mal lus, mais aucun libelle ne la
     * suit), puis, si elle n'a pas ete lue, le tableau de TVA, un paiement ou le compte de fidelite.
     */
    private const END = '/^(?:TOTAL REMISES|' . self::TOTAL_WORD . '\b(?:\s+' . self::M . '|(?!.*\p{L}{3}))|TVA\s?%|.*\bNet\s+Brut\b|Re[çcg][uü]\s.*' . self::M . '$|VO[TI]RE COMPTE\b)/iu';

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
        $end = $this->indexOf($lines, self::END, $start) ?? count($lines);

        $items = [];
        $inDiscounts = false;
        // Lignes du bloc des remises avec leur quantite et leur prix, sans remise lue: rang => ecart avec le montant.
        $gaps = [];
        $printed = 0.0;
        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/Articles? avec Remise/i', $line) === 1) {
                $inDiscounts = true;
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<qty>\d{1,3})\s?[*x#]\s?(?<unit>' . self::M . ')\s+(?<paid>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $unit = $this->money($m['unit']);
                $paid = $this->money($m['paid']);
                $quantity = $this->pieces((float) $m['qty'], $unit, $paid);
                $items[] = $this->product($this->label($m['label']), $quantity, CourseProduct::UNIT_PIECE, $unit, $paid);
                $missing = round(round($quantity * $unit, 2) - $paid, 2);
                if ($inDiscounts) {
                    // Le montant est ici le prix paye: l'ecart n'est une remise que si le ticket l'imprime.
                    $last = array_key_last($items);
                    $gaps[$last] = $missing;
                    $items[$last] = $missing >= 0.005 ? $this->unsure($items[$last]) : $items[$last];
                }
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')(?:[\s|]*|' . self::VAT_CODE . ')$/u', $line, $m) === 1) {
                $amount = $this->money($m['amount']);
                $last = array_key_last($items);
                if (!$inDiscounts) {
                    $this->discount($items, $amount, $this->label($m['label']));
                } elseif ($last !== null && isset($gaps[$last])) {
                    $items[$last] = $this->discounted($items[$last], $amount, abs($gaps[$last] - $amount) < 0.005);
                    $printed += $amount;
                    unset($gaps[$last]);
                } elseif ($last !== null && $items[$last]->discount < 0.005) {
                    $printed += $amount;
                    // Bloc des remises: le montant lu au-dessus est le prix paye, remise deja deduite.
                    // Quand le detail "1*5,99" de cette ligne n'a pas pu etre lu, le prix normal se
                    // retrouve en ajoutant la remise au prix paye.
                    $item = $items[$last];
                    $normal = round($item->lineTotal + $amount, 2);
                    $items[$last] = $this->product($item->rawLabel, $item->quantity, $item->unit, $item->quantity > 0 ? round($normal / $item->quantity, 4) : $normal, $normal, CourseReceiptLine::CONFIDENCE_MEDIUM, $amount);
                }
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<total>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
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

        // Le total des remises, imprime sous le bloc, explique la seule ligne dont la remise n'a pas ete lue.
        $unexplained = array_filter($gaps, static fn (float $gap): bool => $gap >= 0.005);
        $rank = array_key_first($unexplained);
        if (count($unexplained) === 1 && preg_match('/^TOTAL REMISES\s+-\s?(' . self::M . ')/i', $lines[$end] ?? '', $m) === 1 && abs($unexplained[$rank] - ($this->money($m[1]) - $printed)) < 0.005) {
            $items[$rank] = $this->discounted($items[$rank], $unexplained[$rank], true);
        }

        $total = null;
        $payments = [];
        $change = 0.0;
        for ($index = $end, $count = count($lines); $index < $count; ++$index) {
            $line = $lines[$index];
            if ($total === null && preg_match('/^' . self::TOTAL_WORD . '\s+(' . self::M . ')/i', $line, $m) === 1) {
                $total = $this->money($m[1]);
            } elseif (preg_match('/^Re[çcg][uü]\s+(?<label>.+?)\s+(?<amount>' . self::M . ')$/iu', $line, $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            } elseif (preg_match('/^Rendu\s+.*?(' . self::M . ')$/i', $line, $m) === 1) {
                $change += $this->money($m[1]);
            }
        }

        return new CourseParsedReceipt('Auchan', $this->writtenDate($lines) ?? $this->date($lines), $total, $items, $this->withChange($payments, $change), 'Auchan', 'FR', $this->name());
    }

    private function unsure(CourseParsedLine $item): CourseParsedLine
    {
        return $this->product($item->rawLabel, $item->quantity, $item->unit, $item->unitPrice, $item->lineTotal, CourseReceiptLine::CONFIDENCE_MEDIUM);
    }

    /** L'article dont le montant lu est le prix paye, avec sa remise imprimee; sure quand le prix normal en decoule. */
    private function discounted(CourseParsedLine $item, float $discount, bool $sure): CourseParsedLine
    {
        return $this->product($item->rawLabel, $item->quantity, $item->unit, $item->unitPrice, round($item->lineTotal + $discount, 2), $sure ? CourseReceiptLine::CONFIDENCE_HIGH : CourseReceiptLine::CONFIDENCE_MEDIUM, $discount);
    }
}
