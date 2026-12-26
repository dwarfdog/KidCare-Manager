<?php

namespace App\Service\Course;

use App\Entity\CourseStore;

/**
 * Enseignes et noms de magasins, compares sans tenir compte des accents, des tirets, des espaces ni des
 * majuscules: « Carrefour Marche » et « Carrefour Marché » sont le meme magasin, "AuchanDrive" et "Auchan Drive"
 * la meme chaine.
 *
 * Deux notions a ne pas confondre:
 *  - le magasin: l'hypermarche Auchan et son Drive sont deux magasins (leurs prix peuvent differer);
 *  - l'enseigne, qui sert aux comparaisons et porte le logo: "Auchan" pour les deux.
 */
final class CourseChains
{
    /** Table ecrite a la main: iconv ne translittere pas de la meme facon d'une machine a l'autre. */
    private const ACCENTS = [
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'î' => 'i', 'ï' => 'i', 'í' => 'i',
        'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'ñ' => 'n', 'ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae',
    ];

    /** Nom de l'enseigne: celui de la chaine sans sa mention "Drive". */
    public static function canonical(?string $chain): string
    {
        $chain = trim((string) preg_replace('/\s+/u', ' ', (string) $chain));
        if ($chain === '') {
            return '';
        }
        if (preg_match('/^chrono[\s\-]?drive$/iu', $chain) === 1) {
            // « Chronodrive » est le nom de l'enseigne, pas une enseigne suivie de la mention « Drive ».
            return $chain;
        }
        $base = trim((string) preg_replace(['/[\s\-]*drive$/iu', '/^drive[\s\-]+/iu'], '', $chain));

        return $base !== '' ? $base : $chain;
    }

    /** Cle d'une enseigne: "Auchan", "AUCHAN Drive" et "AuchanDrive" ont la meme. */
    public static function key(?string $chain): string
    {
        return self::fold(self::canonical($chain));
    }

    /** Enseigne d'un magasin, ou son nom quand l'enseigne n'est pas renseignee. */
    public static function of(CourseStore $store, string $storeName): string
    {
        return self::canonical(trim((string) $store->getChain()) !== '' ? $store->getChain() : $storeName);
    }

    /** Texte reduit a ses lettres et chiffres, sans accent ni majuscule. */
    public static function fold(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtr(mb_strtolower($text), self::ACCENTS));
    }

    /**
     * Commune d'un magasin d'apres son nom: ce qui suit le nom de la chaine (« Super U Commune » donne « Commune »).
     * Chaine vide quand le nom ne commence pas par la chaine, ou ne dit rien de plus.
     */
    public static function commune(string $storeName, ?string $chain): string
    {
        $chainKey = self::fold((string) $chain);
        $storeName = trim($storeName);
        if ($chainKey === '' || !str_starts_with(self::fold($storeName), $chainKey)) {
            return '';
        }
        // Parcours du nom jusqu'a la derniere lettre de la chaine.
        $length = mb_strlen($storeName);
        for ($position = 1; $position <= $length; ++$position) {
            if (self::fold(mb_substr($storeName, 0, $position)) === $chainKey) {
                return trim(mb_substr($storeName, $position), " \t-–,·:");
            }
        }

        return '';
    }

    /**
     * Vrai quand deux noms sont les memes, accents, majuscules, tirets et espaces mis a part. Un nom qui en prolonge un
     * autre (« Lidl Commune » et « Lidl Commune Nord ») peut etre un second magasin: il n'est que propose
     * (lookAlike()).
     */
    public static function sameShop(string $nameA, string $nameB): bool
    {
        $a = self::fold($nameA);

        return $a !== '' && $a === self::fold($nameB);
    }

    /**
     * Vrai quand l'un des deux noms prolonge l'autre, dans la meme chaine: une piste a confirmer, jamais une certitude.
     */
    public static function extends(string $nameA, ?string $chainA, string $nameB, ?string $chainB): bool
    {
        $rests = self::rests(self::fold($nameA), self::fold($nameB), $chainA, $chainB);
        if ($rests === null) {
            return false;
        }
        [$short, $long] = strlen($rests[0]) <= strlen($rests[1]) ? $rests : [$rests[1], $rests[0]];

        return strlen($short) >= 5 && str_starts_with($long, $short);
    }

    /** Vrai quand deux noms se ressemblent sans certitude: meme chaine et communes a deux lettres pres. */
    public static function lookAlike(string $nameA, ?string $chainA, string $nameB, ?string $chainB): bool
    {
        $rests = self::rests(self::fold($nameA), self::fold($nameB), $chainA, $chainB);
        if ($rests === null || $rests[0] === '' || $rests[1] === '' || $rests[0] === $rests[1]) {
            return false;
        }

        return levenshtein($rests[0], $rests[1]) <= 2 || str_contains($rests[0], $rests[1]) || str_contains($rests[1], $rests[0]);
    }

    /**
     * Ce qui suit le nom de la chaine dans deux noms de magasin (leur commune). La chaine retenue est la
     * plus longue des deux chaines declarees par laquelle les deux noms commencent: un magasin range
     * sous "Auchan" mais nomme "AuchanDrive Commune" se compare ainsi a un "Auchan Drive".
     * Null quand les noms ne partagent pas de chaine, ou quand un seul des deux est un Drive.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function rests(string $a, string $b, ?string $chainA, ?string $chainB): ?array
    {
        $chains = array_unique(array_filter([self::fold((string) $chainA), self::fold((string) $chainB)], static fn (string $chain): bool => $chain !== ''));
        usort($chains, static fn (string $x, string $y): int => strlen($y) <=> strlen($x));
        foreach ($chains as $chain) {
            if (str_starts_with($a, $chain) && str_starts_with($b, $chain)) {
                $restA = substr($a, strlen($chain));
                $restB = substr($b, strlen($chain));

                return str_starts_with($restA, 'drive') !== str_starts_with($restB, 'drive') ? null : [$restA, $restB];
            }
        }

        return null;
    }
}
