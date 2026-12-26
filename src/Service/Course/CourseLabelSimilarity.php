<?php

namespace App\Service\Course;

/**
 * Ressemblance de deux libelles de ticket, sans aucune IA. Un meme article ne s'ecrit jamais deux fois
 * pareil: la lecture optique confond des lettres (« GT YORRE » pour « ST YORRE »), les enseignes abregent
 * (« GAZEU.. », « KLC.Mandeln gemahl »), collent ou separent les mots (« VOLLMILCH SCHOKOLADE »), ecrivent
 * la taille de dix facons (« 1,5L », « 150CL », « 6X1.15L »).
 *
 * Regles:
 *  - la taille est lue a part (nombre d'unites et contenu total) et retiree du texte: deux tailles connues
 *    et differentes (« 6X50CL » et « 1,5L », « X4 » et « X8 ») ne se ressemblent jamais, quel que soit le
 *    texte; une taille connue d'un seul cote ne dit rien;
 *  - un nombre qui n'est pas une taille (« T55 », « 30% ») distingue deux articles: deux libelles qui en
 *    portent de differents ne depassent pas 0,5;
 *  - les mots se comparent un a un, dans n'importe quel ordre: egaux, l'un debut de l'autre (abreviation,
 *    libelle tronque), ou a une lettre pres (deux lettres pour un mot de 9 lettres et plus);
 *  - les deux libelles se comparent aussi d'un bloc, espaces retires, a une ou deux lettres pres: c'est ce
 *    qui retrouve une lettre mal lue dans un mot court, ou deux mots colles;
 *  - sous 4 lettres utiles, rien n'est rapproche par ressemblance.
 *
 * La note va de 0 (rien de commun) a 1 (memes mots). Les seuils qui en font une preselection ou une simple
 * proposition sont dans App\Service\Course\CourseProductMatcher.
 */
final class CourseLabelSimilarity
{
    public const SIZES_SAME = 'same';
    public const SIZES_DIFFERENT = 'different';
    public const SIZES_UNKNOWN = 'unknown';

    /** Unites de contenu: famille, et facteur vers le gramme ou le millilitre. */
    private const UNITS = ['kg' => ['mass', 1000.0], 'gr' => ['mass', 1.0], 'g' => ['mass', 1.0], 'l' => ['volume', 1000.0], 'cl' => ['volume', 10.0], 'ml' => ['volume', 1.0]];

    /** Chiffres que la lecture optique met a la place d'une lettre. */
    private const DIGIT_FOR_LETTER = ['0' => 'o', '1' => 'i', '5' => 's', '8' => 'b'];

    private const LETTERS = [
        'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss', '×' => 'x',
    ];

    /**
     * Un libelle decoupe pour etre compare: a calculer une fois par libelle, pas une fois par comparaison.
     *
     * @return array{tokens: list<string>, numbers: list<string>, compact: string, weight: int, measure: ?array{count: ?float, total: ?float, family: ?string}, keys: array<string, true>}
     */
    public static function parse(string $label): array
    {
        $text = strtr(mb_strtolower($label), self::LETTERS);
        $plain = \Normalizer::normalize($text, \Normalizer::FORM_D);
        $text = preg_replace('/\p{M}+/u', '', is_string($plain) ? $plain : $text) ?? $text;
        [$text, $measure] = self::takeMeasure($text);

        $tokens = [];
        $numbers = [];
        foreach (preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $digits = preg_match_all('/\d/', $token);
            $letters = strlen($token) - $digits;
            if ($digits === 1 && $letters >= 3) {
                // Un seul chiffre dans un mot (« Y0RRE »): la lecture optique l'a mis pour une lettre.
                $folded = strtr($token, self::DIGIT_FOR_LETTER);
                $digits = preg_match('/\d/', $folded);
                $token = $folded;
            }
            if ($digits > 0) {
                $numbers[] = $token;
            } elseif (strlen($token) >= 2) {
                $tokens[] = $token;
            }
        }
        sort($numbers);
        $compact = implode('', $tokens);
        // Les mots les plus longs d'abord: c'est l'ordre dans lequel ils sont apparies (text()).
        usort($tokens, static fn (string $x, string $y): int => strlen($y) <=> strlen($x));
        // Cles de tri rapide: deux libelles sans aucune cle commune ne sont pas compares.
        $keys = [];
        foreach ($tokens as $token) {
            if (strlen($token) >= 3) {
                $keys[substr($token, 0, 3)] = true;
            }
        }
        if (strlen($compact) >= 6) {
            $keys['^' . substr($compact, 0, 4)] = true;
            $keys['$' . substr($compact, -4)] = true;
        }

        return ['tokens' => $tokens, 'numbers' => array_values(array_unique($numbers)), 'compact' => $compact, 'weight' => strlen($compact), 'measure' => $measure, 'keys' => $keys];
    }

    /**
     * Le meme decoupage, avec une taille donnee d'ailleurs (le contenu de la fiche d'un article) au lieu de
     * celle lue dans le texte.
     *
     * @param array{quantity: float, unit: string}|null $content contenu total du paquet
     *
     * @return array{tokens: list<string>, numbers: list<string>, compact: string, weight: int, measure: ?array{count: ?float, total: ?float, family: ?string}, keys: array<string, true>}
     */
    public static function parseWith(string $text, ?float $count, ?array $content): array
    {
        $parsed = self::parse($text);
        $unit = $content !== null ? (self::UNITS[$content['unit']] ?? null) : null;
        $count = $count !== null && $count > 0 ? $count : null;
        if ($unit !== null || $count !== null) {
            $parsed['measure'] = ['count' => $count, 'total' => $unit !== null ? round($content['quantity'] * $unit[1], 3) : null, 'family' => $unit[0] ?? null];
        }

        return $parsed;
    }

    public static function score(string $a, string $b): float
    {
        return self::compare(self::parse($a), self::parse($b))['score'];
    }

    /**
     * @param array{tokens: list<string>, numbers: list<string>, compact: string, weight: int, measure: ?array{count: ?float, total: ?float, family: ?string}, keys: array<string, true>} $a
     * @param array{tokens: list<string>, numbers: list<string>, compact: string, weight: int, measure: ?array{count: ?float, total: ?float, family: ?string}, keys: array<string, true>} $b
     *
     * @return array{score: float, text: float, sizes: string} score: la note retenue (0 quand les tailles different); text: la ressemblance du texte seul
     */
    public static function compare(array $a, array $b): array
    {
        $sizes = self::sizes($a['measure'], $b['measure']);
        $text = self::text($a, $b);
        if ($a['numbers'] !== [] && $b['numbers'] !== [] && $a['numbers'] !== $b['numbers']) {
            $text = min($text, 0.5);
        }

        return ['score' => $sizes === self::SIZES_DIFFERENT ? 0.0 : $text, 'text' => $text, 'sizes' => $sizes];
    }

    /** Vrai quand deux libelles decoupes meritent d'etre compares (au moins une cle commune). */
    public static function near(array $a, array $b): bool
    {
        return $a['compact'] === $b['compact'] || array_intersect_key($a['keys'], $b['keys']) !== [];
    }

    /**
     * @param array{count: ?float, total: ?float, family: ?string}|null $a
     * @param array{count: ?float, total: ?float, family: ?string}|null $b
     */
    public static function sizes(?array $a, ?array $b): string
    {
        if ($a === null || $b === null) {
            return self::SIZES_UNKNOWN;
        }
        $counts = $a['count'] !== null && $b['count'] !== null;
        if ($counts && abs($a['count'] - $b['count']) >= 0.0005) {
            return self::SIZES_DIFFERENT;
        }
        if ($a['total'] !== null && $b['total'] !== null) {
            return $a['family'] === $b['family'] && abs($a['total'] - $b['total']) <= 0.01 * max($a['total'], $b['total']) ? self::SIZES_SAME : self::SIZES_DIFFERENT;
        }
        if ($a['total'] === null && $b['total'] === null) {
            return self::SIZES_SAME;
        }
        // Un lot (« X6 ») face a un contenu seul (« 1,15L »): meme taille seulement si le contenu est celui d'un lot du
        // meme nombre.
        return $counts ? self::SIZES_SAME : self::SIZES_DIFFERENT;
    }

    /**
     * Lit la taille ecrite dans un libelle et la retire du texte.
     *
     * @return array{0: string, 1: ?array{count: ?float, total: ?float, family: ?string}}
     */
    private static function takeMeasure(string $text): array
    {
        // « 1.000 g »: en grammes ou en millilitres, un point suivi de trois chiffres separe les milliers.
        $text = preg_replace('/(?<![\d.,])([1-9])\.(\d{3})(?=\s?(?:gr|g|ml)(?![a-z]))/', '$1$2', $text) ?? $text;
        $number = static fn (string $value): float => (float) str_replace(',', '.', $value);
        $size = '(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)(?![a-z0-9])';
        $patterns = [
            // « 6x1,15l », « 16 x 125 g »: un lot de n contenants.
            'pack' => '/(?<![\d.,a-z])(?<count>\d{1,3})\s?[x*]\s?' . $size . '/',
            // « 33cl x6 »: le contenu d'un contenant, puis leur nombre.
            'reverse' => '/(?<![\d.,a-z])' . $size . '\s?[x*]\s?(?<count>\d{1,3})(?![\d.,a-z])/',
            // « x3 900g »: le nombre, puis le poids total du lot.
            'total' => '/(?<![a-z\d])x\s?(?<count>\d{1,3})\s+' . $size . '/',
            'single' => '/(?<![\d.,a-z])' . $size . '/',
            // « x10 »: un lot de n pieces.
            'count' => '/(?<![a-z\d])x\s?(?<count>\d{1,3})(?![\d.,a-z])/',
        ];
        foreach ($patterns as $kind => $pattern) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $count = isset($m['count']) && $m['count'][0] !== '' ? (float) $m['count'][0] : null;
            if ($kind === 'count' || $kind === 'reverse') {
                if ($count === null || $count < 2) {
                    continue;
                }
            }
            $total = null;
            $family = null;
            if (isset($m['unit'])) {
                [$family, $factor] = self::UNITS[$m['unit'][0]];
                $each = $number($m['size'][0]) * $factor;
                if ($each <= 0) {
                    continue;
                }
                $total = round(in_array($kind, ['pack', 'reverse'], true) ? $each * (float) $count : $each, 3);
            }
            $rest = substr($text, 0, $m[0][1]) . ' ' . substr($text, $m[0][1] + strlen($m[0][0]));

            return [$rest, ['count' => $count !== null && $count > 0 ? $count : null, 'total' => $total, 'family' => $family]];
        }

        return [$text, null];
    }

    private static function text(array $a, array $b): float
    {
        if ($a['compact'] === '' || $b['compact'] === '') {
            return 0.0;
        }
        if ($a['compact'] === $b['compact']) {
            return 1.0;
        }
        if ($a['weight'] < 4 || $b['weight'] < 4) {
            return 0.0;
        }

        // Mot a mot, dans n'importe quel ordre: chaque mot du premier prend le mot libre du second qui lui ressemble le
        // plus.
        $left = $a['tokens'];
        $free = $b['tokens'];
        $matched = 0.0;
        foreach ($left as $token) {
            $best = 0.0;
            $bestIndex = null;
            foreach ($free as $index => $other) {
                $similarity = self::word($token, $other);
                if ($similarity > $best) {
                    $best = $similarity;
                    $bestIndex = $index;
                }
            }
            if ($bestIndex !== null && $best >= 0.75) {
                $matched += $best * (strlen($token) + strlen($free[$bestIndex]));
                unset($free[$bestIndex]);
            }
        }
        $words = $matched / ($a['weight'] + $b['weight']);

        // D'un bloc, espaces retires: une lettre mal lue, deux mots colles.
        $block = 0.0;
        $longest = max($a['weight'], $b['weight']);
        if (min($a['weight'], $b['weight']) >= 6 && abs($a['weight'] - $b['weight']) <= 2 && $longest <= 255) {
            $distance = levenshtein($a['compact'], $b['compact']);
            if ($distance <= max(1, intdiv($longest, 7))) {
                $block = 1.0 - $distance / $longest;
            }
        }

        return round(max($words, $block), 4);
    }

    /** Ressemblance de deux mots: 1 egaux, 0,92 l'un debut de l'autre, moins a une ou deux lettres pres, 0 sinon. */
    private static function word(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        [$short, $long] = strlen($a) <= strlen($b) ? [$a, $b] : [$b, $a];
        if (str_starts_with($long, $short) && (strlen($short) >= 4 || (strlen($short) === 3 && strlen($long) <= 6))) {
            return 0.92;
        }
        $length = strlen($long);
        if ($length < 5 || $length - strlen($short) > 2) {
            return 0.0;
        }
        $distance = levenshtein($a, $b);

        return $distance <= ($length >= 9 ? 2 : 1) ? 1.0 - $distance / $length : 0.0;
    }
}
