<?php

namespace App\Tests\Support;

use App\Service\Course\Ai\CourseProductAiClientInterface;

/**
 * Remplace la recherche de produits par Claude dans les tests: aucune demande ne sort.
 *
 * La reponse est fabriquee par la fonction posee par le test, a partir de la demande recue.
 */
final class FakeProductAiClient implements CourseProductAiClientInterface
{
    /**
     * @var (callable(string, callable(string): string): array<string, mixed>)|null fabrique la reponse; null = recherche non configuree
     */
    public static $responder = null;

    /**
     * @var list<array{model:string, instruction:string, maxWebSearches:int, prefix:string, stable:string}> prefix: outil, consignes et debut commun, tels qu'envoyes
     */
    public static array $calls = [];

    public function isConfigured(): bool
    {
        return self::$responder !== null || self::$asker !== null;
    }

    public function research(string $model, string $system, string $instruction, array $resultSchema, callable $searchOpenFoodFacts, int $maxWebSearches, ?float $maxCost = null, string $stable = ''): array
    {
        $prefix = json_encode($resultSchema) . $system . $stable;
        $instruction = $stable . $instruction;
        self::$calls[] = ['model' => $model, 'instruction' => $instruction, 'maxWebSearches' => $maxWebSearches, 'prefix' => $prefix, 'stable' => $stable];

        return ['result' => (self::$responder)($instruction, $searchOpenFoodFacts), 'model' => $model, 'stopReason' => 'tool_use', 'inputTokens' => 4000, 'cachedTokens' => 6000, 'cacheWriteTokens' => 2000, 'outputTokens' => 1500, 'webSearches' => 2, 'openSearches' => 3, 'turns' => 3];
    }

    /**
     * @var (callable(string, string, string): ?array<string, mixed>)|null reponse aux demandes libres: (outil, consigne, modele)
     */
    public static $asker = null;

    /** @var list<array{tool: string, instruction: string, webSearches: int, prefix: string, stable: string}> */
    public static array $asked = [];

    public function ask(string $model, string $system, string $instruction, string $resultTool, string $resultDescription, array $resultSchema, int $maxWebSearches = 0, int $maxTokens = 16000, int $maxWebFetches = 0, ?float $maxCost = null, string $stable = ''): array
    {
        $prefix = json_encode($resultSchema) . $system . $stable;
        $instruction = $stable . $instruction;
        self::$asked[] = ['tool' => $resultTool, 'instruction' => $instruction, 'webSearches' => $maxWebSearches, 'prefix' => $prefix, 'stable' => $stable];
        $result = self::$asker !== null ? (self::$asker)($resultTool, $instruction, $model) : null;

        return ['result' => $result, 'model' => $model, 'stopReason' => 'tool_use', 'inputTokens' => 1000, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 500, 'webSearches' => $maxWebSearches > 0 ? 2 : 0, 'openSearches' => 0, 'turns' => 1];
    }
}
