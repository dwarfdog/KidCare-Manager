<?php

namespace App\Service\Course\Ai;

use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\ConflictException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Messages\Batches\MessageBatchCanceledResult;
use Anthropic\Messages\Batches\MessageBatchErroredResult;
use Anthropic\Messages\Batches\MessageBatchExpiredResult;
use Anthropic\Messages\Batches\MessageBatchSucceededResult;
use Anthropic\Messages\Message;

/**
 * Envoi et suivi des lots de demandes par le SDK officiel d'Anthropic (entree /v1/messages/batches). Une demande de lot
 * a la meme forme qu'une demande ordinaire a un seul tour (AnthropicProductClient), sans repli cote serveur: les lots
 * le refusent.
 */
final class AnthropicBatchClient implements CourseAiBatchClientInterface
{
    public function __construct(private readonly AnthropicGateway $gateway)
    {
    }

    public function isConfigured(): bool
    {
        return $this->gateway->isConfigured();
    }

    public function submit(array $requests): string
    {
        $client = $this->gateway->client(120, 300);
        $body = [];
        foreach ($requests as $request) {
            $tools = [['name' => $request['tool'], 'description' => $request['description'], 'inputSchema' => $request['schema'], 'strict' => true]];
            $prefix = json_encode($tools) . $request['system'];
            $body[] = ['customID' => $request['id'], 'params' => [
                'model' => $request['model'],
                'maxTokens' => $request['maxTokens'],
                // Seule dans son lot, une demande paierait l'ecriture en cache sans que rien ne la relise.
                'system' => [count($requests) > 1 ? AnthropicGateway::stableBlock($request['system'], (string) json_encode($tools)) : ['type' => 'text', 'text' => $request['system']]],
                'messages' => [['role' => 'user', 'content' => $request['stable'] !== ''
                    ? [AnthropicGateway::stableBlock($request['stable'], $prefix), ['type' => 'text', 'text' => $request['instruction']]]
                    : $request['instruction']]],
                'tools' => $tools,
                'outputConfig' => ['effort' => 'medium'],
            ]];
        }
        try {
            /** @var object{id: string} $batch */
            $batch = AnthropicGateway::send(static fn (): object => $client->messages->batches->create(requests: $body));
        } catch (APIException $exception) {
            throw AnthropicGateway::exception($exception);
        }

        return $batch->id;
    }

    public function ended(string $batchId): ?bool
    {
        try {
            return $this->gateway->client(60, 120)->messages->batches->retrieve($batchId)->processingStatus === 'ended';
        } catch (NotFoundException) {
            return null;
        } catch (\Throwable $exception) {
            throw self::unread($exception);
        }
    }

    public function results(string $batchId): iterable
    {
        try {
            foreach ($this->gateway->client(120, 600)->messages->batches->resultsStream($batchId) as $row) {
                $result = $row->result;
                yield (string) $row->customID => match (true) {
                    $result instanceof MessageBatchSucceededResult => ['type' => 'succeeded', 'response' => self::response($result->message)],
                    $result instanceof MessageBatchErroredResult => ['type' => 'errored', 'error' => str_contains($result->error->error->message, 'must have data retention enabled')
                        ? 'Anthropic refuse ce modèle à votre compte : il n\'est ouvert qu\'aux comptes dont les demandes sont conservées 30 jours. Non facturé.'
                        : sprintf('Anthropic a refusé la demande (%s). Non facturé.', $result->error->error->type)],
                    $result instanceof MessageBatchExpiredResult => ['type' => 'expired'],
                    $result instanceof MessageBatchCanceledResult => ['type' => 'canceled'],
                };
            }
        } catch (\Throwable $exception) {
            throw self::unread($exception);
        }
    }

    public function cancel(string $batchId): void
    {
        try {
            $this->gateway->client(60, 120)->messages->batches->cancel($batchId);
        } catch (ConflictException|NotFoundException) {
            // Deja termine, ou inconnu: il n'y a plus rien a arreter.
        } catch (\Throwable $exception) {
            throw self::unread($exception);
        }
    }

    /** @return array{result: ?array<string, mixed>, model: string, stopReason: ?string, category: ?string, billed: bool, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int} */
    private static function response(Message $message): array
    {
        $result = null;
        // Coupee, declinee ou hors du schema: l'appel d'outil peut etre inacheve, rien n'en est garde.
        if (in_array($message->stopReason, ['tool_use', 'end_turn'], true)) {
            foreach ($message->content as $block) {
                if ($block->type === 'tool_use') {
                    $result = (array) json_decode((string) json_encode($block->input), true);
                }
            }
        }
        $usage = $message->usage;
        $category = AnthropicGateway::refusalCategory($message);

        return [
            'result' => $result,
            'model' => (string) $message->model,
            'stopReason' => $message->stopReason,
            'category' => $category,
            'billed' => AnthropicGateway::isBilled($message->stopReason, $category, $usage->outputTokens),
            'inputTokens' => $usage->inputTokens,
            'cachedTokens' => (int) $usage->cacheReadInputTokens,
            'cacheWriteTokens' => (int) $usage->cacheCreationInputTokens,
            'outputTokens' => $usage->outputTokens,
        ];
    }

    /** Lire l'etat ou les resultats d'un lot ne coute rien: un echec se rattrape au passage suivant. */
    private static function unread(\Throwable $exception): CourseAiException
    {
        return $exception instanceof CourseAiException ? $exception : new CourseAiException(
            $exception instanceof APIException ? AnthropicGateway::failure($exception) : 'La réponse d\'Anthropic sur ce lot n\'est pas arrivée entière.', 0, $exception);
    }
}
