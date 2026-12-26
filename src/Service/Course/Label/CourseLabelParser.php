<?php

namespace App\Service\Course\Label;

use App\Entity\CourseProduct;
use App\Service\Course\CourseContentParser;

/**
 * Lit une etiquette de rayon (francaise ou allemande) dans les mots trouves par Tesseract avec leur place:
 *  - les prix, y compris « 6 » suivi de « €90 » en petit et en haut, chacun avec ce que l'etiquette en dit (avec ou
 *    sans la carte, ancien prix, prix au kilo);
 *  - le prix de base (« Prix au kg », « Grundpreis », « 1 kg = », « je 100 g »), ramene au kilo ou au litre: il ne
 *    sert qu'a controler les autres;
 *  - le contenu du paquet; la consigne (« zzgl. Pfand »), jamais proposee comme prix.
 * Rien n'est choisi: tous les prix lus sont rendus. Aucune ecriture, aucun appel.
 *
 * @phpstan-type Word array{text: string, left: int, top: int, width: int, height: int, line: string}
 * @phpstan-type Price array{value: float, unit: string, kind: string, sure: bool, size: int}
 * @phpstan-type Content array{count: ?float, each: float, unit: string, quantity: float}
 * @phpstan-type Reading array{prices: list<Price>, content: ?Content, base: ?array{value: float, unit: string}, deposit: ?float, promo: bool}
 */
final class CourseLabelParser
{
    public const MAIN = 'main';
    public const OTHER = 'other';
    public const OLD = 'old';
    public const CARD = 'card';
    public const NO_CARD = 'nocard';
    public const BY_WEIGHT = 'weight';

    private const DEPOSIT = '/pfand|consigne|leergut/u';
    private const NO_CARD_WORDS = '/(?:sans|hors|ohne)\s+(?:la\s+|votre\s+|ma\s+)?[\p{L}\d-]*\s?(?:carte|karte|card)|non[- ]porteurs?/u';
    private const CARD_WORDS = '/carte|karte|card\b|fid[ée]lit[ée]|\bapp\b/u';
    private const OLD_WORDS = '/\bstatt\b|\buvp\b|au lieu de|ancien|avant\b|bisher|barr[ée]/u';
    // Une remise ou une somme versee sur la carte n'est pas un prix.
    private const SAVING_WORDS = '/[ée]conomi|remise|r[ée]duction|cagnott|sparen|gespart|ersparnis|rabatt|cr[ée]dit[ée]|offerts?\b/u';
    private const PROMO_WORDS = '/promo|offre|soldes?\b|aktion|angebot|reduziert|rabatt|remise|r[ée]duction|-\s?\d{1,2}\s?%/u';
    private const AMOUNT = '(?<!\d)(?<!\d[.,])(\d{1,3})\s?[.,]\s?(\d{2})(?![\d%])(?![.,]\d)';
    private const BASE_UNIT = '(kilogramme|kilogramm|kilo|kg|litres?|liter|l|cl|ml|grammes?|gramm|gr|g)\b';

    /**
     * @param list<Word> $words
     *
     * @return Reading
     */
    public static function parse(array $words): array
    {
        $lines = self::lines(self::joinCents($words));
        $prices = [];
        $contents = [];
        $base = null;
        $deposit = null;
        $promo = false;
        $before = null;
        foreach ($lines as $line) {
            $text = $line['text'];
            $promo = $promo || preg_match(self::PROMO_WORDS, $text) === 1;
            [$rest, $found] = self::base($text);
            $base ??= $found;
            preg_match_all('/' . self::AMOUNT . '/u', $rest, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
            $from = 0;
            foreach ($matches as $match) {
                $value = (float) ($match[1][0] . '.' . $match[2][0]);
                $start = $match[0][1];
                $said = substr($rest, $from, $start - $from);
                $from = $start + strlen($match[0][0]);
                // Une ligne qui ne porte que le prix: ce qu'en dit l'etiquette est ecrit juste au-dessus.
                if (preg_match('/\p{L}{2,}/u', $said) !== 1 && $before !== null && $line['top'] - $before['bottom'] < $line['height']) {
                    $said = $before['text'];
                }
                if (preg_match(self::DEPOSIT, $said) === 1) {
                    $deposit ??= $value;
                    continue;
                }
                if ($value <= 0 || preg_match(self::SAVING_WORDS, $said) === 1 || preg_match('/-\s*$/', substr($rest, 0, $start)) === 1) {
                    continue;
                }
                $kind = match (true) {
                    preg_match(self::OLD_WORDS, $said) === 1 => self::OLD,
                    preg_match(self::NO_CARD_WORDS, $said) === 1 => self::NO_CARD,
                    preg_match(self::CARD_WORDS, $said) === 1 => self::CARD,
                    default => self::MAIN,
                };
                $prices[] = ['value' => $value, 'unit' => CourseProduct::UNIT_PIECE, 'kind' => $kind, 'sure' => true, 'size' => self::sizeAt($line, $start)];
            }
            $before = $matches === [] && $found === null ? $line : null;
            $content = $found === null ? self::content($rest) : null;
            if ($content !== null) {
                $contents[] = $content;
            }
        }
        if ($prices === []) {
            $prices = self::withoutComma($lines);
        }
        if ($prices === [] && $base !== null) {
            // Vendu au poids: le seul prix de l'etiquette est celui du kilo ou du litre.
            $prices[] = ['value' => round($base['value'], 2), 'unit' => $base['unit'], 'kind' => self::BY_WEIGHT, 'sure' => true, 'size' => 0];
        }

        return ['prices' => self::ranked($prices), 'content' => $contents[0] ?? null, 'base' => $base, 'deposit' => $deposit, 'promo' => $promo];
    }

    /**
     * Le prix rapporte au contenu, face au prix de base ecrit sur l'etiquette.
     *
     * @param Price                                   $price
     * @param Content|null                            $content
     * @param array{value: float, unit: string}|null $base
     *
     * @return array{computed: float, agrees: bool}|null null quand rien ne se controle
     */
    public static function check(array $price, ?array $content, ?array $base): ?array
    {
        if ($content === null || $base === null || $price['unit'] !== CourseProduct::UNIT_PIECE) {
            return null;
        }
        $large = in_array($content['unit'], [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true);
        $unit = in_array($content['unit'], [CourseProduct::UNIT_KG, CourseProduct::UNIT_G], true) ? CourseProduct::UNIT_KG : CourseProduct::UNIT_L;
        if ($unit !== $base['unit']) {
            return null;
        }
        $computed = $price['value'] / ($large ? $content['quantity'] : $content['quantity'] / 1000);

        // Le prix de base est arrondi au centime, souvent pour 100 g: un ecart de 10 centimes au kilo reste possible.
        return ['computed' => round($computed, 2), 'agrees' => abs($computed - $base['value']) <= max(0.06, $computed * 0.015)];
    }

    /**
     * « 6 » puis « €90 » ou « 90 » en petit, a hauteur du haut du chiffre: 6,90.
     *
     * @param list<Word> $words
     *
     * @return list<Word>
     */
    private static function joinCents(array $words): array
    {
        $joined = [];
        for ($index = 0, $total = count($words); $index < $total; ++$index) {
            $word = $words[$index];
            if (preg_match('/^(\d{1,3})[.,]?$/', $word['text'], $whole) === 1) {
                for ($next = $index + 1; $next < min($total, $index + 3); ++$next) {
                    $cents = $words[$next];
                    $isCents = preg_match('/^[€.,]{0,2}(\d{2})€?$/u', $cents['text'], $part) === 1;
                    $close = abs($cents['left'] - ($word['left'] + $word['width'])) <= $word['height'];
                    $small = $cents['height'] <= 0.75 * $word['height'] && $cents['top'] - $word['top'] <= 0.35 * $word['height'];
                    if ($isCents && $close && ($small || preg_match('/^[€.,]/u', $cents['text']) === 1)) {
                        $right = $cents['left'] + $cents['width'];
                        $word = ['text' => $whole[1] . ',' . $part[1] . ' €', 'width' => $right - $word['left']] + $word;
                        $index = $next;
                        break;
                    }
                    if (preg_match('/^[€|.,]+$/u', $cents['text']) !== 1) {
                        break;
                    }
                }
            } elseif (preg_match('/^(\d{1,3})€(\d{2})$/u', $word['text'], $part) === 1) {
                $word['text'] = $part[1] . ',' . $part[2] . ' €';
            } elseif (preg_match('/^(\d{1,3})[.,][-–—]$/u', $word['text'], $part) === 1) {
                // « 2,- »: un prix rond.
                $word['text'] = $part[1] . ',00 €';
            }
            $joined[] = $word;
        }

        return $joined;
    }

    /**
     * @param list<Word> $words
     *
     * @return list<array{text: string, top: int, bottom: int, height: int, words: list<array{at: int, height: int, word: Word}>}>
     */
    private static function lines(array $words): array
    {
        $lines = [];
        foreach ($words as $word) {
            $key = $word['line'];
            $lines[$key] ??= ['text' => '', 'top' => $word['top'], 'bottom' => 0, 'height' => 0, 'words' => []];
            $line = &$lines[$key];
            $line['text'] .= $line['text'] === '' ? '' : ' ';
            $line['words'][] = ['at' => strlen($line['text']), 'height' => $word['height'], 'word' => $word];
            $line['text'] .= mb_strtolower($word['text']);
            $line['top'] = min($line['top'], $word['top']);
            $line['bottom'] = max($line['bottom'], $word['top'] + $word['height']);
            $line['height'] = max($line['height'], $word['height']);
            unset($line);
        }

        return array_values($lines);
    }

    /** @param array{words: list<array{at: int, height: int, word: Word}>} $line */
    private static function sizeAt(array $line, int $offset): int
    {
        $size = 0;
        foreach ($line['words'] as $word) {
            if ($word['at'] <= $offset) {
                // Un trait de rature allonge la hauteur lue du prix barre, pas la largeur de ses chiffres.
                $size = (int) min($word['height'], 2.2 * $word['word']['width'] / max(1, mb_strlen($word['word']['text'])));
            }
        }

        return $size;
    }

    /**
     * Le prix de base d'une ligne, et ce qui reste de la ligne sans lui.
     *
     * @return array{0: string, 1: array{value: float, unit: string}|null}
     */
    private static function base(string $text): array
    {
        // Tesseract lit souvent le « l » de « 1 l = » comme un 1.
        $text = preg_replace('/(?<!\d)1\s?[1i|!]\s?=/u', '1 l =', $text) ?? $text;
        $amount = self::AMOUNT;
        $patterns = [
            // « 1 kg = 1,98 », « 100 g = 0,75 ».
            '/(?<n>\d{1,4})?\s?' . self::BASE_UNIT . '\s?=\s?€?\s?' . $amount . '\s?€?/u',
            // « Prix au kg : 3,78 € », « Grundpreis je 100 g 0,75 € », « le litre : 9,20 € », « soit le kg 3,78 ».
            '/(?:grundpreis|prix|\bau|\ble|\bpar|\bpour|\bpro|\bje|\bper|€\s?\/)\s*:?\s*(?:au\s|du\s|le\s|je\s|pro\s|\/)?\s?(?<n>\d{1,4})?\s?' . self::BASE_UNIT . '[^\d]{0,30}?' . $amount . '\s?€?/u',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                return self::normalized($text, $match[0], $match['n'] ?? '', $match[2], $match[3] . '.' . $match[4]);
            }
        }
        // « 3,78 € / kg », « 0,75 €/100 g », « 2,99 € le kg », « 1,98 pro kg ».
        if (preg_match('/' . $amount . '\s?(?:€|eur)?\s?(?:\/|\ble\b|\bpro\b|\bje\b|\bpar\b|\bper\b|\bau\b)\s?(?<n>\d{1,4})?\s?' . self::BASE_UNIT . '/u', $text, $match) === 1) {
            return self::normalized($text, $match[0], $match['n'] ?? '', $match[4], $match[1] . '.' . $match[2]);
        }

        return [$text, null];
    }

    /** @return array{0: string, 1: array{value: float, unit: string}|null} */
    private static function normalized(string $text, string $found, string $number, string $unit, string $price): array
    {
        $quantity = (int) $number > 0 ? (int) $number : 1;
        [$family, $factor] = match (true) {
            str_starts_with($unit, 'k') => [CourseProduct::UNIT_KG, 1.0],
            $unit === 'cl' => [CourseProduct::UNIT_L, 100.0],
            $unit === 'ml' => [CourseProduct::UNIT_L, 1000.0],
            str_starts_with($unit, 'l') => [CourseProduct::UNIT_L, 1.0],
            default => [CourseProduct::UNIT_KG, 1000.0],
        };
        $rest = str_replace($found, ' ', $text);

        return [$rest, ['value' => round((float) $price * $factor / $quantity, 2), 'unit' => $family]];
    }

    /**
     * Le contenu ecrit sur une ligne: « 500 g », « 6 x 1,5 l », « 33 cl x 6 ».
     *
     * @return Content|null
     */
    public static function content(string $text): ?array
    {
        // « 1,5 | Flasche »: le « l » lu comme une barre.
        $text = preg_replace('/(\d)\s?\|(?=\s|$)/u', '$1 l', $text) ?? $text;
        $read = CourseContentParser::parse($text);
        if ($read === null || $read['unit'] === CourseProduct::UNIT_PIECE) {
            return null;
        }
        $count = null;
        if (preg_match('/(?<![\d.,])(\d{1,3})\s?[x×*]\s?\d/u', $text, $match) === 1 || preg_match('/\d\s?(?:kg|gr|g|cl|ml|l)\s?[x×*]\s?(\d{1,3})(?!\d)/u', $text, $match) === 1) {
            $count = (int) $match[1] > 1 ? (float) $match[1] : null;
        }

        return ['count' => $count, 'each' => round($read['quantity'] / ($count ?? 1.0), 3), 'unit' => $read['unit'], 'quantity' => $read['quantity']];
    }

    /**
     * « 189 » en tres grand, sans virgule lue: 1,89 est montre, avec le doute dit a cote.
     *
     * @param list<array{text: string, top: int, bottom: int, height: int, words: list<array{at: int, height: int, word: Word}>}> $lines
     *
     * @return list<Price>
     */
    private static function withoutComma(array $lines): array
    {
        $heights = [];
        foreach ($lines as $line) {
            foreach ($line['words'] as $word) {
                $heights[] = $word['height'];
            }
        }
        sort($heights);
        $usual = $heights === [] ? 0 : $heights[intdiv(count($heights) - 1, 2)];
        $prices = [];
        foreach ($lines as $line) {
            foreach ($line['words'] as $word) {
                if ($word['height'] >= 1.6 * $usual && preg_match('/^(\d{1,2})(\d{2})€?$/u', $word['word']['text'], $match) === 1 && preg_match(self::DEPOSIT, $line['text']) !== 1) {
                    $prices[] = ['value' => (float) ($match[1] . '.' . $match[2]), 'unit' => CourseProduct::UNIT_PIECE, 'kind' => self::MAIN, 'sure' => false, 'size' => $word['height']];
                }
            }
        }

        return $prices;
    }

    /**
     * Les prix, sans doublon, le plus gros caractere d'abord.
     *
     * Quand l'etiquette ne dit rien de deux prix, le plus petit caractere est dit « autre prix »: l'analyse ne
     * determine pas s'il est barre.
     *
     * @param list<Price> $prices
     *
     * @return list<Price>
     */
    private static function ranked(array $prices): array
    {
        usort($prices, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);
        $kept = [];
        $main = false;
        foreach ($prices as $price) {
            if ($price['kind'] === self::MAIN && $main) {
                $price['kind'] = self::OTHER;
            }
            $main = $main || $price['kind'] === self::MAIN;
            foreach ($kept as $other) {
                if (abs($other['value'] - $price['value']) < 0.005 && $other['unit'] === $price['unit']) {
                    continue 2;
                }
            }
            $kept[] = $price;
        }

        return array_slice($kept, 0, 6);
    }
}
