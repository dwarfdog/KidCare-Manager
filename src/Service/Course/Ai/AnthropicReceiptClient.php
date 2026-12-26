<?php

namespace App\Service\Course\Ai;

use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\BadRequestException;

/**
 * Lecture d'un ticket par l'API Claude (SDK officiel d'Anthropic). La cle, le client et la traduction des
 * erreurs sont dans AnthropicGateway; sans cle, la lecture par Claude reste eteinte.
 *
 * La demande passe par l'entree "beta" du SDK avec le repli cote serveur ("fallbacks: default") pour
 * les modeles qui le proposent: si le modele demande decline une requete pour une raison de politique,
 * l'API la rejoue sur son modele de repli dans le meme appel. Si cette entree est refusee (400), la
 * demande est rejouee une fois par l'entree ordinaire, sans repli.
 */
final class AnthropicReceiptClient implements CourseAiClientInterface
{
    public const MAX_TOKENS = 16000;

    public function __construct(private readonly AnthropicGateway $gateway)
    {
    }

    public function isConfigured(): bool
    {
        return $this->gateway->isConfigured();
    }

    public function send(string $model, string $system, string $instruction, array $images, array $schema, int $maxTokens = self::MAX_TOKENS): array
    {
        if (!$this->isConfigured()) {
            throw new CourseAiException('La lecture par Claude n\'est pas configurée : la variable CLAUDE_API_KEY est vide.');
        }

        $content = [];
        foreach ($images as $image) {
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $image['mediaType'], 'data' => $image['data']]];
        }
        $content[] = ['type' => 'text', 'text' => $instruction];
        $messages = [['role' => 'user', 'content' => $content]];
        $outputConfig = ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schema]];
        // Les consignes sont les memes d'une demande a l'autre: elles se relisent dans le cache; l'image et le texte,
        // jamais.
        $system = [AnthropicGateway::stableBlock($system)];

        try {
            if (AnthropicGateway::offersFallback($model)) {
                try {
                    $message = AnthropicGateway::send(fn (): object => $this->gateway->client(180, 300)->beta->messages->create(
                        maxTokens: $maxTokens,
                        messages: $messages,
                        model: $model,
                        system: $system,
                        outputConfig: $outputConfig,
                        fallbacks: 'default',
                        betas: [AnthropicGateway::FALLBACK_BETA],
                    ));
                } catch (BadRequestException $exception) {
                    if (AnthropicGateway::needsDataRetention($exception)) {
                        throw $exception;
                    }
                    $message = $this->plain($model, $system, $messages, $outputConfig, $maxTokens);
                }
            } else {
                $message = $this->plain($model, $system, $messages, $outputConfig, $maxTokens);
            }
        } catch (APIException $exception) {
            throw AnthropicGateway::exception($exception);
        }

        // Le dernier bloc de texte: apres un repli, un bloc precedent peut porter un JSON inacheve. Une reponse
        // qui ne suit pas le schema (« schema_enforcement_failed », depuis les modeles 5.6) est ecartee.
        $json = null;
        foreach ($message->stopReason === 'schema_enforcement_failed' ? [] : $message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text;
            }
        }

        return [
            'json' => $json,
            'model' => (string) $message->model,
            'stopReason' => $message->stopReason,
            'billed' => AnthropicGateway::isBilled($message->stopReason, AnthropicGateway::refusalCategory($message), (int) $message->usage->outputTokens),
            'inputTokens' => (int) $message->usage->inputTokens,
            'outputTokens' => (int) $message->usage->outputTokens,
            'cachedTokens' => (int) ($message->usage->cacheReadInputTokens ?? 0),
            'cacheWriteTokens' => (int) ($message->usage->cacheCreationInputTokens ?? 0),
        ];
    }

    /**
     * @param list<array<string, mixed>> $system
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $outputConfig
     */
    private function plain(string $model, array $system, array $messages, array $outputConfig, int $maxTokens): object
    {
        return AnthropicGateway::send(fn (): object => $this->gateway->client(180, 300)->messages->create(
            maxTokens: $maxTokens,
            messages: $messages,
            model: $model,
            system: $system,
            outputConfig: $outputConfig,
        ));
    }
}
