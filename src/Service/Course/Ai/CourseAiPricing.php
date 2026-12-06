<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseSettings;

/**
 * La seule grille de tarifs de Claude de l'application: cout d'une demande, et prix affiches a cote de
 * chaque modele dans les reglages. Prix publics d'Anthropic releves le 03/12/2026, en dollars. Ils
 * servent au budget et a l'affichage; la facture d'Anthropic fait foi.
 */
final class CourseAiPricing
{
    /**
     * Dollars par million de jetons: envoyes, recus, relus en cache. Les deux derniers modeles ne sont pas
     * proposes: ils figurent ici parce qu'une demande peut etre servie par un modele de repli (leur prix de
     * relecture en cache est le dixieme habituel du prix d'envoi).
     */
    private const PRICES = [
        'claude-opus-5-5' => [4.00, 20.00, 0.20],
        'claude-sonnet-5-5' => [2.00, 10.00, 0.10],
        'claude-haiku-5-5' => [0.10, 0.50, 0.01],
        'claude-fable-5-2' => [8.00, 40.00, 0.20],
        'claude-fable-5-1' => [10.00, 50.00, 0.25],
        'claude-opus-4-8' => [5.00, 25.00, 0.50],
        'claude-sonnet-5' => [2.00, 10.00, 0.20],
    ];

    /** Haiku 5.5 passe a un tarif plus haut au-dela de 100 000 jetons envoyes: envoyes, recus, relus en cache. */
    private const HAIKU_LONG = [0.50, 2.50, 0.05];
    private const HAIKU_LONG_FROM = 100_000;

    /** Prix d'une recherche sur le web, en dollars (10 dollars les 1 000). */
    private const WEB_SEARCH = 0.01;

    /** Pour le calcul d'un cout maximal: jetons comptes pour une image, pour les resultats d'une recherche et pour une page ouverte. */
    public const IMAGE_TOKENS = 5_000;
    public const SEARCH_TOKENS = 10_000;
    public const FETCH_TOKENS = 6_000;

    /** Modele de repli possible cote Anthropic: s'il est plus cher, c'est son prix qui sert au cout maximal. */
    private const FALLBACKS = ['claude-opus-5-5' => 'claude-opus-4-8', 'claude-sonnet-5-5' => 'claude-sonnet-5'];

    /** Une phrase par modele propose, pour aider a choisir. */
    private const NOTES = [
        'claude-opus-5-5' => 'Le modèle par défaut, plus sûr que Sonnet et Haiku sur les tickets difficiles.',
        'claude-sonnet-5-5' => 'Deux fois moins cher qu\'Opus, un peu moins sûr sur les tickets difficiles.',
        'claude-haiku-5-5' => 'Le moins cher, pour des tickets nets et courts.',
        'claude-fable-5-2' => 'Le plus capable, deux fois le prix d\'Opus.',
        'claude-fable-5-1' => 'La version précédente de Fable, plus chère que Fable 5.2.',
    ];

    /**
     * @param array{model: string, inputTokens: int, outputTokens: int, cachedTokens?: int, cacheWriteTokens?: int, webSearches?: int} $response
     */
    public static function cost(array $response): float
    {
        [$input, $output, $cached] = self::rates((string) $response['model'], (int) $response['inputTokens'] + (int) ($response['cachedTokens'] ?? 0) + (int) ($response['cacheWriteTokens'] ?? 0));

        return round(((int) $response['inputTokens'] * $input + (int) ($response['cacheWriteTokens'] ?? 0) * $input * 1.25 + (int) ($response['cachedTokens'] ?? 0) * $cached + (int) $response['outputTokens'] * $output) / 1_000_000 + (int) ($response['webSearches'] ?? 0) * self::WEB_SEARCH, 4);
    }

    /** Majorant du nombre de jetons d'un texte (un jeton pour deux octets: aucun texte n'en compte autant). */
    public static function tokens(string $text): int
    {
        return (int) ceil(strlen($text) / 2);
    }

    /**
     * Cout maximal d'un tour de demande, reserve sur le budget avant l'appel: tout ce qui est envoye au prix
     * d'une ecriture en cache, la reponse a sa longueur maximale, toutes les recherches permises. Les pages
     * et resultats de recherche lus par Claude sont comptes au forfait (SEARCH_TOKENS, FETCH_TOKENS).
     */
    public static function ceiling(string $model, int $inputTokens, int $outputTokens, int $webSearches = 0, int $webFetches = 0): float
    {
        $read = $webSearches * self::SEARCH_TOKENS + $webFetches * self::FETCH_TOKENS;
        [$input, $output] = self::ceilingRates($model, $inputTokens + $read);

        return round(($inputTokens * $input * 1.25 + $read * $input + $outputTokens * $output) / 1_000_000 + $webSearches * self::WEB_SEARCH, 4);
    }

    /** Prix maximal d'un jeton recu, en dollars. */
    public static function outputRate(string $model): float
    {
        return self::ceilingRates($model, 0)[1] / 1_000_000;
    }

    /** @return array{0: float, 1: float} prix envoyes et recus, le plus haut du modele et de son repli */
    private static function ceilingRates(string $model, int $promptTokens): array
    {
        $own = self::rates($model, $promptTokens);
        $fallback = isset(self::FALLBACKS[$model]) ? self::PRICES[self::FALLBACKS[$model]] : $own;

        return [max($own[0], $fallback[0]), max($own[1], $fallback[1])];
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
