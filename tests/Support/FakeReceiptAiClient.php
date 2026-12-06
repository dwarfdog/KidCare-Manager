<?php

namespace App\Tests\Support;

use App\Service\Course\Ai\CourseAiClientInterface;

/**
 * Remplace l'appel a Claude dans les tests: aucune demande ne sort, la reponse est celle posee par le test.
 */
final class FakeReceiptAiClient implements CourseAiClientInterface
{
    /** @var array<string, mixed>|null reponse a rendre; null = lecture par Claude non configuree */
    public static ?array $response = null;

    /** @var list<array{model:string, instruction:string, images:int}> */
    public static array $calls = [];

    public function isConfigured(): bool
    {
        return self::$response !== null;
    }

    public function send(string $model, string $system, string $instruction, array $images, array $schema): array
    {
        self::$calls[] = ['model' => $model, 'instruction' => $instruction, 'images' => count($images)];

        return ['json' => json_encode(self::$response) ?: null, 'model' => $model, 'stopReason' => 'end_turn', 'inputTokens' => 5000, 'outputTokens' => 1000];
    }
}
