<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedReceipt;

/**
 * Ticket papier Auchan Drive.
 *
 * Deux presentations existent:
 *  - recente: "LIBELLE  quantite  prix unitaire  montant", remises nommees apres "Sous-Total", puis
 *    "TOTAL n PRODUITS" et "Paiement <moyen> <montant>";
 *  - ancienne: "LIBELLE  montant", quantite sur la ligne qui suit ("2 a 32,99"), puis "TOTAL".
 * Une meme bande peut porter deux tickets a la suite (deux commandes retirees ensemble, chacune avec
 * son paiement): readAll() rend un ticket par bloc "Caisse : ... Ticket : n".
 */
final class AuchanDriveTicketReader extends AbstractReceiptReader implements CourseMultiReceiptReaderInterface
{
    private const TICKET_HEAD = '/^Caisse\s*:.*Ticke[tr]/i';

    public function name(): string
    {
        return 'auchan_drive_ticket';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/auchan\s?d+\s?r\s?ive/i', $text) === 1 && preg_match('/Votre facture/i', $text) !== 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        return $this->readAll($lines)[0];
    }

    public function readAll(array $lines): array
    {
        $heads = [];
        foreach ($lines as $index => $line) {
            if (preg_match(self::TICKET_HEAD, $line) === 1) {
                $heads[] = $index;
            }
        }
        if ($heads === []) {
            return [$this->readOldLayout($lines)];
        }

        // Un bloc par ticket: il commence deux lignes avant "Caisse : ... Ticket" (l'heure et la date,
        // puis "Site") et s'arrete ou le suivant commence.
        $store = $this->storeName($lines);
        $receipts = [];
        foreach ($heads as $position => $head) {
            $from = $position === 0 ? 0 : max($heads[$position - 1] + 1, $head - 2);
            $to = isset($heads[$position + 1]) ? max($head + 1, $heads[$position + 1] - 2) : count($lines);
            $receipts[] = $this->readBlock(array_slice($lines, $from, $to - $from), $head - $from, $store);
        }

        return $receipts;
    }

    /**
     * @param string[] $scope lignes du bloc d'un ticket
     */
    private function readBlock(array $scope, int $head, string $store): CourseParsedReceipt
    {
        $start = $head + 1;
        $end = $this->indexOf($scope, '/^.{0,2}OTA[L1IT]\b.*PRODUIT/i', $start) ?? count($scope);
        $items = [];
        $afterSubtotal = false;
        for ($index = $start; $index < $end; ++$index) {
            $line = $scope[$index];
            if (preg_match('/^Sous-?\s?' . self::TOTAL_WORD . '\b/i', $line) === 1) {
                $afterSubtotal = true;
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+[-=–—~]\s?(?<amount>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $this->namedDiscount($items, $this->label($m['label']), $this->money($m['amount']));
                continue;
            }
            if ($afterSubtotal) {
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<qty>\d{1,3})\s+(?<unit>\S+)\s+(?<total>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $quantity = (float) $m['qty'];
                $total = $this->money($m['total']);
                if ($total >= 0.005 && $quantity > 0) {
                    // Un prix a l'unite illisible est calcule: la ligne est alors a verifier.
                    $readable = preg_match('/^' . self::M . '$/', $m['unit']) === 1;
                    $unit = $readable ? $this->money($m['unit']) : round($total / $quantity, 4);
                    $items[] = $this->product($this->label($m['label']), $quantity, CourseProduct::UNIT_PIECE, $unit, $total, $readable ? null : CourseReceiptLine::CONFIDENCE_MEDIUM);
                }
                continue;
            }
            // Quantite illisible (« ê », « Î »): le prix a l'unite et le montant la donnent quand ils tombent juste.
            if (preg_match('/^(?<label>.+?)\s+[^\s\d]{1,2}\s+(?<unit>' . self::M . ')\s+(?<total>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $unit = $this->money($m['unit']);
                $total = $this->money($m['total']);
                $quantity = $unit >= 0.005 ? round($total / $unit) : 0.0;
                if ($quantity >= 1 && abs(round($quantity * $unit, 2) - $total) < 0.005) {
                    $items[] = $this->product($this->label($m['label']), $quantity, CourseProduct::UNIT_PIECE, $unit, $total, CourseReceiptLine::CONFIDENCE_MEDIUM);
                }
            }
        }

        $total = isset($scope[$end]) && preg_match('/(' . self::THOUSANDS . '|' . self::M . ')\s*€?$/u', $scope[$end], $m) === 1 ? $this->money($m[1]) : null;

        return new CourseParsedReceipt($store, $this->date(array_slice($scope, max(0, $head - 3))), $total, $items, $this->payments($scope, $end + 1), 'Auchan Drive', 'FR', $this->name());
    }

    /**
     * @param string[] $lines
     */
    private function readOldLayout(array $lines): CourseParsedReceipt
    {
        $start = ($this->indexOf($lines, '/^Euro$/i') ?? $this->indexOf($lines, '/auchan\s?[.,]\s?f/i') ?? 2) + 1;
        $end = $this->indexOf($lines, '/^' . self::TOTAL_WORD . '\b/i', $start) ?? count($lines);

        $items = [];
        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^(?<qty>\d{1,3})\s?[àaâ@x]\s?(?<unit>' . self::M . ')$/iu', $line, $m) === 1) {
                $last = array_key_last($items);
                if ($last !== null) {
                    $item = $items[$last];
                    $items[$last] = $this->product($item->rawLabel, (float) $m['qty'], CourseProduct::UNIT_PIECE, $this->money($m['unit']), $item->lineTotal);
                }
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+-\s?(?<amount>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $this->discount($items, $this->money($m['amount']), $this->label($m['label']));
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<total>' . self::M . ')' . self::VAT_CODE . '$/u', $line, $m) === 1) {
                $total = $this->money($m['total']);
                $label = $this->label($m['label']);
                if ($total >= 0.005 && preg_match('/\p{L}{2}/u', $label) === 1) {
                    $items[] = $this->piece($label, $total, CourseReceiptLine::CONFIDENCE_MEDIUM);
                }
            }
        }

        $total = isset($lines[$end]) ? $this->amountIn($lines[$end]) : null;
        $date = null;
        $orderLine = $this->indexOf($lines, '/Co[mn]+a[nñ]de\s*:/iu');
        if ($orderLine !== null) {
            $date = $this->date([$lines[$orderLine]]);
        }

        return new CourseParsedReceipt($this->storeName($lines), $date ?? $this->date($lines), $total, $items, $this->payments($lines, $end + 1), 'Auchan Drive', 'FR', $this->name());
    }

    /**
     * @param string[] $lines
     * @return \App\Model\CourseParsedPayment[]
     */
    private function payments(array $lines, int $from): array
    {
        $payments = [];
        for ($index = $from, $count = count($lines); $index < $count; ++$index) {
            if (preg_match('/^.{0,3}a[iï]ement\s+(?<label>.+?)\s+(?<amount>' . self::M . ')\b/iu', $lines[$index], $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            }
        }

        return $payments;
    }

    /**
     * @param string[] $lines
     */
    private function storeName(array $lines): string
    {
        foreach (array_slice($lines, 0, 3) as $line) {
            $place = trim(preg_replace('/auch\p{L}{1,4}?\s?d+\s?r\s?ive/iu', '', $line) ?? '');
            if (preg_match('/^\p{L}[\p{L} -]{3,30}$/u', $place) === 1) {
                // Seules des lettres isolees (« S A I N T », lecture optique d'un titre espace) sont recollees:
                // « Saint Exemple » garde ses deux mots.
                $spaced = preg_match('/^(?:\p{L} ){3,}\p{L}$/u', $place) === 1;

                return 'Auchan Drive ' . $this->city($spaced ? str_replace(' ', '', $place) : $place);
            }
        }

        return 'Auchan Drive';
    }
}
