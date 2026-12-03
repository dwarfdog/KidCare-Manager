<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseSettings;

/** Cout estime d'une demande a Claude, d'apres les prix publics releves le 02/12/2026. */
final class CourseAiPricing
{
    /** Dollars par million de jetons: envoyes, recus, relus en cache. */
    private const PRICES = [
        'claude-opus-5-5' => [4.00, 20.00, 0.20],
        'claude-sonnet-5-5' => [2.00, 10.00, 0.10],
        'claude-haiku-5-5' => [0.10, 0.50, 0.01],
    ];

    /** Prix d'une recherche sur le web, en dollars (10 dollars les 1 000). */
    private const WEB_SEARCH = 0.01;

    /** @param array{model: string, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int, webSearches: int} $response */
    public static function cost(array $response): float
    {
        [$input, $output, $cached] = self::PRICES[$response['model']] ?? self::PRICES[CourseSettings::DEFAULT_AI_MODEL];

        return round(($response['inputTokens'] * $input + $response['cacheWriteTokens'] * $input * 1.25 + $response['cachedTokens'] * $cached + $response['outputTokens'] * $output) / 1_000_000 + $response['webSearches'] * self::WEB_SEARCH, 4);
    }
}
