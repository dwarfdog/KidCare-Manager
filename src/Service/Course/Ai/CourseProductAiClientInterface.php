<?php

namespace App\Service\Course\Ai;

/**
 * Demande de recherche de produits a un modele: le modele peut interroger Open Food Facts (par
 * l'application), chercher sur le web, puis rend une fiche par produit. Separe de
 * CourseProductResearcher pour que les tests remplacent le service exterieur par une reponse connue.
 */
interface CourseProductAiClientInterface
{
    public function isConfigured(): bool;

    /**
     * @param array<string, mixed>     $resultSchema         schema JSON du resultat attendu
     * @param callable(string): string $searchOpenFoodFacts  recherche dans Open Food Facts; rend du JSON
     * @param int                      $maxWebSearches       recherches sur le web permises pour la demande (0: aucune)
     * @param float|null               $maxCost              somme reservee pour la demande, en dollars: la demande s'arrete
     *                                                       (stopReason « budget ») plutot que de la depasser
     * @param string                   $stable               debut de la demande, envoye tel quel avant $instruction: ce qui est commun
     *                                                       a plusieurs demandes de suite, relu dans le cache d'Anthropic
     *
     * @return array{result: ?array<string, mixed>, model: string, stopReason: ?string, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int, webSearches: int, openSearches: int, turns: int, cost?: float}
     *
     * @throws CourseAiException quand le service ne repond pas ou refuse la demande
     */
    public function research(string $model, string $system, string $instruction, array $resultSchema, callable $searchOpenFoodFacts, int $maxWebSearches, ?float $maxCost = null, string $stable = ''): array;

    /**
     * Demande libre: Claude peut chercher sur le web (si $maxWebSearches > 0) et ouvrir des pages (si
     * $maxWebFetches > 0; sans autre cout que leurs jetons), puis rend son resultat
     * par l'outil $resultTool, dont $resultSchema fixe la forme.
     *
     * @param array<string, mixed> $resultSchema
     * @param string               $stable       comme pour research()
     *
     * @return array{result: ?array<string, mixed>, model: string, stopReason: ?string, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int, webSearches: int, openSearches: int, turns: int, cost?: float}
     *
     * @throws CourseAiException quand le service ne repond pas ou refuse la demande
     */
    public function ask(string $model, string $system, string $instruction, string $resultTool, string $resultDescription, array $resultSchema, int $maxWebSearches = 0, int $maxTokens = 16000, int $maxWebFetches = 0, ?float $maxCost = null, string $stable = ''): array;
}
