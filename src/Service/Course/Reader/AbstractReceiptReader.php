<?php

namespace App\Service\Course\Reader;

use App\Service\Course\CourseDates;
use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedPayment;
use App\Service\Course\CourseDepositRule;

/** Outils communs aux lecteurs de tickets: montants, dates, moyens de paiement, remises. */
abstract class AbstractReceiptReader implements CourseReceiptReaderInterface
{
    /** Un montant, avec les defauts courants de la lecture optique ("39, 00", "9. 99"). */
    protected const M = '\d{1,4}\s?[.,]\s?\d{2}(?!\d)';

    /** Un montant d'au moins mille, avec son separateur de milliers (« 1 299,00 », « 1.299,00 »). */
    protected const THOUSANDS = '(?<![\d.,])[1-9]\d{0,2}(?:(?:(?: |\x{A0}|\x{202F})\d{3})+[.,]\d{2}|(?:\.\d{3})+,\d{2})(?!\d)';

    /**
     * Code de TVA imprime apres le montant d'une ligne, ou rien: une ou deux capitales (« A », « AT »), une lettre et un
     * chiffre (« T1 »), une valeur entre parentheses (« (A) », « (1) »), un taux (« 20% », « 5,5 % »).
     *
     * Une unite de mesure n'est pas un code: « COCA 1,50 L » et « AMPOULE 4,50 W » portent une contenance ou une puissance.
     */
    protected const VAT_CODE = '(?-i:\s*(?:\(\s?(?:[A-Za-z]{1,2}|[A-Za-z]?\d{1,2}|\d{1,2}(?:[.,]\d{1,2})?\s?%)\s?\)|\d{1,2}(?:[.,]\d{1,2})?\s?%|\*?(?!(?:[LGHMVWX]\d?|KG|GR|CL|ML|DL|LT|CM|MM|KM|KW)(?![\p{L}\d]))(?:[A-ZÀ]{1,2}|[A-Z]\d|[a-dà])\*?|\*))?';

    /** Le mot « Total », avec une lettre mal lue (« Totai », « Totat », « T0TAL »); sans egard a la casse. */
    protected const TOTAL_WORD = 'T[O0]TA[L1IT]';

    private const MONTHS = [
        'janvier' => 1, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6, 'juillet' => 7,
        'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'decembre' => 12,
    ];

    /** Mots qui disent le moyen de paiement, en francais et en allemand. */
    private const PAYMENT_KINDS = [
        CourseParsedPayment::KIND_MEAL_VOUCHER => ['titre', 'restaurant', 'ticket resto', 'tr '],
        CourseParsedPayment::KIND_LOYALTY => ['cagnotte', 'waaoh', 'fidelite', 'payback', 'carte u'],
        CourseParsedPayment::KIND_VOUCHER => ['bon', 'bra', 'avoir', 'gutschein', 'coupon', 'cheque cadeau'],
        CourseParsedPayment::KIND_CASH => ['espece', 'bar', 'liquide'],
        CourseParsedPayment::KIND_CARD => ['carte', 'cb', 'visa', 'mastercard', 'karte', 'girocard', 'maestro', 'sans contact', 'nfc'],
    ];

    /** Monnaie rendue sur un paiement en especes: « Rendu 2,12 », « Monnaie », « Rückgeld EUR -17,05 ». */
    private const CHANGE = '/^[^\p{L}]{0,3}(?:Rendu|Monnaie|R[uü]ckgeld)\b[^\d]*?(' . self::M . ')/iu';

    protected function money(string $value): float
    {
        $value = str_replace(["\u{A0}", "\u{202F}"], '', $value);
        if (preg_match('/\.\d{3}(?:\.\d{3})*,/', $value) === 1) {
            $value = str_replace('.', '', $value);
        }

        return (float) str_replace(',', '.', preg_replace('/\s+/', '', $value) ?? $value);
    }

    /** Premier montant d'une ligne de total, milliers compris; null quand la ligne n'en porte pas. */
    protected function amountIn(string $line): ?float
    {
        return preg_match('/(' . self::THOUSANDS . '|' . self::M . ')/u', $line, $m) === 1 ? $this->money($m[1]) : null;
    }

    protected function fold(string $value): string
    {
        $value = mb_strtolower($value);

        return strtr($value, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u']);
    }

    /** Nettoie un libelle lu: marqueurs de debut, points de troncature, barres de la lecture optique. */
    protected function label(string $value): string
    {
        $value = preg_replace('/^[\s|*#+»>«\'`.:;,_-]+/u', '', $value) ?? $value;
        $value = preg_replace('/[\s|.:;,_-]+$/u', '', $value) ?? $value;

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    protected function city(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);

        return mb_convert_case(mb_strtolower($value), MB_CASE_TITLE);
    }

    protected function product(
        string $label,
        float $quantity,
        string $unit,
        ?float $unitPrice,
        float $lineTotal,
        ?string $confidence = null,
        float $discount = 0.0,
        ?string $barcode = null,
        string $kind = CourseReceiptLine::KIND_PRODUCT,
    ): CourseParsedLine {
        if ($unit === CourseProduct::UNIT_PIECE && $unitPrice !== null) {
            $quantity = $this->pieces($quantity, $unitPrice, $lineTotal);
        }
        if ($confidence === null) {
            $confidence = $unitPrice !== null && CourseParsedLine::multiplies($quantity, $unit, $unitPrice, $lineTotal)
                ? CourseReceiptLine::CONFIDENCE_HIGH
                : CourseReceiptLine::CONFIDENCE_MEDIUM;
        }

        return new CourseParsedLine($label, $quantity, $unit, $unitPrice, round($lineTotal, 2), $confidence, round($discount, 2), $kind, $barcode);
    }

    /**
     * Nombre de pieces d'une ligne: un « 1 » lu avec un chiffre de plus (« 71 ») vaut 1 quand le prix a l'unite est aussi
     * le montant de la ligne. Toute autre quantite est rendue telle que lue.
     */
    protected function pieces(float $quantity, float $unitPrice, float $lineTotal): float
    {
        $extraDigit = $quantity > 10 && $quantity < 100 && fmod($quantity, 10.0) === 1.0;

        return $extraDigit && $lineTotal >= 0.005 && abs($unitPrice - $lineTotal) < 0.005 ? 1.0 : $quantity;
    }

    protected function piece(string $label, float $total, ?string $confidence = null, ?string $barcode = null): CourseParsedLine
    {
        return $this->product($label, 1.0, CourseProduct::UNIT_PIECE, $total, $total, $confidence, 0.0, $barcode);
    }

    /**
     * Ajoute une remise a la derniere ligne de produit; sans produit au-dessus, elle devient une ligne
     * d'ajustement (negative) que la relecture montre telle quelle.
     *
     * @param CourseParsedLine[] $lines
     */
    protected function discount(array &$lines, float $amount, string $label = 'Remise'): void
    {
        $amount = abs($amount);
        if ($amount < 0.005) {
            return;
        }
        if (CourseDepositRule::reads($label)) {
            // Une consigne rendue n'est pas une remise sur l'article precedent: une ligne de consigne a part, negative.
            $lines[] = $this->deposit($label, 1.0, -$amount);

            return;
        }
        for ($index = count($lines) - 1; $index >= 0; --$index) {
            $line = $lines[$index];
            if ($line->kind !== CourseReceiptLine::KIND_PRODUCT) {
                continue;
            }
            if ($line->discount + $amount > $line->lineTotal + 0.005) {
                break;
            }
            $lines[$index] = new CourseParsedLine($line->rawLabel, $line->quantity, $line->unit, $line->unitPrice, $line->lineTotal, $line->confidence, round($line->discount + $amount, 2), $line->kind, $line->barcode);

            return;
        }
        $lines[] = $this->adjustment($label, -$amount);
    }

    /**
     * Remise annoncee apres les articles avec le debut du nom du produit ("Jambon 2e-50 -1,28"): elle va sur le produit
     * de ce nom, en preferant celui achete en plusieurs exemplaires.
     *
     * Sans produit de ce nom, elle devient une ligne d'ajustement.
     *
     * @param CourseParsedLine[] $lines
     */
    protected function namedDiscount(array &$lines, string $label, float $amount): void
    {
        $amount = abs($amount);
        $word = $this->fold((string) strtok($label, ' '));
        $target = null;
        foreach ($lines as $index => $line) {
            if ($line->kind === CourseReceiptLine::KIND_PRODUCT && mb_strlen($word) >= 3 && str_contains($this->fold($line->rawLabel), $word) && $line->lineTotal - $line->discount >= $amount) {
                if ($target === null || $line->quantity > $lines[$target]->quantity) {
                    $target = $index;
                }
            }
        }
        if ($target === null) {
            $lines[] = $this->adjustment($label, -$amount);

            return;
        }
        $line = $lines[$target];
        $lines[$target] = new CourseParsedLine($line->rawLabel, $line->quantity, $line->unit, $line->unitPrice, $line->lineTotal, $line->confidence, round($line->discount + $amount, 2), $line->kind, $line->barcode);
    }

    /**
     * Ligne d'article dont le montant n'a pas pu etre lu: elle est gardee a sa place avec un montant
     * nul, pour que la relecture montre ou completer plutot que de laisser chercher la ligne manquante.
     */
    protected function unreadable(string $line): ?CourseParsedLine
    {
        $label = $this->label($line);
        if (preg_match('/\p{L}{3}/u', $label) !== 1 || preg_match('/^[\p{L}\d]/u', $label) !== 1) {
            return null;
        }

        return new CourseParsedLine($label, 1.0, CourseProduct::UNIT_PIECE, null, 0.0, CourseReceiptLine::CONFIDENCE_LOW);
    }

    protected function adjustment(string $label, float $amount): CourseParsedLine
    {
        return new CourseParsedLine($label, 1.0, CourseProduct::UNIT_PIECE, null, round($amount, 2), CourseReceiptLine::CONFIDENCE_MEDIUM, 0.0, CourseReceiptLine::KIND_ADJUSTMENT);
    }

    /**
     * Ligne de consigne, negative quand elle est rendue.
     *
     * @param float|null $unitPrice prix a l'unite imprime, garde tel quel: la ligne est a verifier quand il ne redonne pas
     *     le montant; null quand le ticket n'en porte pas
     */
    protected function deposit(string $label, float $quantity, float $total, ?float $unitPrice = null, ?string $confidence = null): CourseParsedLine
    {
        if ($unitPrice !== null) {
            $quantity = $this->pieces($quantity, abs($unitPrice), abs($total));
            // Le prix a l'unite porte le signe du montant.
            $unitPrice = $total < 0 ? -abs($unitPrice) : $unitPrice;
            $confidence ??= CourseParsedLine::multiplies($quantity, CourseProduct::UNIT_PIECE, $unitPrice, $total) ? CourseReceiptLine::CONFIDENCE_HIGH : CourseReceiptLine::CONFIDENCE_MEDIUM;
        }

        return new CourseParsedLine($label, $quantity, CourseProduct::UNIT_PIECE, $unitPrice ?? ($quantity > 0 ? round($total / $quantity, 4) : null), round($total, 2), $confidence ?? CourseReceiptLine::CONFIDENCE_HIGH, 0.0, CourseReceiptLine::KIND_DEPOSIT);
    }

    protected function payment(string $label, float $amount): CourseParsedPayment
    {
        return new CourseParsedPayment($this->label($label), round($amount, 2), $this->paymentKind($label));
    }

    protected function paymentKind(string $label): string
    {
        $folded = ' ' . $this->fold($label) . ' ';
        foreach (self::PAYMENT_KINDS as $kind => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![a-z])' . preg_quote($word, '/') . '/', $folded) === 1) {
                    return $kind;
                }
            }
        }

        return CourseParsedPayment::KIND_OTHER;
    }

    /**
     * Retire la monnaie rendue du paiement en especes (ou du dernier paiement).
     *
     * @param CourseParsedPayment[] $payments
     * @return CourseParsedPayment[]
     */
    protected function withChange(array $payments, float $change): array
    {
        $change = abs($change);
        if ($change < 0.005 || $payments === []) {
            return $payments;
        }
        $target = array_key_last($payments);
        foreach ($payments as $index => $payment) {
            if ($payment->kind === CourseParsedPayment::KIND_CASH) {
                $target = $index;
            }
        }
        $payment = $payments[$target];
        $payments[$target] = new CourseParsedPayment($payment->label, round($payment->amount - $change, 2), $payment->kind);

        return $payments;
    }

    /**
     * Monnaie rendue annoncee entre deux lignes du pied de ticket.
     *
     * Tous les lecteurs la retirent du paiement en especes: sans cela le paiement lu serait la somme remise (20,00) et
     * non la somme payee.
     *
     * @param string[] $lines
     */
    protected function changeIn(array $lines, int $from, int $to): float
    {
        $change = 0.0;
        for ($index = max(0, $from), $stop = min(count($lines), $to); $index < $stop; ++$index) {
            if (preg_match(self::CHANGE, $lines[$index], $m) === 1) {
                $change += $this->money($m[1]);
            }
        }

        return $change;
    }

    /**
     * Premiere date du texte; une date suivie d'une heure passe devant (c'est l'horodatage de la vente).
     *
     * Les dates d'une periode de promotion ou de validite sont ignorees: sans date de vente lisible, la date reste vide
     * et la relecture la demande.
     *
     * @param string[] $lines
     */
    protected function date(array $lines): ?\DateTimeImmutable
    {
        $withTime = null;
        $any = null;
        foreach ($lines as $line) {
            // Une periode ("Du 03-08-2026 au 06-09-2026", "Jusqu'au 31/01/27", "gultig bis ...") date une
            // offre ou un avantage, jamais la vente: ses dates ne sont pas retenues.
            if (preg_match('/\b(?:du|vom|von)\s+\d{1,2}\s?[\/.\-]\s?\d{1,2}.*\b(?:au|bis)\s+\d{1,2}\s?[\/.\-]|\bjusqu.{0,3}au\b|\bvalable\b|\bg[uü]ltig\b|\bbis\s+(?:zum\s+)?\d{1,2}\s?[\/.\-]/iu', $line) === 1) {
                continue;
            }
            if (preg_match_all('/(?<![\d.,\/-])(\d{1,2})\s?[\/.\-]\s?(\d{1,2})\s?[\/.\-]\s?(\d{4}|\d{2})(?![\d.,])(?<time>(?:\s*[\/,]?\s*|\s+[àAa]\s+|\s+\S{1,6}\s+)\d{1,2}\s?[:hH]\s?\d{2})?/u', $line, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($matches as $m) {
                $date = $this->buildDate((int) $m[1], (int) $m[2], (int) $m[3]);
                if ($date === null) {
                    continue;
                }
                $any ??= $date;
                $timeBefore = preg_match('/\d{1,2}:\d{2}(?::\d{2})?\s+' . preg_quote($m[0], '/') . '/', $line) === 1;
                if ($withTime === null && (($m['time'] ?? '') !== '' || $timeBefore)) {
                    $withTime = $date;
                }
            }
        }

        return $withTime ?? $any;
    }

    /**
     * Date ecrite en toutes lettres ("Le 05 septembre 2026 a 12:57:38").
     *
     * @param string[] $lines
     */
    protected function writtenDate(array $lines): ?\DateTimeImmutable
    {
        foreach ($lines as $line) {
            if (preg_match('/(\d{1,2})(?:er)?\s+([a-zéèûô]{3,9})\.?\s+(\d{4})/iu', $line, $m) !== 1) {
                continue;
            }
            $month = self::MONTHS[$this->fold($m[2])] ?? null;
            if ($month !== null && ($date = $this->buildDate((int) $m[1], $month, (int) $m[3])) !== null) {
                return $date;
            }
        }

        return null;
    }

    protected function buildDate(int $day, int $month, int $year): ?\DateTimeImmutable
    {
        if ($year < 100) {
            $year += 2000;
        }

        return CourseDates::purchase(CourseDates::of($year, $month, $day));
    }

    /**
     * Commune lue sur une ligne "code postal + ville" (5 chiffres, France et Allemagne).
     *
     * @param string[] $lines
     */
    protected function cityFromPostalLine(array $lines, int $within = 8): ?string
    {
        foreach (array_slice($lines, 0, $within) as $line) {
            if (preg_match('/(?:^|[\s-])(\d{5})\s+(\p{L}[\p{L}\s\/\'.-]{2,40})$/u', $line, $m) === 1) {
                $city = preg_replace('/\s+(FR|FRA|DE|France|Deutschland)$/i', '', trim($m[2])) ?? $m[2];

                return $this->city($city);
            }
        }

        return null;
    }

    /**
     * @param string[] $lines
     */
    protected function indexOf(array $lines, string $pattern, int $from = 0): ?int
    {
        for ($index = $from, $count = count($lines); $index < $count; ++$index) {
            if (preg_match($pattern, $lines[$index]) === 1) {
                return $index;
            }
        }

        return null;
    }
}
