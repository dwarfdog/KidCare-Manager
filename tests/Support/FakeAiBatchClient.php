<?php

namespace App\Tests\Support;

use App\Service\Course\Ai\CourseAiBatchClientInterface;
use App\Service\Course\Ai\CourseAiException;

/**
 * Remplace les lots d'Anthropic dans les tests: aucune demande ne sort.
 *
 * Le test decide de l'etat de chaque lot et de ses resultats.
 */
final class FakeAiBatchClient implements CourseAiBatchClientInterface
{
    public static bool $configured = false;

    /** @var array<string, list<array<string, mixed>>> demandes de chaque lot envoye (lot-1, lot-2...) */
    public static array $batches = [];

    /** @var array<string, bool|null> lots termines (vrai), ou inconnus d'Anthropic (null); en cours sinon */
    public static array $ended = [];

    /**
     * @var (callable(array<string, mixed>): (array<string, mixed>|null))|null resultat d'une demande; null: absente des resultats
     */
    public static $answer = null;

    /** @var list<string> lots dont l'arret a ete demande */
    public static array $cancelled = [];

    /** @var list<string> lots dont l'arret echoue */
    public static array $unstoppable = [];

    /** Echec du prochain appel (envoi, lecture ou arret). */
    public static ?CourseAiException $failure = null;

    public static function reset(): void
    {
        self::$configured = true;
        self::$batches = self::$ended = self::$cancelled = self::$unstoppable = [];
        self::$answer = self::$failure = null;
    }

    /**
     * Reponse aboutie: 1 000 jetons envoyes et 500 recus.
     *
     * @param array<string, mixed>|null $result
     * @param array<string, mixed>      $more
     *
     * @return array<string, mixed>
     */
    public static function succeeded(?array $result, array $more = []): array
    {
        return ['type' => 'succeeded', 'response' => $more + ['result' => $result, 'model' => 'claude-opus-5-6', 'stopReason' => 'tool_use', 'category' => null, 'billed' => true, 'inputTokens' => 1000, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 500]];
    }

    public function isConfigured(): bool
    {
        // Serveur des tests de bout en bout (playwright.config.js): configure, et ses lots restent en attente.
        return self::$configured || getenv('E2E_DATABASE') !== false;
    }

    public function submit(array $requests): string
    {
        self::fail();
        $id = 'lot-' . (count(self::$batches) + 1);
        self::$batches[$id] = $requests;

        return $id;
    }

    public function ended(string $batchId): ?bool
    {
        self::fail();

        return array_key_exists($batchId, self::$ended) ? self::$ended[$batchId] : false;
    }

    public function results(string $batchId): iterable
    {
        // Dans le desordre, comme Anthropic peut le faire.
        foreach (array_reverse(self::$batches[$batchId]) as $request) {
            $answer = self::$answer !== null ? (self::$answer)($request) : null;
            if ($answer !== null) {
                yield $request['id'] => $answer;
            }
        }
    }

    public function cancel(string $batchId): void
    {
        self::fail();
        if (in_array($batchId, self::$unstoppable, true)) {
            throw new CourseAiException('Injoignable.');
        }
        self::$cancelled[] = $batchId;
    }

    private static function fail(): void
    {
        [$failure, self::$failure] = [self::$failure, null];
        if ($failure !== null) {
            throw $failure;
        }
    }
}
