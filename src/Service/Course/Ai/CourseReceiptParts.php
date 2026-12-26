<?php

namespace App\Service\Course\Ai;

/**
 * Coupe un long ticket en parties, une par demande a Claude: la reponse a une demande a une taille limitee.
 *
 * Une coupure passe entre deux articles, jamais au milieu d'un article ni avant ce qui le complete (remise, quantite,
 * poids, consigne): chaque ligne est dans une seule partie, et les parties mises bout a bout redonnent le ticket.
 */
final class CourseReceiptParts
{
    /** Une ligne qui finit par un montant, meme mal lu (« 2,498 » pour « 2,49 B »). */
    public const PRICED_LINE = '/\d{1,4}\s?[.,]\s?\d{2,3}\s*(?:€|EUR)?\s*(?:\(?(?:\p{L}{1,2}|\p{L}\d|\d{1,2}(?:[.,]\d{1,2})?\s?%))?\W*$/iu';

    /** Lignes a montant d'une partie: assez peu pour que la reponse tienne dans une demande, temps et longueur compris. */
    public const SIZE = 70;
    /** Une derniere partie plus petite rejoint la precedente, tant que l'ensemble ne depasse pas SINGLE. */
    private const TAIL = 25;
    /** Un ticket qui n'a pas plus de lignes a montant est lu en une demande. */
    public const SINGLE = 95;
    /** Lignes a montant de plus, au-dela de SIZE, a partir desquelles une coupure moins sure est acceptee. */
    private const PATIENCE = 20;

    private const AMOUNT = '/(?<![\d.,])\d{1,4}\s?[.,]\s?\d{2}(?!\d)/u';
    /** Un vrai mot: « 1x » ou « EUR » mal lus n'en sont pas un. */
    private const LABEL = '/\p{L}{4,}/u';
    /** Quantite ou poids avec le seul prix a l'unite: sous l'article chez les uns, au-dessus chez les autres. */
    private const QUANTITY = '/^\W*\d+(?:[.,]\d+)?\s*(?:kg|gr?|l)?\s*[x*×]/iu';
    /** Ce qui complete l'article d'au-dessus, ou n'est pas un article. */
    private const NOT_AN_ITEM = '/(?:^\W*\d+(?:[.,]\d+)?\s*(?:[x*×]|kg|gr?|l|st(?:k|ück)?|pi[eè]ces?|pcs?)(?![\p{L}])|^\W*[x*×]\s*\d|-\s?\d{1,4}\s?[.,]\s?\d{2}|\d{1,4}\s?[.,]\s?\d{2}\s?-|remise|r[eé]duc|rabatt?|nachlass|promo|avantage|[eé]conomi|gespart|fid[eé]lit|coupon|bon d|gutschein|offert|gratuit|consigne|pfand|code.barres|cagnotte|\bsolde\b|cr[eé]dit|d[eé]bit|re[çc]u\b|^\W*brut\b|leergut|total|ttc|\bht\b|summe|\btva\b|mwst|steuer|netto|brutto|\bcarte\b|\bkarte|\bcb\b|esp[eè]ces|\bbar\b|rendu|r[uü]ckgeld|pay[eé]|payer|zahlen|gegeben|montant|betrag|€\s?\/|eur\s?\/|\/\s?kg|\/\s?l\b)/iu';

    /** Lignes a montant d'un texte: une mesure de la taille du ticket. */
    public static function size(string $text): int
    {
        return count(array_filter(self::lines($text), self::hasAmount(...)));
    }

    /** Nombre de demandes prevues pour ce texte. */
    public static function count(string $text): int
    {
        return count(self::split(self::lines($text)));
    }

    /** @return list<string> */
    public static function lines(string $text): array
    {
        return preg_split('/\r\n|\r|\n/', $text) ?: [];
    }

    /**
     * @param list<string>                 $lines    lignes du ticket, de haut en bas
     * @param (\Closure(int): bool)|null   $possible faux quand la coupure ne peut pas passer juste avant cette ligne (deux lignes de l'image se chevauchent)
     * @param (\Closure(int, int): bool)|null $full  vrai quand la partie qui commence a la premiere ligne donnee est deja pleine avant la seconde (hauteur de l'image)
     *
     * @param bool $merge vrai: une petite derniere partie rejoint la precedente
     *
     * @return non-empty-list<int> premiere ligne de chaque partie; une seule quand le ticket se lit en une demande
     */
    public static function split(array $lines, ?\Closure $possible = null, ?\Closure $full = null, bool $merge = true): array
    {
        // Les lignes vides ne comptent ni comme ligne d'avant ni comme ligne d'apres.
        $rows = array_keys(array_filter($lines, static fn (string $line): bool => trim($line, " \t\f\v\0") !== ''));
        $starts = [0];
        $sizes = [0];
        foreach ($rows as $rank => $index) {
            $last = count($starts) - 1;
            $enough = $sizes[$last] >= self::SIZE || ($sizes[$last] > 0 && $full !== null && $full($starts[$last], $index));
            if ($enough && $rank > 0 && ($possible === null || $possible($index))
                && self::startsItem($lines[$rows[$rank - 1]], $lines[$index], $lines[$rows[$rank + 1] ?? $index], $sizes[$last] >= self::SIZE + self::PATIENCE)) {
                $starts[] = $index;
                $sizes[] = 0;
                ++$last;
            }
            $sizes[$last] += self::hasAmount($lines[$index]) ? 1 : 0;
        }
        $last = count($starts) - 1;
        if ($merge && $last > 0 && self::joinsPrevious($sizes[$last - 1], $sizes[$last], $last === 1)) {
            array_pop($starts);
        }

        return $starts;
    }

    /**
     * Vrai quand la derniere partie se lit avec la precedente, en une demande.
     *
     * @param bool $only le ticket n'a que ces deux parties
     */
    public static function joinsPrevious(int $previous, int $size, bool $only): bool
    {
        return ($only || $size < self::TAIL) && $previous + $size <= self::SINGLE;
    }

    private static function hasAmount(string $line): bool
    {
        return preg_match(self::AMOUNT, $line) === 1;
    }

    /** Vrai pour une quantite ou un poids avec son seul prix a l'unite (« 0,532 kg x 2,25 EUR/kg »). */
    private static function isUnitPrice(string $line): bool
    {
        return preg_match(self::QUANTITY, $line) === 1 && preg_match_all(self::AMOUNT, $line) < 2;
    }

    /**
     * Vrai quand un nouvel article commence a cette ligne: un libelle avec son prix, ou un libelle dont le prix est sur la
     * ligne suivante, apres une ligne qui porte un prix.
     *
     * @param bool $loose vrai: la ligne d'avant peut aussi etre un code-barres, une precision sans prix ou une quantite avec son prix a l'unite
     */
    private static function startsItem(string $before, string $line, string $after, bool $loose): bool
    {
        if (preg_match(self::NOT_AN_ITEM, $line) === 1 || preg_match(self::LABEL, $line) !== 1 || (!$loose && !self::hasAmount($before))) {
            return false;
        }
        if (!$loose) {
            preg_match_all(self::AMOUNT, $before, $amounts);
            // Le meme montant que la ligne d'avant: peut-etre sa quantite (« 1 x 1,42 »), mal lue.
            if (self::isUnitPrice($before) || str_contains($line, (string) end($amounts[0]))) {
                return false;
            }
        }
        // Un libelle seul au-dessus: le prix de cette ligne est peut-etre le sien.
        if (!self::hasAmount($before) && preg_match(self::LABEL, $before) === 1) {
            return false;
        }

        return self::hasAmount($line) || (self::hasAmount($after) && preg_match(self::LABEL, $after) !== 1 && !self::isUnitPrice($after));
    }
}
