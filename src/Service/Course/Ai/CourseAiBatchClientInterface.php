<?php

namespace App\Service\Course\Ai;

/**
 * Demandes envoyees par lot a Claude (Message Batches d'Anthropic): resultat differe, moitie prix. Separe de
 * CourseTidyBatch pour que les tests remplacent le service exterieur par des reponses connues.
 *
 * @phpstan-type BatchRequest array{id: string, model: string, system: string, stable: string, instruction: string, tool: string, description: string, schema: array<string, mixed>, maxTokens: int}
 * @phpstan-type BatchResponse array{result: ?array<string, mixed>, model: string, stopReason: ?string, category: ?string, billed: bool, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int}
 */
interface CourseAiBatchClientInterface
{
    public function isConfigured(): bool;

    /**
     * @param non-empty-list<BatchRequest> $requests
     *
     * @return string identifiant du lot chez Anthropic
     *
     * @throws CourseAiException isUnanswered() quand le lot a pu partir quand meme
     */
    public function submit(array $requests): string;

    /**
     * @return bool|null vrai: le lot est termine; faux: il est en cours; null: Anthropic ne le connait pas (ou plus)
     *
     * @throws CourseAiException
     */
    public function ended(string $batchId): ?bool;

    /**
     * Resultats d'un lot termine, dans un ordre quelconque, par identifiant de demande.
     *
     * @return iterable<string, array{type: 'succeeded'|'errored'|'expired'|'canceled', response?: BatchResponse, error?: string}>
     *
     * @throws CourseAiException
     */
    public function results(string $batchId): iterable;

    /**
     * Demande l'arret d'un lot: ce qui est deja commence chez Anthropic peut finir, et etre facture.
     *
     * @throws CourseAiException
     */
    public function cancel(string $batchId): void;
}
