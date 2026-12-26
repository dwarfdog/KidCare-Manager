<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseSettings;

/**
 * Grille unique des tarifs de Claude dans l'application: cout d'une demande, et prix affiches a cote de
 * chaque modele dans les reglages. Prix publics d'Anthropic releves le 23/12/2026, en dollars. Ils
 * servent au budget et a l'affichage; la facture d'Anthropic fait foi.
 */
final class CourseAiPricing
{
    /**
     * Dollars par million de jetons: envoyes, recus, relus en cache. Les trois derniers modeles ne sont pas
     * proposes: ils figurent ici parce qu'une demande peut etre servie par un modele de repli (leur prix de
     * relecture en cache est le dixieme habituel du prix d'envoi).
     */
    private const PRICES = [
        'claude-opus-5-6' => [4.00, 20.00, 0.20],
        'claude-sonnet-5-6' => [2.00, 10.00, 0.10],
        'claude-opus-5-5' => [4.00, 20.00, 0.20],
        'claude-sonnet-5-5' => [2.00, 10.00, 0.10],
        'claude-haiku-5-5' => [0.10, 0.50, 0.01],
        'claude-fable-5-2' => [8.00, 40.00, 0.20],
        'claude-fable-5-1' => [10.00, 50.00, 0.25],
        'claude-opus-5' => [5.00, 25.00, 0.50],
        'claude-opus-4-8' => [5.00, 25.00, 0.50],
        'claude-sonnet-5' => [2.00, 10.00, 0.20],
    ];

    /** Haiku 5.5 passe a un tarif plus haut au-dela de 100 000 jetons envoyes: envoyes, recus, relus en cache. */
    private const HAIKU_LONG = [0.50, 2.50, 0.05];
    private const HAIKU_LONG_FROM = 100_000;

    /** Prix d'une recherche sur le web, en dollars (10 dollars les 1 000). */
    private const WEB_SEARCH = 0.01;

    /**
     * Part du prix ordinaire que coute une demande envoyee par lot (Message Batches): tous ses jetons, cache compris.
     */
    private const BATCH = 0.5;

    /**
     * Pour le calcul d'un cout maximal: jetons comptes pour une image, pour les resultats d'une recherche et pour une
     * page ouverte.
     */
    public const IMAGE_TOKENS = 5_000;
    public const SEARCH_TOKENS = 10_000;
    public const FETCH_TOKENS = 6_000;
    /**
     * Allers-retours qu'une recherche sur le web fait chez Anthropic avant de rendre la main (limite par defaut du
     * service).
     */
    private const SERVER_LOOPS = 10;

    /**
     * Le plus cher des modeles de repli permis par Anthropic (Opus 5.6: Opus 5.5, Opus 5 ou Opus 4.8; Sonnet 5.6:
     * Sonnet 5.5 ou Sonnet 5): s'il est plus cher que le modele demande, c'est son prix qui sert au cout maximal.
     */
    private const FALLBACKS = [
        'claude-opus-5-6' => 'claude-opus-4-8',
        'claude-sonnet-5-6' => 'claude-sonnet-5',
        'claude-opus-5-5' => 'claude-opus-4-8',
        'claude-sonnet-5-5' => 'claude-sonnet-5',
    ];

    /** Une phrase par modele propose, pour aider a choisir. */
    private const NOTES = [
        'claude-opus-5-6' => 'Le modèle par défaut, plus sûr que Sonnet et Haiku sur les tickets difficiles, au même prix qu\'Opus 5.5. Anthropic y garde les demandes 30 jours : un compte réglé sans conservation des données est refusé.',
        'claude-sonnet-5-6' => 'La version la plus récente de Sonnet, au même prix que Sonnet 5.5 : deux fois moins cher qu\'Opus.',
        'claude-opus-5-5' => 'La version précédente d\'Opus, plus sûre que Sonnet et Haiku sur les tickets difficiles.',
        'claude-sonnet-5-5' => 'Deux fois moins cher qu\'Opus, un peu moins sûr sur les tickets difficiles.',
        'claude-haiku-5-5' => 'Le moins cher, pour des tickets nets et courts.',
        'claude-fable-5-2' => 'Le plus capable, deux fois le prix d\'Opus.',
        'claude-fable-5-1' => 'La version précédente de Fable, plus chère que Fable 5.2.',
    ];

    /**
     * @param array{model: string, inputTokens: int, outputTokens: int, cachedTokens?: int, cacheWriteTokens?: int, webSearches?: int} $response
     * @param bool $byBatch demande envoyee par lot: moitie prix
     */
    public static function cost(array $response, bool $byBatch = false): float
    {
        return round(self::exactCost($response, $byBatch), 4);
    }

    /**
     * Le meme cout sans arrondi, pour additionner les tours d'une demande: le tarif de Haiku depend de la longueur de
     * chaque tour, pas de leur somme.
     *
     * @param array{model: string, inputTokens: int, outputTokens: int, cachedTokens?: int, cacheWriteTokens?: int, webSearches?: int} $response
     */
    public static function exactCost(array $response, bool $byBatch = false): float
    {
        [$input, $output, $cached] = self::rates((string) $response['model'], (int) $response['inputTokens'] + (int) ($response['cachedTokens'] ?? 0) + (int) ($response['cacheWriteTokens'] ?? 0));

        return ($byBatch ? self::BATCH : 1) * ((int) $response['inputTokens'] * $input + (int) ($response['cacheWriteTokens'] ?? 0) * $input * 1.25 + (int) ($response['cachedTokens'] ?? 0) * $cached + (int) $response['outputTokens'] * $output) / 1_000_000 + (int) ($response['webSearches'] ?? 0) * self::WEB_SEARCH;
    }

    /**
     * Ce que le cache d'Anthropic a fait gagner sur une demande, en dollars: ce que ses jetons relus et ecrits auraient
     * coute au prix d'envoi ordinaire, moins ce qu'ils ont coute. Negatif quand elle a ecrit sans assez relire.
     *
     * Le tarif long de Haiku se juge a chaque tour, et une demande n'enregistre que la somme de ses tours. Son cout
     * enregistre dit quelle part a ete facturee au tarif long, cinq fois le tarif court: 0 quand tous les tours sont
     * courts, 1 quand tous sont longs, une part entre les deux quand ils sont melanges (le gain est alors une
     * estimation).
     *
     * @param int        $inputTokens tous les jetons envoyes, relus et ecrits en cache compris
     * @param float|null $cost        cout enregistre de la demande; null: le tarif suit $inputTokens
     */
    public static function cacheSaving(string $model, int $inputTokens, int $cachedTokens, int $cacheWriteTokens, bool $byBatch = false, ?float $cost = null, int $outputTokens = 0, int $webSearches = 0): float
    {
        [$input, , $cached] = self::rates($model, $cost === null ? $inputTokens : 0);
        $long = 0.0;
        if ($cost !== null && $inputTokens > self::HAIKU_LONG_FROM && self::rates($model, $inputTokens) === self::HAIKU_LONG) {
            [, $output] = self::rates($model, 0);
            $short = ($byBatch ? self::BATCH : 1) * (($inputTokens - $cachedTokens - $cacheWriteTokens) * $input + $cacheWriteTokens * $input * 1.25 + $cachedTokens * $cached + $outputTokens * $output) / 1_000_000;
            $long = $short > 0 ? max(0.0, min(1.0, (($cost - $webSearches * self::WEB_SEARCH) / $short - 1) / 4)) : 0.0;
        }

        return ($byBatch ? self::BATCH : 1) * (1 + 4 * $long) * ($cachedTokens * ($input - $cached) - $cacheWriteTokens * $input * 0.25) / 1_000_000;
    }

    /** Majorant du nombre de jetons d'un texte (un jeton pour deux octets: aucun texte n'en compte autant). */
    public static function tokens(string $text): int
    {
        return (int) ceil(strlen($text) / 2);
    }

    /**
     * Cout maximal d'un tour de demande, reserve sur le budget avant l'appel: tout ce qui est envoye au prix
     * d'une ecriture en cache, la reponse a sa longueur maximale, toutes les recherches permises. Les pages
     * et resultats de recherche lus par Claude sont comptes au forfait (SEARCH_TOKENS, FETCH_TOKENS), au prix
     * d'une ecriture en cache eux aussi: Anthropic les y met de lui-meme pendant la demande.
     *
     * Pour une recherche sur le web, c'est une « estimation haute », pas un maximum absolu: s'y ajoute ce que Claude
     * relit a chaque aller-retour interne (la demande et ce qu'il a deja lu, qui grandit regulierement), mais la taille
     * des resultats reste un forfait.
     */
    public static function ceiling(string $model, int $inputTokens, int $outputTokens, int $webSearches = 0, int $webFetches = 0): float
    {
        $read = $webSearches * self::SEARCH_TOKENS + $webFetches * self::FETCH_TOKENS;
        [$input, $output, $cached] = self::ceilingRates($model, $inputTokens + $read);
        $loops = min(self::SERVER_LOOPS, $webSearches + $webFetches);
        $again = $loops * $inputTokens + $read * max(0, $loops - 1) / 2;

        return round((($inputTokens + $read) * $input * 1.25 + $again * $cached + $outputTokens * $output) / 1_000_000 + $webSearches * self::WEB_SEARCH, 4);
    }

    /** Cout maximal d'une demande envoyee par lot: moitie prix, sans modele de repli (les lots n'en ont pas). */
    public static function batchCeiling(string $model, int $inputTokens, int $outputTokens): float
    {
        [$input, $output] = self::rates($model, $inputTokens);

        return round(self::BATCH * ($inputTokens * $input * 1.25 + $outputTokens * $output) / 1_000_000, 4);
    }

    /** Prix maximal d'un jeton recu, en dollars. */
    public static function outputRate(string $model): float
    {
        return self::ceilingRates($model, 0)[1] / 1_000_000;
    }

    /** @return array{0: float, 1: float, 2: float} prix envoyes, recus et relus en cache, le plus haut du modele et de son repli */
    private static function ceilingRates(string $model, int $promptTokens): array
    {
        $own = self::rates($model, $promptTokens);
        $fallback = isset(self::FALLBACKS[$model]) ? self::PRICES[self::FALLBACKS[$model]] : $own;

        return [max($own[0], $fallback[0]), max($own[1], $fallback[1]), max($own[2], $fallback[2])];
    }

    /**
     * Les modeles proposes dans les reglages, avec leur prix public.
     *
     * @return list<array{id: string, label: string, input: float, output: float, note: string, default: bool}>
     */
    public static function models(): array
    {
        $models = [];
        foreach (CourseSettings::AI_MODELS as $id => $label) {
            [$input, $output] = self::PRICES[$id];
            $models[] = ['id' => $id, 'label' => $label, 'input' => $input, 'output' => $output, 'note' => self::NOTES[$id] ?? '', 'default' => $id === CourseSettings::DEFAULT_AI_MODEL];
        }

        return $models;
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function rates(string $model, int $promptTokens): array
    {
        // Un identifiant date (« claude-opus-5-5-20261001 ») se ramene a son modele.
        foreach (self::PRICES as $id => $rates) {
            if ($model === $id || str_starts_with($model, $id . '-2')) {
                return $id === 'claude-haiku-5-5' && $promptTokens > self::HAIKU_LONG_FROM ? self::HAIKU_LONG : $rates;
            }
        }

        return self::PRICES[CourseSettings::DEFAULT_AI_MODEL];
    }
}
