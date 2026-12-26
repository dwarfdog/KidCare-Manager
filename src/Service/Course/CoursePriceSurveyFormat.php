<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\User;

/**
 * Ce que le fichier du releve de prix (.xlsx) porte de technique, partage par celui qui l'ecrit
 * (CoursePriceSurveyBuilder) et celui qui le relit (CoursePriceSurveyReader).
 *
 * Tout est dans une ligne et une colonne masquees de la feuille: elles suivent les cellules quand un tableur
 * enregistre, insere ou deplace des lignes et des colonnes.
 *  - croisement de la ligne et de la colonne masquees: MARKER|version|compte|nombre d'articles|nombre de magasins|date;
 *  - en tete des colonnes d'un magasin: « old|magasin », « info|magasin », « new|magasin|rang|controle »;
 *  - au debut de la ligne d'un article: « article|unite|rang|controle ».
 * Le controle resume l'identifiant et le texte visible: il revele un texte qui n'est plus en face de son
 * identifiant. Ce n'est pas une securite: chaque identifiant est reverifie pour le compte a l'import.
 */
final class CoursePriceSurveyFormat
{
    public const MARKER = 'MAISONNEE-RELEVE';
    public const VERSION = '1';
    public const ROW_STORE = 'MAGASIN';
    public const ROW_DATE = 'DATE';
    public const ROW_HEADINGS = 'TITRES';
    public const UNITS = [CourseProduct::UNIT_PIECE, CourseProduct::UNIT_KG, CourseProduct::UNIT_L];

    public static function account(User $user): string
    {
        return substr(hash('sha256', self::MARKER . '|' . $user->getPublicId()), 0, 16);
    }

    public static function check(string $id, string $detail, string $visible): string
    {
        return substr(sha1($id . '|' . $detail . '|' . trim((string) preg_replace('/\s+/u', ' ', $visible))), 0, 10);
    }

    /** Unite dans laquelle le prix se note: un article vendu au gramme se note au kilo, au millilitre au litre. */
    public static function unit(string $unit): string
    {
        return match ($unit) {
            CourseProduct::UNIT_KG, CourseProduct::UNIT_G => CourseProduct::UNIT_KG,
            CourseProduct::UNIT_L, CourseProduct::UNIT_ML => CourseProduct::UNIT_L,
            default => CourseProduct::UNIT_PIECE,
        };
    }

    /** Le prix d'une unite de vente, dans l'unite ou il se note (voir unit()). */
    public static function price(float $price, string $unit): float
    {
        return in_array($unit, [CourseProduct::UNIT_G, CourseProduct::UNIT_ML], true) ? $price * 1000 : $price;
    }

    public static function unitText(string $unit): string
    {
        return match ($unit) {
            CourseProduct::UNIT_KG => 'le kg',
            CourseProduct::UNIT_L => 'le litre',
            default => 'la pièce',
        };
    }

    /**
     * Ce qui a ete deplace: les elements hors de la plus longue suite restee dans l'ordre.
     *
     * @param array<int, int> $ranks rang d'origine de chaque element, dans l'ordre du fichier
     *
     * @return array<int, true> cles des elements deplaces
     */
    public static function moved(array $ranks): array
    {
        $tails = [];
        $previous = [];
        foreach ($ranks as $key => $rank) {
            $low = 0;
            $high = count($tails);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                $ranks[$tails[$middle]] < $rank ? $low = $middle + 1 : $high = $middle;
            }
            $previous[$key] = $low > 0 ? $tails[$low - 1] : null;
            $tails[$low] = $key;
        }
        $moved = array_fill_keys(array_keys($ranks), true);
        for ($key = $tails !== [] ? $tails[count($tails) - 1] : null; $key !== null; $key = $previous[$key]) {
            unset($moved[$key]);
        }

        return $moved;
    }
}
