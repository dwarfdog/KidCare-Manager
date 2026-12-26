<?php

namespace App\Service\Course\Ai;

use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\BadRequestException;
use App\Service\Course\External\CourseExternalException;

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

    public function __construct(private readonly AnthropicGateway $gateway)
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

        // Arrondi avant la partie entiere: 0,075 / 0,000025 ne doit pas donner 2 999 par erreur d'arrondi.
        return (int) max(0, min($maxTokens, floor(round($room / CourseAiPricing::outputRate($model), 3))));
    }

    public function isConfigured(): bool
    {
        return $this->gateway->isConfigured();
    }

    public function research(string $model, string $system, string $instruction, array $resultSchema, callable $searchOpenFoodFacts, int $maxWebSearches, ?float $maxCost = null, string $stable = ''): array
    {
        return $this->run($model, $system, $stable, $instruction, 'record_products', 'Record the final result: one entry per product of the request. Call it exactly once, when the research is finished; nothing is saved otherwise.', $resultSchema, $searchOpenFoodFacts, $maxWebSearches, self::MAX_TOKENS, 0, $maxCost);
    }

    public function ask(string $model, string $system, string $instruction, string $resultTool, string $resultDescription, array $resultSchema, int $maxWebSearches = 0, int $maxTokens = 16000, int $maxWebFetches = 0, ?float $maxCost = null, string $stable = ''): array
    {
        return $this->run($model, $system, $stable, $instruction, $resultTool, $resultDescription, $resultSchema, null, $maxWebSearches, $maxTokens, $maxWebFetches, $maxCost);
    }

    /**
     * @param array<string, mixed>          $resultSchema
     * @param (callable(string): string)|null $searchOpenFoodFacts
     *
     * @return array{result: ?array<string, mixed>, model: string, stopReason: ?string, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int, webSearches: int, openSearches: int, turns: int, cost: float}
     */
    private function run(string $model, string $system, string $stable, string $instruction, string $resultTool, string $resultDescription, array $resultSchema, ?callable $searchOpenFoodFacts, int $maxWebSearches, int $maxTokens, int $maxWebFetches = 0, ?float $maxCost = null): array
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

        // Mis en cache: les outils et les consignes, puis le debut de la demande que l'appelant dit commun a plusieurs
        // demandes. Le bloc final n'y entre que si la demande a plusieurs tours (recherches): seule, elle paierait
        // l'ecriture (25 % de plus) sans jamais rien relire.
        $prefix = json_encode($tools) . $system;
        $systemBlocks = [AnthropicGateway::stableBlock($system, (string) json_encode($tools))];
        $severalTurns = $searchOpenFoodFacts !== null || $maxWebSearches > 0 || $maxWebFetches > 0;
        $content = $stable !== '' ? [AnthropicGateway::stableBlock($stable, $prefix), ['type' => 'text', 'text' => $instruction]] : $instruction;
        $messages = [['role' => 'user', 'content' => $content]];
        $totals = ['inputTokens' => 0, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 0, 'webSearches' => 0, 'openSearches' => 0, 'turns' => 0, 'cost' => 0.0];
        $useFallback = AnthropicGateway::offersFallback($model);
        $servedBy = $model;
        $stopReason = null;
        $nudged = false;
        $retried = false;
        $context = 0;
        $fetched = 0;

        try {
            while ($totals['turns'] < self::MAX_TURNS) {
                $turnTokens = $maxTokens;
                if ($maxCost !== null && $totals['turns'] > 0) {
                    // La somme reservee ne doit pas etre depassee: ce tour ne recoit que la longueur de reponse
                    // qu'elle permet encore, une fois compte ce qu'il relit (echanges precedents, recherches
                    // restantes).
                    $last = end($messages);
                    $pending = CourseAiPricing::tokens((string) json_encode(is_array($last) && ($last['role'] ?? '') === 'user' ? $last['content'] : ''));
                    $turnTokens = self::turnTokens($maxCost, $totals['cost'], $model, $context + $pending, max(0, $maxWebSearches - $totals['webSearches']), max(0, $maxWebFetches - $fetched), $maxTokens);
                    if ($turnTokens < self::MIN_TURN_TOKENS) {
                        $stopReason = 'budget';
                        break;
                    }
                }
                ++$totals['turns'];
                try {
                    $message = $this->request($model, $systemBlocks, $messages, $tools, $useFallback, $turnTokens, $severalTurns);
                } catch (BadRequestException $exception) {
                    if (!$useFallback || AnthropicGateway::needsDataRetention($exception)) {
                        throw $exception;
                    }
                    // L'entree avec repli est refusee pour ce compte ou ce modele: la boucle continue sans elle.
                    $useFallback = false;
                    $message = $this->request($model, $systemBlocks, $messages, $tools, false, $turnTokens, $severalTurns);
                }
                $servedBy = (string) $message->model;
                $stopReason = $message->stopReason;
                $usage = $message->usage;
                $context = (int) $usage->inputTokens + (int) ($usage->cacheReadInputTokens ?? 0) + (int) ($usage->cacheCreationInputTokens ?? 0) + (int) $usage->outputTokens;
                $turn = [
                    'inputTokens' => (int) $usage->inputTokens,
                    'cachedTokens' => (int) ($usage->cacheReadInputTokens ?? 0),
                    'cacheWriteTokens' => (int) ($usage->cacheCreationInputTokens ?? 0),
                    'outputTokens' => (int) $usage->outputTokens,
                    'webSearches' => (int) ($usage->serverToolUse?->webSearchRequests ?? 0),
                ];
                foreach ($turn as $counter => $count) {
                    $totals[$counter] += $count;
                }
                // Chaque tour a son prix: celui du modele qui l'a servi, a sa propre longueur, et rien s'il est decline
                // sans frais.
                if (AnthropicGateway::isBilled($stopReason, AnthropicGateway::refusalCategory($message), $turn['outputTokens'])) {
                    $totals['cost'] += CourseAiPricing::exactCost(['model' => $servedBy] + $turn);
                }
                $fetched += (int) ($usage->serverToolUse?->webFetchRequests ?? 0);

                if ($stopReason === 'refusal') {
                    break;
                }
                // La reponse ne suit pas le schema (depuis les modeles 5.6): elle est ecartee, ses outils ne sont pas
                // executes, et la meme demande repart une seule fois.
                if ($stopReason === 'schema_enforcement_failed') {
                    if ($retried) {
                        break;
                    }
                    $retried = true;
                    continue;
                }
                // Renvoye tel que recu, reflexion comprise: les modeles 5.6 refusent (400) un tour precedent modifie.
                $messages[] = ['role' => 'assistant', 'content' => $message->content];
                // La boucle cote serveur (recherche web) s'est mise en pause: la meme demande la reprend.
                if ($stopReason === 'pause_turn') {
                    continue;
                }

                // Reponse coupee: l'appel d'outil qu'elle porte peut etre inacheve, rien n'en est garde.
                if (!in_array($stopReason, ['tool_use', 'end_turn'], true)) {
                    break;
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
                            $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => 'Open Food Facts could not be reached.' . ($exception instanceof CourseExternalException ? ' ' . $exception->getMessage() : ''), 'isError' => true];
                        }
                        continue;
                    }
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => 'Unknown tool.', 'isError' => true];
                }
                if ($results !== []) {
                    $messages[] = ['role' => 'user', 'content' => $results];
                    continue;
                }
                if ($nudged) {
                    break;
                }
                // Le modele a repondu en texte sans enregistrer: un seul rappel.
                $nudged = true;
                $messages[] = ['role' => 'user', 'content' => 'Record the result now by calling ' . $resultTool . ', with one entry per item of the request.'];
            }
        } catch (APIException|CourseAiException $exception) {
            // Les tours deja rendus sont factures par Anthropic meme si le suivant echoue: leur compte suit.
            throw ($exception instanceof APIException ? AnthropicGateway::exception($exception) : $exception)->withSpent(['model' => $servedBy] + $totals);
        }

        return ['result' => null, 'model' => $servedBy, 'stopReason' => $stopReason] + $totals;
    }

    /**
     * @param list<array<string, mixed>> $system
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     */
    private function request(string $model, array $system, array $messages, array $tools, bool $withFallback, int $maxTokens, bool $severalTurns): object
    {
        // Toute la demande est reprise a chaque tour de la boucle: mise en cache, elle est facturee bien moins
        // cher aux tours suivants.
        $cacheControl = $severalTurns ? ['type' => 'ephemeral'] : null;
        // Une recherche sur le web se deroule chez Anthropic pendant l'appel: elle peut durer plusieurs minutes.
        $client = $this->gateway->client(300, 600);
        if ($withFallback) {
            return AnthropicGateway::send(static fn (): object => $client->beta->messages->create(
                maxTokens: $maxTokens,
                messages: $messages,
                model: $model,
                system: $system,
                tools: $tools,
                outputConfig: ['effort' => 'medium'],
                cacheControl: $cacheControl,
                fallbacks: 'default',
                betas: [AnthropicGateway::FALLBACK_BETA],
            ));
        }

        return AnthropicGateway::send(static fn (): object => $client->messages->create(
            maxTokens: $maxTokens,
            messages: $messages,
            model: $model,
            system: $system,
            tools: $tools,
            outputConfig: ['effort' => 'medium'],
            cacheControl: $cacheControl,
        ));
    }
}
