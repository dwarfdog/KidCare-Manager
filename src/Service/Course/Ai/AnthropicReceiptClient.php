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

    public function send(string $model, string $system, string $instruction, array $images, array $schema): array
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

        try {
            if (AnthropicGateway::offersFallback($model)) {
                try {
                    $message = $this->gateway->client(180, 300)->beta->messages->create(
                        maxTokens: self::MAX_TOKENS,
                        messages: $messages,
                        model: $model,
                        system: $system,
                        outputConfig: $outputConfig,
                        fallbacks: 'default',
                        betas: [AnthropicGateway::FALLBACK_BETA],
                    );
                } catch (BadRequestException) {
                    $message = $this->plain($model, $system, $messages, $outputConfig);
                }
            } else {
                $message = $this->plain($model, $system, $messages, $outputConfig);
            }
        } catch (APIException $exception) {
            throw new CourseAiException(AnthropicGateway::failure($exception), 0, $exception);
        }

        $json = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $json = $block->text;
                break;
            }
        }

        return [
            'json' => $json,
            'model' => (string) $message->model,
            'stopReason' => $message->stopReason,
            'inputTokens' => (int) $message->usage->inputTokens,
            'outputTokens' => (int) $message->usage->outputTokens,
        ];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $outputConfig
     */
    private function plain(string $model, string $system, array $messages, array $outputConfig): object
    {
        return $this->gateway->client(180, 300)->messages->create(
            maxTokens: self::MAX_TOKENS,
            messages: $messages,
            model: $model,
            system: $system,
            outputConfig: $outputConfig,
        );
    }
}
