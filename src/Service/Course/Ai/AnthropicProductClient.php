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
 * Recherche de produits par Claude (SDK officiel d'Anthropic). Claude dispose de trois outils:
 *  - search_open_food_facts: execute ici, par l'application, sur la base ouverte Open Food Facts;
 *  - web_search: la recherche sur le web d'Anthropic, executee chez Anthropic et facturee a la recherche;
 *  - record_products: le resultat, une fiche par produit, qui termine la demande.
 * L'application tient la boucle: elle execute les recherches Open Food Facts demandees, renvoie leurs
 * resultats, et s'arrete des que record_products est appele.
 */
final class AnthropicProductClient implements CourseProductAiClientInterface
{
    public const MAX_TOKENS = 16000;
    private const MAX_TURNS = 10;
    /** En dessous de cette longueur de reponse, un tour de plus ne vaut pas d'etre lance. */
    private const MIN_TURN_TOKENS = 1500;
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Modeles pour lesquels le repli cote serveur est demande. */
    private const MODELS_WITH_FALLBACK = ['claude-opus-5-5', 'claude-sonnet-5-5'];

    private ?Client $client = null;

    public function __construct(private readonly ?string $claudeApiKey)
    {
    }

    /**
     * Longueur de reponse qu'un tour de plus peut recevoir sans que la demande depasse la somme reservee:
     * ce qui reste une fois retires ce qui est deja depense et ce que le tour relit au pire (echanges
     * precedents, recherches et pages encore permises), converti en jetons recus au prix le plus haut.
     */
    public static function turnTokens(float $maxCost, float $spent, string $model, int $contextTokens, int $searchesLeft, int $fetches, int $maxTokens): int
    {
        $room = $maxCost - $spent - CourseAiPricing::ceiling($model, $contextTokens, 0, $searchesLeft, $fetches);

        // Arrondi avant la partie entiere: 0,075 / 0,000025 ne doit pas donner 2 999 pour une poussiere de calcul.
        return (int) max(0, min($maxTokens, floor(round($room / CourseAiPricing::outputRate($model), 3))));
    }

    public function isConfigured(): bool
    {
        return $this->claudeApiKey !== null && trim($this->claudeApiKey) !== '';
    }

    public function research(string $model, string $system, string $instruction, array $resultSchema, callable $searchOpenFoodFacts, int $maxWebSearches, ?float $maxCost = null): array
    {
        return $this->run($model, $system, $instruction, 'record_products', 'Record the final result: one entry per product of the request. Call it exactly once, when the research is finished; nothing is saved otherwise.', $resultSchema, $searchOpenFoodFacts, $maxWebSearches, self::MAX_TOKENS, 0, $maxCost);
    }

    public function ask(string $model, string $system, string $instruction, string $resultTool, string $resultDescription, array $resultSchema, int $maxWebSearches = 0, int $maxTokens = 16000, int $maxWebFetches = 0, ?float $maxCost = null): array
    {
        return $this->run($model, $system, $instruction, $resultTool, $resultDescription, $resultSchema, null, $maxWebSearches, $maxTokens, $maxWebFetches, $maxCost);
    }

    /**
     * @param array<string, mixed>          $resultSchema
     * @param (callable(string): string)|null $searchOpenFoodFacts
     *
     * @return array{result: ?array<string, mixed>, model: string, stopReason: ?string, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int, webSearches: int, openSearches: int, turns: int}
     */
    private function run(string $model, string $system, string $instruction, string $resultTool, string $resultDescription, array $resultSchema, ?callable $searchOpenFoodFacts, int $maxWebSearches, int $maxTokens, int $maxWebFetches = 0, ?float $maxCost = null): array
    {
        if (!$this->isConfigured()) {
            throw new CourseAiException('La recherche par Claude n\'est pas configurée : la variable CLAUDE_API_KEY est vide.');
        }

        $tools = $searchOpenFoodFacts === null ? [] : [[
            'name' => 'search_open_food_facts',
            'description' => 'Search Open Food Facts, the open product database (food, and some hygiene, baby and pet products). Returns up to 6 records with barcode, name, brand and quantity: first the records that carry all your words, then those that carry most of them, so check that brand, product and size really match before relying on one. Use 2 to 4 plain words in the language of the product\'s country, spelled out in full: the brand and the product name ("Milka feine Kugeln", "coulommiers Cœur de Lion"). Abbreviated receipt labels never match as they are, and a size in the query rarely helps.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['query'],
                'properties' => ['query' => ['type' => 'string', 'description' => 'Search words, for example "babylove Feuchttücher sensitive".']],
            ],
            'strict' => true,
        ]];
        if ($maxWebSearches > 0) {
            $tools[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => $maxWebSearches];
        }
        if ($maxWebFetches > 0) {
            // Ouverture d'une page trouvee: sans cout a l'appel, seuls ses jetons comptent, d'ou la limite de taille.
            $tools[] = ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'maxUses' => $maxWebFetches, 'maxContentTokens' => 6000];
        }
        $tools[] = [
            'name' => $resultTool,
            'description' => $resultDescription,
            'inputSchema' => $resultSchema,
            'strict' => true,
        ];

        $messages = [['role' => 'user', 'content' => $instruction]];
        $totals = ['inputTokens' => 0, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 0, 'webSearches' => 0, 'openSearches' => 0, 'turns' => 0];
        $useFallback = in_array($model, self::MODELS_WITH_FALLBACK, true);
        $servedBy = $model;
        $stopReason = null;
        $nudged = false;
        $context = 0;

        try {
            while ($totals['turns'] < self::MAX_TURNS) {
                $turnTokens = $maxTokens;
                if ($maxCost !== null && $totals['turns'] > 0) {
                    // La somme reservee ne doit pas etre depassee: ce tour ne recoit que la longueur de reponse
                    // qu'elle permet encore, une fois compte ce qu'il relit (echanges precedents, recherches restantes).
                    $last = end($messages);
                    $pending = CourseAiPricing::tokens((string) json_encode(is_array($last) && ($last['role'] ?? '') === 'user' ? $last['content'] : ''));
                    $turnTokens = self::turnTokens($maxCost, CourseAiPricing::cost(['model' => $servedBy] + $totals), $model, $context + $pending, max(0, $maxWebSearches - $totals['webSearches']), $maxWebFetches, $maxTokens);
                    if ($turnTokens < self::MIN_TURN_TOKENS) {
                        $stopReason = 'budget';
                        break;
                    }
                }
                ++$totals['turns'];
                try {
                    $message = $this->request($model, $system, $messages, $tools, $useFallback, $turnTokens);
                } catch (BadRequestException $exception) {
                    if (!$useFallback) {
                        throw $exception;
                    }
                    // L'entree avec repli est refusee pour ce compte ou ce modele: on continue sans elle.
                    $useFallback = false;
                    $message = $this->request($model, $system, $messages, $tools, false, $turnTokens);
                }
                $servedBy = (string) $message->model;
                $stopReason = $message->stopReason;
                $usage = $message->usage;
                $context = (int) $usage->inputTokens + (int) ($usage->cacheReadInputTokens ?? 0) + (int) ($usage->cacheCreationInputTokens ?? 0) + (int) $usage->outputTokens;
                $totals['inputTokens'] += (int) $usage->inputTokens;
                $totals['cachedTokens'] += (int) ($usage->cacheReadInputTokens ?? 0);
                $totals['cacheWriteTokens'] += (int) ($usage->cacheCreationInputTokens ?? 0);
                $totals['outputTokens'] += (int) $usage->outputTokens;
                $totals['webSearches'] += (int) ($usage->serverToolUse?->webSearchRequests ?? 0);

                if ($stopReason === 'refusal') {
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $message->content];
                // La boucle cote serveur (recherche web) s'est mise en pause: la meme demande la reprend.
                if ($stopReason === 'pause_turn') {
                    continue;
                }

                $results = [];
                foreach ($message->content as $block) {
                    if ($block->type !== 'tool_use') {
                        continue;
                    }
                    $input = is_array($block->input) ? $block->input : (array) json_decode((string) json_encode($block->input), true);
                    if ($block->name === $resultTool) {
                        return ['result' => $input, 'model' => $servedBy, 'stopReason' => $stopReason] + $totals;
                    }
                    if ($block->name === 'search_open_food_facts' && $searchOpenFoodFacts !== null) {
                        ++$totals['openSearches'];
                        try {
                            $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => $searchOpenFoodFacts((string) ($input['query'] ?? ''))];
                        } catch (\Throwable $exception) {
                            $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => 'Open Food Facts could not be reached: ' . $exception->getMessage(), 'isError' => true];
                        }
                        continue;
                    }
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => 'Unknown tool.', 'isError' => true];
                }
                if ($results !== []) {
                    $messages[] = ['role' => 'user', 'content' => $results];
                    continue;
                }
                if ($stopReason === 'max_tokens' || $nudged) {
                    break;
                }
                // Le modele a repondu en texte sans enregistrer: un seul rappel.
                $nudged = true;
                $messages[] = ['role' => 'user', 'content' => 'Record the result now by calling ' . $resultTool . ', with one entry per item of the request.'];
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

        return ['result' => null, 'model' => $servedBy, 'stopReason' => $stopReason] + $totals;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     */
    private function request(string $model, string $system, array $messages, array $tools, bool $withFallback, int $maxTokens): object
    {
        // Le debut de la demande (consignes, outils, liste des produits) est repris a chaque tour de la
        // boucle: mis en cache, il est facture bien moins cher aux tours suivants.
        if ($withFallback) {
            return $this->client()->beta->messages->create(
                maxTokens: $maxTokens,
                messages: $messages,
                model: $model,
                system: $system,
                tools: $tools,
                outputConfig: ['effort' => 'medium'],
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: 'default',
                betas: [self::FALLBACK_BETA],
            );
        }

        return $this->client()->messages->create(
            maxTokens: $maxTokens,
            messages: $messages,
            model: $model,
            system: $system,
            tools: $tools,
            outputConfig: ['effort' => 'medium'],
            cacheControl: ['type' => 'ephemeral'],
        );
    }

    private function client(): Client
    {
        // Une recherche sur le web se deroule chez Anthropic pendant l'appel: elle peut durer plusieurs minutes.
        return $this->client ??= new Client(
            apiKey: trim((string) $this->claudeApiKey),
            requestOptions: ['transporter' => new Psr18Client(HttpClient::create(['timeout' => 300, 'max_duration' => 600]))],
        );
    }
}
