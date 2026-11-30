<?php

namespace App\Service\Course\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Appel de l'API Claude (Anthropic) par le SDK officiel. La cle est lue dans la variable
 * d'environnement CLAUDE_API_KEY; sans cle, la lecture par Claude reste eteinte.
 *
 * La demande passe par l'entree "beta" du SDK avec le repli cote serveur ("fallbacks: default") pour
 * les modeles qui le proposent: si le modele demande decline une requete pour une raison de politique,
 * l'API la rejoue sur son modele de repli dans le meme appel. Si cette entree est refusee (400), la
 * demande est rejouee une fois par l'entree ordinaire, sans repli.
 */
final class AnthropicReceiptClient implements CourseAiClientInterface
{
    private const MAX_TOKENS = 16000;
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Modeles pour lesquels le repli cote serveur est demande. */
    private const MODELS_WITH_FALLBACK = ['claude-opus-5-5', 'claude-sonnet-5-5'];

    private ?Client $client = null;

    public function __construct(private readonly ?string $claudeApiKey)
    {
    }

    public function isConfigured(): bool
    {
        return $this->claudeApiKey !== null && trim($this->claudeApiKey) !== '';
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
            if (in_array($model, self::MODELS_WITH_FALLBACK, true)) {
                try {
                    $message = $this->client()->beta->messages->create(
                        maxTokens: self::MAX_TOKENS,
                        messages: $messages,
                        model: $model,
                        system: $system,
                        outputConfig: $outputConfig,
                        fallbacks: 'default',
                        betas: [self::FALLBACK_BETA],
                    );
                } catch (BadRequestException) {
                    $message = $this->plain($model, $system, $messages, $outputConfig);
                }
            } else {
                $message = $this->plain($model, $system, $messages, $outputConfig);
            }
        } catch (AuthenticationException|PermissionDeniedException $exception) {
            throw new CourseAiException('Claude a refusé la clé de l\'API (CLAUDE_API_KEY) : vérifiez-la dans la console Anthropic.', 0, $exception);
        } catch (RateLimitException $exception) {
            throw new CourseAiException('Claude est momentanément saturé ou la limite du compte est atteinte : réessayez dans un moment.', 0, $exception);
        } catch (APIConnectionException $exception) {
            throw new CourseAiException('Le service Claude n\'a pas pu être joint (réseau, délai dépassé).', 0, $exception);
        } catch (APIStatusException $exception) {
            throw new CourseAiException(sprintf('Claude a répondu par une erreur (%s).', $exception->type?->value ?? 'erreur inconnue'), 0, $exception);
        } catch (APIException $exception) {
            throw new CourseAiException('La demande à Claude a échoué.', 0, $exception);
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
        return $this->client()->messages->create(
            maxTokens: self::MAX_TOKENS,
            messages: $messages,
            model: $model,
            system: $system,
            outputConfig: $outputConfig,
        );
    }

    private function client(): Client
    {
        // Le SDK laisse le delai d'attente au transport: une lecture avec reflexion peut prendre
        // plus d'une minute, le delai par defaut du client HTTP serait trop court.
        return $this->client ??= new Client(
            apiKey: trim((string) $this->claudeApiKey),
            requestOptions: ['transporter' => new Psr18Client(HttpClient::create(['timeout' => 180, 'max_duration' => 300]))],
        );
    }
}
