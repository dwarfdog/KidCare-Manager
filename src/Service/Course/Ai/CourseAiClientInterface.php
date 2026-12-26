<?php

namespace App\Service\Course\Ai;

/**
 * Envoi d'une demande de lecture de ticket a un modele. Separe de CourseAiReader pour que les tests
 * puissent remplacer le service exterieur par une reponse connue.
 */
interface CourseAiClientInterface
{
    public function isConfigured(): bool;

    /**
     * @param list<array{mediaType:string, data:string}> $images bandes de l'image du ticket, de haut en bas
     * @param array<string, mixed>                        $schema schema JSON de la reponse attendue
     * @param int                                         $maxTokens longueur maximale de la reponse, en jetons
     *
     * @return array{json: ?string, model: string, stopReason: ?string, billed?: bool, inputTokens: int, outputTokens: int, cachedTokens?: int, cacheWriteTokens?: int} inputTokens: jetons envoyes ni relus ni ecrits dans le cache
     *
     * @throws CourseAiException quand le service ne repond pas ou refuse la demande
     */
    public function send(string $model, string $system, string $instruction, array $images, array $schema, int $maxTokens = AnthropicReceiptClient::MAX_TOKENS): array;
}
