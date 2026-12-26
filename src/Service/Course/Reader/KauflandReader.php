<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;
use App\Service\Course\CourseDepositRule;

/**
 * Ticket Kaufland (Allemagne), papier ou recu dans l'application: "libelle  prix  lettre de TVA",
 * quantite sur la meme ligne ou sur la suivante ("2 * 3,99  7,98 B"), consigne en ligne "Pfand".
 */
final class KauflandReader extends AbstractReceiptReader
{
    /** Lettre de TVA en fin de ligne, avec les defauts de la lecture optique ("2,251À", "1.33:B"). */
    private const TAX = '(?:\s*[:1I|]?\s*[A-Za-zÀà4]|' . self::VAT_CODE . ')';

    /** Montant suivi de pres par la lettre de TVA: pas de controle sur le caractere suivant. */
    private const P = '\d{1,4}\s?[.,]\s?\d{2}';

    public function name(): string
    {
        return 'kaufland';
    }

    public function supports(array $lines, string $text): bool
    {
        return preg_match('/kaufland/i', $text) === 1;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $start = ($this->indexOf($lines, '/Preis\s+EUR/i') ?? 2) + 1;
        $paymentWords = 'Kartenzah\s?lung|Barzahlung|Bar|Gutschein|EC[- ]?Karte|Girocard|Visa|Mastercard';
        $end = count($lines);
        $total = null;
        for ($index = $start, $count = count($lines); $index < $count; ++$index) {
            if (preg_match('/^Summe\s+(' . self::M . ')/i', $lines[$index], $m) === 1) {
                $total = $this->money($m[1]);
                $end = $index;
                break;
            }
            if (preg_match('/^(?:' . $paymentWords . '|Steuer)\b/i', $lines[$index]) === 1) {
                // "Summe" illisible: la ligne juste au-dessus du paiement porte le total.
                $end = $index > $start && preg_match('/^\P{Lu}{0,4}\s*' . self::M . '$/u', $lines[$index - 1]) === 1 ? $index - 1 : $index;
                break;
            }
        }

        $items = [];
        // Libelle seul, en attente de sa ligne « quantite * prix ».
        $pending = null;
        $afterSubtotal = false;
        // Un libelle qui n'a pas recu cette ligne a un montant illisible: il est garde. Apres le sous-total, un texte seul
        // est un titre de remise (« Rabattaktion »), pas un article.
        $leave = function () use (&$items, &$pending, &$afterSubtotal): void {
            if ($pending !== null && !$afterSubtotal && ($unreadable = $this->unreadable($pending)) !== null) {
                $items[] = $unreadable;
            }
            $pending = null;
        };
        for ($index = $start; $index < $end; ++$index) {
            $line = $lines[$index];
            if (preg_match('/^Zwischensumme\b/i', $line) === 1) {
                // Apres le sous-total, une remise porte sur tout le panier et non sur le dernier produit.
                $leave();
                $afterSubtotal = true;
                continue;
            }
            if (preg_match('/^(?<label>.*?)\s*(?<qty>\d{1,3})\s*[*x+]\s*(?<unit>' . self::M . ')\s+(?<total>-?' . self::M . ')' . self::TAX . '$/u', $line, $m) === 1) {
                $label = $this->label($m['label']);
                if ($label === '') {
                    $label = $pending ?? '';
                    $pending = null;
                }
                $leave();
                if ($label !== '') {
                    $items[] = $this->line($label, (float) $m['qty'], $this->money($m['unit']), $this->money($m['total']));
                }
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<qty>\d{1,2}[.,]\d{3})\s*kg\s+(?<total>' . self::M . ')' . self::TAX . '$/iu', $line, $m) === 1) {
                $leave();
                $quantity = $this->money($m['qty']);
                $total2 = $this->money($m['total']);
                $items[] = $this->product($this->label($m['label']), $quantity, CourseProduct::UNIT_KG, $quantity > 0 ? round($total2 / $quantity, 2) : null, $total2, CourseReceiptLine::CONFIDENCE_HIGH);
                continue;
            }
            if (preg_match('/^(?<label>.+?)\s+(?<sign>-)?\s?(?<total>' . self::P . ')' . self::TAX . '$/u', $line, $m) === 1) {
                $leave();
                $amount = $this->money($m['total']);
                $label = $this->label($m['label']);
                if (($m['sign'] ?? '') === '-' && !$this->isDeposit($label)) {
                    if ($afterSubtotal) {
                        $items[] = $this->adjustment($label, -$amount);
                    } else {
                        $this->discount($items, $amount, $label);
                    }
                } else {
                    $items[] = $this->line($label, 1.0, $amount, ($m['sign'] ?? '') === '-' ? -$amount : $amount);
                }
                continue;
            }
            $leave();
            $pending = preg_match('/\p{L}{3}/u', $line) === 1 ? $this->label($line) : null;
        }
        $leave();

        $payments = [];
        $change = 0.0;
        $stop = $this->indexOf($lines, '/^Steuer\b/i', $end) ?? min(count($lines), $end + 6);
        for ($index = $end; $index < $stop; ++$index) {
            if (preg_match('/^(?<label>' . $paymentWords . ')\s+\D{0,2}(?<amount>' . self::M . ')$/i', $lines[$index], $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            } elseif (preg_match('/^R[uü]ckgeld\s+-?\s?(' . self::M . ')/iu', $lines[$index], $m) === 1) {
                $change += $this->money($m[1]);
            }
        }
        $payments = $this->withChange($payments, $change);
        if ($total === null && $payments !== []) {
            $total = round(array_sum(array_map(static fn ($payment): float => $payment->amount, $payments)), 2);
        }

        $city = $this->cityFromPostalLine($lines, 4);

        return new CourseParsedReceipt($city !== null ? 'Kaufland ' . $city : 'Kaufland', $this->date($lines), $total, $items, $payments, 'Kaufland', 'DE', $this->name());
    }

    private function isDeposit(string $label): bool
    {
        return CourseDepositRule::reads($label);
    }

    private function line(string $label, float $quantity, float $unitPrice, float $total): CourseParsedLine
    {
        return $this->isDeposit($label)
            ? $this->deposit($label, $quantity, $total, $unitPrice)
            : $this->product($label, $quantity, CourseProduct::UNIT_PIECE, $unitPrice, $total);
    }
}
