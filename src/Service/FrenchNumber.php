<?php

namespace App\Service;

/**
 * Montants et nombres affiches a la francaise: espace insecable entre les milliers, espace fine insecable devant le
 * symbole, pour qu'un montant ne se coupe jamais en fin de ligne. Meme regle que assets/lib/money-text.js. Les exports
 * CSV et Excel gardent des espaces ordinaires (plain).
 */
final class FrenchNumber
{
    private const THOUSANDS = "\u{00A0}";
    private const BEFORE_SYMBOL = "\u{202F}";
    /** Memes espaces dans assets/lib/money-text.js. */
    private const SPACES = '/[\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u';
    /** Plus grand nombre accepte: celui d'une colonne DECIMAL(10, 2), la plus courte des colonnes de montant. */
    public const MAXIMUM = 99999999.99;

    /** « 1 234,56 »: une valeur absente ou vide vaut zero. */
    public static function decimal(float|int|string|null $value, int $decimals = 2): string
    {
        return number_format((float) $value, $decimals, ',', self::THOUSANDS);
    }

    /** « 1 234,56 € ». */
    public static function money(float|int|string|null $value, int $decimals = 2, string $symbol = '€'): string
    {
        return self::withSymbol(self::decimal($value, $decimals), $symbol);
    }

    /** Un nombre deja ecrit, suivi de son symbole. */
    public static function withSymbol(string $number, string $symbol = '€'): string
    {
        return $number . self::BEFORE_SYMBOL . $symbol;
    }

    /**
     * Le nombre d'une saisie ou d'un montant copie d'une page; null quand le texte n'est pas un nombre. Table de verite:
     * tests/Fixtures/amounts.json, lue aussi par numberText() dans assets/lib/money-text.js.
     *
     * @param bool $percent vrai pour un champ de pourcentage: « % » est accepte a la fin
     */
    public static function parse(mixed $value, bool $percent = false): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        $number = is_string($value) ? self::read($value, $percent) : null;

        return $number !== null && abs((float) $number) <= self::MAXIMUM ? (float) $number : null;
    }

    /**
     * Comme parse(), pour un champ facultatif: null s'il est vide.
     *
     * @throws \InvalidArgumentException un texte illisible, montre dans le message
     */
    public static function typed(mixed $value, bool $percent = false): ?float
    {
        $text = is_scalar($value) ? (string) preg_replace('/^\s+|\s+$/u', '', (string) $value) : '';
        if ($text === '') {
            return null;
        }

        return self::parse($text, $percent) ?? throw new \InvalidArgumentException(self::refusal($text, $percent));
    }

    /** La valeur d'un champ de nombre: « 1234,5 » pour un nombre du serveur, une saisie refusee telle quelle. */
    public static function field(float|int|string|null $value): string
    {
        $text = (string) $value;

        return preg_match('/^-?\d+\.\d+$/D', $text) === 1 ? str_replace('.', ',', $text) : $text;
    }

    /** Pourquoi une saisie est refusee: illisible, ou plus grande que MAXIMUM. */
    public static function refusal(string $text, bool $percent = false): string
    {
        if (self::read($text, $percent) !== null) {
            return sprintf('« %s » est trop grand : le maximum est %s.', mb_substr(trim($text), 0, 40), self::decimal(self::MAXIMUM));
        }

        return sprintf('« %s » n\'est pas un nombre : écrivez par exemple %s.', mb_substr(trim($text), 0, 40), $percent ? '3,5' : '12,50');
    }

    /**
     * Le texte d'un nombre sans milliers ni « € », le point pour decimales; un texte que parse() ne lit pas garde ses
     * lettres.
     */
    public static function canonical(string $text): string
    {
        return self::read($text) ?? str_replace(',', '.', self::withoutThousands(str_replace('€', '', self::compact($text)), false));
    }

    /** Le nombre ecrit avec un point decimal et sans signe « + », ou null. */
    private static function read(string $text, bool $percent = false): ?string
    {
        $text = self::compact($text);
        if ($percent) {
            $text = (string) preg_replace('/%$/', '', $text);
        }
        // « 12€95 »: le symbole tient lieu de virgule; sinon il est au debut ou a la fin.
        $text = preg_match('/^([+-]?[\d ]+)€(\d{2})$/D', $text, $parts) === 1 ? $parts[1] . '.' . $parts[2] : (string) preg_replace('/^€|€$/', '', $text, 1);
        $text = str_replace(',', '.', self::withoutThousands($text));
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/D', $text, $parts) !== 1 || $parts[2] . ($parts[3] ?? '') === '') {
            return null;
        }

        return ($parts[1] === '-' ? '-' : '') . ($parts[2] !== '' ? $parts[2] : '0') . (($parts[3] ?? '') !== '' ? '.' . $parts[3] : '');
    }

    /**
     * Sans espace au bord ni a cote d'un signe ou d'un symbole; les autres deviennent des espaces ordinaires, que seul
     * withoutThousands() retire. Le vrai signe moins (U+2212) vaut un tiret. Un autre caractere invisible reste, et rend
     * le texte illisible.
     */
    private static function compact(string $text): string
    {
        $text = trim(str_replace("\u{2212}", '-', (string) preg_replace(self::SPACES, ' ', $text)), ' ');

        return (string) preg_replace('/ *([€%+-]) */u', '$1', $text);
    }

    /**
     * Sans le signe des milliers: espace, point, virgule ou apostrophe, toujours le meme, devant des groupes de trois
     * chiffres; « 12 95 » garde son espace et reste illisible.
     * Un point ou une virgule ne separe les milliers que si l'autre signe porte des decimales: « 1.234,56 » comme
     * « 1,234.56 », mais ni « 3,50. » ni « 12.5,0 », qui gardent leurs deux signes et sont donc illisibles.
     *
     * @param bool $whole faux: le nombre peut etre suivi d'un texte
     */
    private static function withoutThousands(string $text, bool $whole = true): string
    {
        $grouped = '/^[+-]?[1-9]\d{0,2}(?:([.,])\d{3}(?:\1\d{3})*(?!\1)[.,]\d+|( |\'|’)\d{3}(?:\2\d{3})*(?:[.,]\d+)?)' . ($whole ? '$/D' : '/');
        if (preg_match($grouped, $text, $parts) !== 1) {
            return $text;
        }

        return str_replace($parts[2] ?? $parts[1], '', $parts[0]) . substr($text, strlen($parts[0]));
    }

    /** Le meme texte avec des espaces ordinaires, pour un fichier lu par un tableur. */
    public static function plain(string $text): string
    {
        return str_replace([self::THOUSANDS, self::BEFORE_SYMBOL], ' ', $text);
    }
}
