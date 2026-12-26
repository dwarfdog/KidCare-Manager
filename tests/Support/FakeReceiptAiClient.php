<?php

namespace App\Tests\Support;

use App\Service\Course\Ai\CourseAiClientInterface;
use App\Service\Course\Ai\CourseAiException;

/**
 * Remplace l'appel a Claude dans les tests: aucune demande ne sort, la reponse est celle posee par le test.
 */
final class FakeReceiptAiClient implements CourseAiClientInterface
{
    /** @var array<string, mixed>|null reponse a rendre; null = lecture par Claude non configuree */
    public static ?array $response = null;

    /** @var (\Closure(string): array<string, mixed>)|null reponse selon la consigne recue, a la place de $response */
    public static ?\Closure $reply = null;

    /** @var list<array{model:string, instruction:string, images:int, prefix:string}> */
    public static array $calls = [];

    /** Echec a rendre au lieu de la reponse. */
    public static ?CourseAiException $failure = null;

    public function isConfigured(): bool
    {
        return self::$response !== null;
    }

    public function send(string $model, string $system, string $instruction, array $images, array $schema, int $maxTokens = 16000): array
    {
        self::$calls[] = ['model' => $model, 'instruction' => $instruction, 'images' => count($images), 'prefix' => json_encode($schema) . $system];
        if (self::$failure !== null) {
            throw self::$failure;
        }

        return ['json' => json_encode(self::$reply !== null ? (self::$reply)($instruction) : self::$response) ?: null, 'model' => $model, 'stopReason' => 'end_turn', 'inputTokens' => 3000, 'outputTokens' => 1000, 'cachedTokens' => 1500, 'cacheWriteTokens' => 500];
    }
}
