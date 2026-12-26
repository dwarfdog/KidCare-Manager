<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;

/**
 * Seule regle qui dit qu'un libelle de ticket est une consigne (Pfand, Einwegpfand, « 6 x 0,25 PFAND », Consigne...),
 * pour tous les lecteurs de tickets, ceux decrits par l'utilisateur compris, et pour app:courses:repair-deposits.
 * Une consigne payee n'est ni un article, ni une part du prix d'un article.
 */
final class CourseDepositRule
{
    /** Mots qui nomment une consigne, meme colles a un autre (« Einwegpfand », « Pfandartikel », « Leergutbon »). */
    private const DEPOSIT = '/pfand|leergut|(?<![a-z])(?:de)?consignes?(?![a-z])/';

    /** Un produit qui parle de consigne sans en etre une. */
    private const NOT = '/pfandfrei|pfandlos|ohne\s+pfand|sans\s+consigne|non\s+consigne/';

    /** Ce qui peut accompagner le mot sans nommer un article: contenant, quantite, retour. */
    private const AROUND = [
        'dpg', 'ew', 'mw', 'einweg', 'mehrweg', 'flasche', 'flaschen', 'fl', 'dose', 'dosen', 'kasten', 'kiste', 'kisten', 'glas', 'pet', 'artikel', 'betrag',
        'zzgl', 'plus', 'je', 'stk', 'st', 'stck', 'stuck', 'x', 'eur', 'euro', 'cl', 'l', 'ml', 'bon', 'ruckgabe', 'ruckgeld', 'rucknahme', 'leer', 'retour', 'automat',
        'verre', 'bouteille', 'bouteilles', 'btl', 'bte', 'canette', 'canettes', 'casier', 'casiers', 'caisse', 'emballage', 'emballages', 'payee', 'rendue', 'rendues', 'de', 'des', 'sur', 'la', 'le', 'a', 'b', 'et', 'und',
    ];

    /**
     * Le libelle ne dit rien d'autre qu'une consigne: le mot n'est accompagne que de mots de contenant, de nombres et
     * de prix. Un libelle qui commence par le mot mais dit autre chose (« Pfand Cola ») n'en est pas: voir reads().
     */
    public static function matches(string $label): bool
    {
        $folded = self::fold($label);
        if (preg_match(self::NOT, $folded) === 1) {
            return false;
        }
        if (preg_match('/^[^a-z]*(?:einweg|mehrweg)[\s-]*(?:flaschen?|dosen?|gebinde|glas|pet)?[^a-z]*$/', $folded) === 1) {
            return true;
        }

        return preg_match(self::DEPOSIT, $folded) === 1 && self::others($folded) === [];
    }

    /**
     * Le libelle porte un mot de consigne, mais aussi autre chose (« COLA PFAND », « Pfand Cola »): la ligne est a
     * verifier.
     */
    public static function mentions(string $label): bool
    {
        return !self::matches($label) && preg_match('/pfand|leergut|(?<![a-z])(?:de)?consign/', self::fold($label)) === 1;
    }

    /**
     * Ce que lisent les lecteurs de tickets: la regle ci-dessus, et un libelle qui commence par le mot (« Pfand Cola
     * 0,25 »): la relecture montre la ligne a l'utilisateur.
     */
    public static function reads(string $label): bool
    {
        return self::matches($label) || (preg_match(self::NOT, self::fold($label)) !== 1 && preg_match('/^[^a-z]*(?:pfand|leergut|(?:einweg|mehrweg)pfand|(?:retour\s+|de)?consignes?(?![a-z]))/', self::fold($label)) === 1);
    }

    /**
     * Les lignes de consigne payee qu'un lecteur a prises pour des articles redeviennent des consignes. Le montant lu
     * ne change pas; « 6 x 0,25 PFAND » donne la quantite et le prix a l'unite, et le montant quand la ligne n'en porte pas
     * d'autre. Les chiffres imprimes sont gardes: la ligne est a verifier quand ils ne redonnent pas le montant, ou quand
     * il est calcule.
     */
    public static function mark(CourseParsedReceipt $receipt): CourseParsedReceipt
    {
        $lines = array_map(static function (CourseParsedLine $line): CourseParsedLine {
            $paid = $line->lineTotal > 0;
            if (!in_array($line->kind, [CourseReceiptLine::KIND_PRODUCT, CourseReceiptLine::KIND_DEPOSIT], true) || $line->discount >= 0.005 || $line->lineTotal < 0 || !self::reads($line->rawLabel)) {
                return $line;
            }
            $counted = $line->quantity <= 1.0 ? self::counted($line->rawLabel) : null;
            if (!$paid && $counted === null) {
                return $line;
            }
            $total = $paid ? $line->lineTotal : round($counted['count'] * $counted['price'], 2);
            $quantity = $counted !== null && $counted['count'] > 0 ? (float) $counted['count'] : $line->quantity;
            $price = $counted !== null && $counted['count'] > 0 ? $counted['price'] : $line->unitPrice;
            $fits = $paid && ($price === null || CourseParsedLine::multiplies($quantity, CourseProduct::UNIT_PIECE, $price, $total));

            return new CourseParsedLine($line->rawLabel, $quantity, CourseProduct::UNIT_PIECE, $price ?? ($quantity > 0 ? round($total / $quantity, 4) : null), $total, $fits || $line->confidence === CourseReceiptLine::CONFIDENCE_LOW ? $line->confidence : CourseReceiptLine::CONFIDENCE_MEDIUM, 0.0, CourseReceiptLine::KIND_DEPOSIT);
        }, $receipt->lines);

        return new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $receipt->total, $lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, $receipt->warnings);
    }

    /**
     * « 6 x 0,25 » ou « 0,25 x 6 » ecrit dans le libelle.
     *
     * @return array{count: int, price: float}|null
     */
    public static function counted(string $label): ?array
    {
        if (preg_match('/(?<![\d.,])(\d{1,3})\s*[x×*]\s*(\d{1,3}[.,]\d{2})(?!\d)/iu', $label, $m) === 1) {
            return ['count' => (int) $m[1], 'price' => (float) str_replace(',', '.', $m[2])];
        }
        if (preg_match('/(?<!\d)(\d{1,3}[.,]\d{2})\s*[x×*]\s*(\d{1,3})(?![\d.,])/iu', $label, $m) === 1) {
            return ['count' => (int) $m[2], 'price' => (float) str_replace(',', '.', $m[1])];
        }

        return null;
    }

    /** @return list<string> les mots du libelle qui ne sont ni la consigne ni ce qui l'accompagne */
    private static function others(string $folded): array
    {
        preg_match_all('/[a-z]+/', $folded, $words);

        return array_values(array_filter($words[0], static function (string $word): bool {
            // « einwegpfand », « pfandflaschen », « leergutbon »: ce qui reste une fois le mot retire.
            $rest = preg_replace('/pfand|leergut|einweg|mehrweg|^(?:de)?consignes?$/', '', $word) ?? $word;

            return $rest !== '' && !in_array($rest, self::AROUND, true);
        }));
    }

    private static function fold(string $label): string
    {
        return strtr(mb_strtolower($label), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
    }
}
