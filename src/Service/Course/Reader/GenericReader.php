<?php

namespace App\Service\Course\Reader;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;
use App\Service\Course\CourseDepositRule;

/**
 * Lecteur de repli, pour un ticket dont la forme n'est pas connue.
 *
 * Un produit peut tenir sur 1, 2 ou 3 lignes de texte.
 *  - 1 ligne  : "TOMATES GRAPPE 0,450 KG X 2,99 EUR/KG 1,35"
 *  - 2 lignes: "GELATINE VAHINE ST 9 FEUILLES 1,36 € 11" puis "1 x 1,36 EUR" (le "11" est un code de TVA)
 *  - 3 lignes: "TRAVERS DE PORC TEX MEX 7,72 € 11", "Pesée manuelle", "0,596 kg x 12,95 €/kg"
 * La lecture des produits s'arrete au premier marqueur de fin de panier (TOTAL, SOUS-TOTAL...).
 */
final class GenericReader extends AbstractReceiptReader
{
    /**
     * Mentions du ticket qui ne sont jamais un article: paiement, coordonnees, horaires, formule de politesse.
     *
     * En mots entiers: « COUVERTS JETABLES » n'est pas « ouvert », « CAISSETTE » n'est pas « caisse »; « merci »
     * n'ecarte que la formule (« Merci de votre visite »), pas la marque.
     */
    private const EXCLUDED = '/(?<![\p{L}\d])(?:tva|esp[eè]ces|carte bancaire|carte bleue|cb|rendu|(?<!porte[ -])monnaie|caisses?|siret|siren|ouvert(?:e|s|es|ure)?|horaires|bienvenue|fid[eé]lit[eé]|merci(?=\s*(?:$|[!.,]|(?:de|du|et|pour|[aà]|beaucoup)(?!\p{L})|d[\'’])))(?![\p{L}\d])|(?<!\p{L})tel[:.]|www\.|\*\*\* vente \*\*\*/iu';

    /**
     * Mots d'une ligne de remise.
     *
     * « Promo » n'en est un qu'en debut de ligne: « NESCAFE PROMO 3,00 » est un article vendu en promotion, pas une
     * remise de 3,00.
     */
    private const DISCOUNT = '/(?<![\p{L}\d])(?:remises?|r[eé]ductions?|rabais|rabatte?)(?!\p{L})|^[^\p{L}\d]*promo/iu';

    /** Premiere occurrence trouvee = fin du panier, tout ce qui suit est ignore pour les lignes produit. */
    private const CUTOFF_MARKERS = [
        'nombre de lignes', 'nb article', 'nombre article',
        'net a payer', 'net à payer', 'a payer', 'à payer', 'montant du', 'montant dû',
        'sous-total', 'sous total', 'total ttc', 'total', 'summe',
    ];

    private const TOTAL_KEYWORDS = [
        'net a payer' => 100, 'net à payer' => 100,
        'a payer' => 90, 'à payer' => 90,
        'total ttc' => 80,
        'montant du' => 75, 'montant dû' => 75,
        'summe' => 70,
        'total' => 60,
    ];

    /** Un montant au centime, avec ou sans separateur de milliers. */
    private const AMOUNT = '(?:' . self::THOUSANDS . '|\d+[.,]\d{2})';

    private const WEIGHING_MARKERS = ['pesee manuelle', 'pesée manuelle', 'pesee sur balance', 'pesée sur balance', 'poids'];

    public function name(): string
    {
        return 'generic';
    }

    public function supports(array $lines, string $text): bool
    {
        return true;
    }

    public function read(array $lines): CourseParsedReceipt
    {
        $cutoff = $this->cutoff($lines);
        $total = $this->total($lines);

        return new CourseParsedReceipt(
            $this->storeName($lines),
            $this->date($lines),
            $total,
            $this->productLines(array_slice($lines, 0, $cutoff), $total),
            $this->payments(array_slice($lines, $cutoff)),
            null,
            null,
            $this->name(),
        );
    }

    /**
     * Index de la premiere ligne qui marque la fin du panier.
     *
     * @param string[] $lines
     */
    public function cutoff(array $lines): int
    {
        foreach ($lines as $index => $line) {
            $lower = mb_strtolower($line);
            foreach (self::CUTOFF_MARKERS as $marker) {
                if ($this->announces($lower, $marker)) {
                    return $index;
                }
            }
        }

        return count($lines);
    }

    /**
     * @param string[] $lines
     */
    public function total(array $lines): ?float
    {
        $best = null;
        $bestScore = -1;
        foreach ($lines as $line) {
            $lower = mb_strtolower($line);
            // Un sous-total n'est pas le total: les remises imprimees apres lui en sont deja deduites dans le
            // vrai total. Il ne sert que si aucune autre ligne de total n'est lue.
            $subtotal = preg_match('/sous[\s-]?total|s\s?\/\s?total|zwischensumme/u', $lower) === 1;
            foreach (self::TOTAL_KEYWORDS as $keyword => $score) {
                $score = $subtotal ? 10 : $score;
                if ($score > $bestScore && $this->announces($lower, $keyword) && preg_match('/(' . self::AMOUNT . ')\s*(?:€|eur)?\s*$/iu', $line, $m)) {
                    $best = $this->totalAmount($m[1], $lines);
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }

    /**
     * « TOTAL 3 129,00 » se lit 3 129,00, ou 129,00 apres un nombre d'articles: la seconde lecture est retenue quand la
     * somme des paiements lus la donne.
     *
     * @param string[] $lines
     */
    private function totalAmount(string $amount, array $lines): float
    {
        $short = $this->afterSpace($amount);
        if ($short !== null) {
            $paid = array_sum(array_map(static fn (\App\Model\CourseParsedPayment $payment): float => $payment->amount, $this->payments($lines)));
            if (abs($paid - $short) < 0.005) {
                return $short;
            }
        }

        return $this->money($amount);
    }

    /**
     * Ce que vaut un montant ecrit avec une espace de milliers si le nombre avant l'espace n'en fait pas partie; null
     * sans espace.
     */
    private function afterSpace(string $amount): ?float
    {
        $parts = preg_split('/[\s\x{A0}\x{202F}]+/u', trim($amount)) ?: [];

        return count($parts) > 1 ? $this->money((string) end($parts)) : null;
    }

    /**
     * Vrai quand le mot de total ou de fin de panier ouvre la ligne, ou n'y est precede que de mots d'annonce
     * (« MONTANT TOTAL », « RESTE A PAYER », « Zwischensumme »).
     *
     * Un article qui porte le mot dans son nom (« COLGATE TOTAL 75ML 3,50 ») n'est ni la fin du panier ni le total du
     * ticket.
     */
    private function announces(string $lower, string $marker): bool
    {
        $at = mb_strpos($lower, $marker);
        if ($at === false) {
            return false;
        }
        $before = mb_substr($lower, 0, $at);
        $before = preg_replace('/(?:sous|zwischen|gesamt|end)[\s-]*$/u', '', $before) ?? $before;
        $before = preg_replace('/(?<!\p{L})(?:montant|somme|votre|soit|net|reste|nombre|nb|articles?|ttc|euros?|eur)(?!\p{L})/u', '', $before) ?? $before;

        return preg_match('/\p{L}{3}/u', $before) !== 1;
    }

    /**
     * Moyens de paiement lus apres le total.
     *
     * @param string[] $lines
     * @return \App\Model\CourseParsedPayment[]
     */
    public function payments(array $lines): array
    {
        $payments = [];
        $change = 0.0;
        foreach ($lines as $line) {
            if (preg_match('/^(?<label>CB|Carte bancaire|Carte bleue|Carte|Esp[eè]ces|Ch[eè]que|Titres?[ -]restaurant|Bon d\'achat|Avoir)\b[^\d]*?(?<amount>' . self::AMOUNT . ')\s*(?:€|EUR)?$/iu', $line, $m) === 1) {
                $payments[] = $this->payment($m['label'], $this->money($m['amount']));
            } elseif (preg_match('/^(?:Rendu|Monnaie)\b[^\d]*?(' . self::AMOUNT . ')\s*(?:€|EUR)?$/iu', $line, $m) === 1) {
                $change += $this->money($m[1]);
            }
        }

        return $this->withChange($payments, $change);
    }

    /**
     * @param string[] $lines
     */
    private function storeName(array $lines): ?string
    {
        foreach (array_slice($lines, 0, 5) as $line) {
            if (mb_strlen($line) >= 3 && !preg_match('/\d{2}[\/.\-]\d{2}[\/.\-]\d{2,4}/', $line) && !preg_match('/\d+[.,]\d{2}\s*(?:€|EUR)?' . self::VAT_CODE . '\s*$/iu', $line)) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Parcourt les lignes du panier en regardant les lignes suivantes, pour recomposer les produits
     * etales sur 2 ou 3 lignes avant de retomber sur les motifs d'une seule ligne.
     *
     * @param string[] $lines
     * @param float|null $total total lu sur le ticket, qui departage « TV 1 299,00 » et « PILES 2 123,00 »
     * @return CourseParsedLine[]
     */
    public function productLines(array $lines, ?float $total = null): array
    {
        $result = [];
        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];
            if (($discount = $this->matchDiscount($line)) !== null) {
                if ($this->isDeposit($discount['label'])) {
                    // Une consigne rendue (« Pfandrückgabe -0,25 ») n'est pas une remise sur l'article precedent: c'est
                    // une ligne de consigne a part, negative.
                    $result[] = $this->deposit($discount['label'], 1.0, -$discount['amount']);
                } else {
                    $this->discount($result, $discount['amount'], $discount['label']);
                }
                ++$i;
                continue;
            }
            if ($this->isExcluded($line)) {
                ++$i;
                continue;
            }

            $lead = $this->matchLabelPrice($line, $total);

            // 3 lignes: libelle+prix, marqueur de pesee, "qte UNITE x prix/UNITE".
            if ($lead !== null && $i + 2 < $count && $this->isWeighingMarker($lines[$i + 1])) {
                $weight = $this->matchWeightDetail($lines[$i + 2]);
                if ($weight !== null) {
                    $result[] = $this->product($lead['label'], $weight['quantity'], $weight['unit'], $weight['unitPrice'], $lead['price']);
                    $i += 3;
                    continue;
                }
            }

            // 2 lignes: libelle+prix, puis "qte x prix EUR" (confirmation de quantite).
            if ($lead !== null && $i + 1 < $count) {
                $confirm = $this->matchConfirmation($lines[$i + 1]);
                if ($confirm !== null) {
                    $result[] = $this->product($lead['label'], $confirm['quantity'], CourseProduct::UNIT_PIECE, $confirm['unitPrice'], $lead['price']);
                    $i += 2;
                    continue;
                }
            }

            // 1 ligne: tout est sur la meme ligne.
            if (($parsed = $this->matchWeightedLine($line)) !== null) {
                $result[] = $parsed;
                ++$i;
                continue;
            }
            if (($parsed = $this->matchQuantityLine($line)) !== null) {
                $result[] = $parsed;
                ++$i;
                continue;
            }

            // Repli: libelle + prix seuls (1 piece supposee). Une consigne payee est une ligne de consigne.
            if ($lead !== null && $this->isDeposit($lead['label'])) {
                $result[] = $this->deposit($lead['label'], 1.0, $lead['price']);
                ++$i;
                continue;
            }
            if ($lead !== null) {
                $result[] = new CourseParsedLine($lead['label'], 1.0, CourseProduct::UNIT_PIECE, $lead['price'], $lead['price'], CourseReceiptLine::CONFIDENCE_LOW);
                ++$i;
                continue;
            }
            // « 6 x 0,25 PFAND »: la quantite et le prix sont dans le libelle, sans montant a droite.
            if ($this->isDeposit($line) && ($counted = CourseDepositRule::counted($line)) !== null) {
                $result[] = $this->deposit($this->label($line), (float) $counted['count'], $counted['count'] * $counted['price'], $counted['price'], CourseReceiptLine::CONFIDENCE_MEDIUM);
            }

            ++$i;
        }

        return $result;
    }

    /**
     * Ligne de remise: un mot de remise suivi d'un montant, ou un libelle suivi d'un montant negatif.
     *
     * @return array{label:string, amount:float}|null
     */
    private function matchDiscount(string $line): ?array
    {
        if (preg_match('/^(?<label>.{2,80}?)\s+-\s?(?<amount>' . self::AMOUNT . ')\s*(?:€|EUR)?(?:\s*\d{1,3}|' . self::VAT_CODE . ')$/iu', $line, $m) === 1) {
            return ['label' => $this->label($m['label']), 'amount' => $this->money($m['amount'])];
        }
        if (preg_match(self::DISCOUNT, $line) === 1 && preg_match('/^(?<label>.{2,80}?)\s+(?<amount>\d+[.,]\d{2})\s*(?:€|EUR)?(?:\s*\d{1,3}|' . self::VAT_CODE . ')$/iu', $line, $m) === 1) {
            return ['label' => $this->label($m['label']), 'amount' => $this->money($m['amount'])];
        }

        return null;
    }

    /** Libelle d'une consigne, payee ou rendue (France et Allemagne). */
    private function isDeposit(string $label): bool
    {
        return CourseDepositRule::reads($label);
    }

    private function isExcluded(string $line): bool
    {
        return preg_match(self::EXCLUDED, $line) === 1
            || preg_match(self::DISCOUNT, $line) === 1
            || preg_match('/^\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}/', $line) === 1;
    }

    /**
     * Libelle + montant, avec un eventuel code de TVA en fin de ligne (1 a 3 chiffres, ou une forme de VAT_CODE).
     *
     * Une espace de milliers n'est lue que si le total du ticket peut contenir ce montant; sinon le nombre avant
     * l'espace fait partie du libelle.
     *
     * @return array{label:string, price:float}|null
     */
    private function matchLabelPrice(string $line, ?float $total): ?array
    {
        $thousands = preg_match('/^(?<label>.{2,80}?)\s+(?<price>' . self::THOUSANDS . ')\s*(?:€|EUR)?(?:\s*[\dIl|]{1,3}|' . self::VAT_CODE . ')\s*$/iu', $line, $m) === 1
            && ($this->afterSpace($m['price']) === null || ($total !== null && $this->money($m['price']) <= $total + 0.005));
        if (!$thousands && !preg_match('/^(?<label>.{2,80}?)\s+(?<price>\d+[.,]\d{2})\s*(?:€|EUR)?(?:\s*[\dIl|]{1,3}|' . self::VAT_CODE . ')\s*$/iu', $line, $m)) {
            return null;
        }

        $label = $this->label($m['label']);
        if ($label === '' || preg_match('/^\d+$/', $label)) {
            return null;
        }

        return ['label' => $label, 'price' => $this->money($m['price'])];
    }

    private function isWeighingMarker(string $line): bool
    {
        $lower = mb_strtolower($line);
        foreach (self::WEIGHING_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detail du poids seul ("0,596 kg x 12,95 €/kg"): le total vient de la ligne precedente.
     *
     * @return array{quantity:float, unit:string, unitPrice:float}|null
     */
    private function matchWeightDetail(string $line): ?array
    {
        if (!preg_match('/^(?<qty>\d+[.,]\d{1,3})\s*(?<unit>KG|G|L|ML)\s*X\s*(?<price>\d+[.,]\d{1,4})\s*(?:€|EUR)?\s*(?:\/\s*(?:KG|G|L|ML))?\s*$/iu', $line, $m)) {
            return null;
        }

        return ['quantity' => $this->money($m['qty']), 'unit' => $this->unit($m['unit']), 'unitPrice' => $this->money($m['price'])];
    }

    /**
     * Confirmation de quantite seule ("1 x 1,36 EUR", "2 x 0,89").
     *
     * @return array{quantity:float, unitPrice:float}|null
     */
    private function matchConfirmation(string $line): ?array
    {
        if (!preg_match('/^(?<qty>\d{1,3})\s*X\s*(?<price>' . self::THOUSANDS . '|\d+[.,]\d{2,4})\s*(?:€|EUR)?\s*$/iu', $line, $m)) {
            return null;
        }

        return ['quantity' => (float) $m['qty'], 'unitPrice' => $this->money($m['price'])];
    }

    /** Ex: "TOMATES GRAPPE 0,450 KG X 2,99 EUR/KG 1,35". */
    private function matchWeightedLine(string $line): ?CourseParsedLine
    {
        if (!preg_match(
            '/^(?<label>.{2,80}?)\s+(?<qty>\d+[.,]\d{1,3})\s*(?<unit>KG|G|L|ML)\s*X\s*(?<price>\d+[.,]\d{2,4})\s*(?:€|EUR)?(?:\/(?:KG|L))?\s*(?:=\s*)?(?<total>\d+[.,]\d{2})?\s*(?:€|EUR)?(?:\s*\d{1,3}|' . self::VAT_CODE . ')\s*$/iu',
            $line,
            $m
        )) {
            return null;
        }

        $quantity = $this->money($m['qty']);
        $unitPrice = $this->money($m['price']);
        // Sans montant imprime, il est calcule: la ligne est alors a verifier.
        $printed = isset($m['total']) && $m['total'] !== '';

        return $this->product(trim($m['label']), $quantity, $this->unit($m['unit']), $unitPrice, $printed ? $this->money($m['total']) : round($quantity * $unitPrice, 2), $printed ? null : CourseReceiptLine::CONFIDENCE_MEDIUM);
    }

    /** Ex: "YAOURT NATURE 2 X 0,89 1,78" ou "YAOURT NATURE 2X0,89". */
    private function matchQuantityLine(string $line): ?CourseParsedLine
    {
        if (!preg_match(
            '/^(?<label>.{2,80}?)\s+(?<qty>\d{1,3})\s*X\s*(?<price>' . self::AMOUNT . ')\s*(?:=\s*)?(?<total>' . self::AMOUNT . ')?\s*(?:€|EUR)?(?:\s*\d{1,3}|' . self::VAT_CODE . ')\s*$/iu',
            $line,
            $m
        )) {
            return null;
        }

        $quantity = (float) $m['qty'];
        $unitPrice = $this->money($m['price']);
        // Sans montant imprime, il est calcule: la ligne est alors a verifier.
        $printed = isset($m['total']) && $m['total'] !== '';

        return $this->product(trim($m['label']), $quantity, CourseProduct::UNIT_PIECE, $unitPrice, $printed ? $this->money($m['total']) : round($quantity * $unitPrice, 2), $printed ? null : CourseReceiptLine::CONFIDENCE_MEDIUM);
    }

    private function unit(string $unit): string
    {
        return match (strtoupper($unit)) {
            'KG' => CourseProduct::UNIT_KG,
            'G' => CourseProduct::UNIT_G,
            'L' => CourseProduct::UNIT_L,
            'ML' => CourseProduct::UNIT_ML,
            default => CourseProduct::UNIT_PIECE,
        };
    }
}
