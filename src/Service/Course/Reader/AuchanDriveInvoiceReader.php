<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Facture Auchan Drive (PDF telecharge): une ligne par article avec son code-barres, le prix hors
 * taxes, la remise unitaire, la quantite et le montant toutes taxes. Le libelle peut tenir sur
 * plusieurs lignes.
 */
final class AuchanDriveInvoiceReader extends AbstractReceiptReader
{
    private const N = '\d{1,4},\d{2}';

    public function name(): string
    {
        return 'auchan_drive_invoice';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/Votre facture/i', $text) === 1 && preg_match('/Waaoh|auchan/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $tail = '/(?<unit>' . self::N . ')\s+(?:(?<discount>' . self::N . ')\s+)?(?<qty>\d{1,3})\s+(?<net>' . self::N . ')\s+(?<vat>' . self::N . ')\s+(?:(?<pot>' . self::N . ')\s+)?(?<total>' . self::N . ')$/';

        $items = [];
        $barcode = null;
        $label = '';
        foreach ($lines as $line) {
            if (preg_match('/^(?<barcode>\d{13})\s?(?<rest>.*)$/', $line, $m) === 1) {
                $barcode = $m['barcode'];
                $label = '';
                $line = $m['rest'];
            } elseif ($barcode === null) {
                continue;
            }
            if (preg_match($tail, $line, $m, PREG_OFFSET_CAPTURE) !== 1) {
                $label = trim($label . ' ' . $line);
                // Un libelle qui s'etire sur plus de quatre lignes n'en est pas un: bloc abandonne.
                if (mb_strlen($label) > 240) {
                    $barcode = null;
                }
                continue;
            }
            $label = $this->label(trim($label . ' ' . substr($line, 0, (int) $m[0][1])));
            $quantity = (float) $m['qty'][0];
            $paid = $this->money($m['total'][0]);
            $unitDiscount = ($m['discount'][0] ?? '') !== '' ? $this->money($m['discount'][0]) : 0.0;
            $normal = $paid;
            if ($unitDiscount > 0) {
                $normal = round($this->money($m['unit'][0]) * $quantity * (1 + $this->money($m['vat'][0]) / 100), 2);
            }
            if ($paid >= 0.005 && $quantity > 0 && $label !== '') {
                $items[] = $this->product($label, $quantity, CourseProduct::UNIT_PIECE, round($normal / $quantity, 4), $normal, CourseReceiptLine::CONFIDENCE_HIGH, max(0.0, $normal - $paid), $barcode);
            }
            $barcode = null;
            $label = '';
        }

        $total = null;
        $payments = [];
        $inPayments = false;
        foreach ($lines as $line) {
            if (preg_match('/^Total [àa] payer.*?(' . self::N . ')$/iu', $line, $m) === 1) {
                $total = $this->money($m[1]);
            } elseif (preg_match('/^Mode de paiement/i', $line) === 1) {
                $inPayments = true;
            } elseif ($inPayments && preg_match('/^(?<label>\p{Lu}[\p{L} \'.-]{2,40}?)\s+(?<amount>' . self::N . ')$/u', $line, $m) === 1 && preg_match('/^Total/i', $line) !== 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            } elseif ($inPayments && preg_match('/^Total/i', $line) === 1) {
                $inPayments = false;
            }
        }
        if ($total === null) {
            foreach ($lines as $line) {
                if (preg_match('/^Total Facture TTC.*?(' . self::N . ')$/iu', $line, $m) === 1) {
                    $total = $this->money($m[1]);
                }
            }
        }

        $date = null;
        $orderLine = $this->indexOf($lines, '/Date de commande/i');
        if ($orderLine !== null) {
            $date = $this->date(array_slice($lines, $orderLine, 3));
        }

        $store = 'Auchan Drive';
        foreach ($lines as $line) {
            if (preg_match('/^AUCHAN DRIVE\s+(\p{L}[\p{L} \'-]{2,60})$/u', $line, $m) === 1) {
                $store = 'Auchan Drive ' . $this->city($m[1]);
                break;
            }
        }

        return new CourseParsedReceipt($store, $date ?? $this->date($lines), $total, $items, $payments, 'Auchan Drive', 'FR', $this->name());
    }
}
