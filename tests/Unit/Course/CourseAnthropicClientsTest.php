<?php

namespace App\Tests\Unit\Course;

use Anthropic\Client;
use App\Entity\CourseSettings;
use App\Service\Course\Ai\AnthropicBatchClient;
use App\Service\Course\Ai\AnthropicGateway;
use App\Service\Course\Ai\AnthropicProductClient;
use App\Service\Course\Ai\AnthropicReceiptClient;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiPricing;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\Ai\CourseLabelAiReader;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\Recognition\CourseLineHinter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Les vrais clients de Claude et le vrai SDK, sur un transport factice: rien ne part sur le reseau. */
final class CourseAnthropicClientsTest extends TestCase
{
    /** @var list<\stdClass> corps des demandes envoyees */
    private array $sent = [];

    /** Un nouveau compte lit ses tickets et recherche ses articles avec Opus 5.6; un modele inconnu y revient aussi. */
    public function testANewAccountStartsWithOpus56(): void
    {
        $settings = new CourseSettings();
        self::assertSame(['claude-opus-5-6', 'claude-opus-5-6'], [$settings->getAiModel(), $settings->getProductAiModel()]);
        self::assertSame('claude-opus-5-6', $settings->setAiModel('inconnu')->getAiModel());
        $default = array_values(array_filter(CourseAiPricing::models(), static fn (array $model): bool => $model['default']));
        self::assertSame(['claude-opus-5-6'], array_column($default, 'id'));
        self::assertStringContainsString('Le modèle par défaut', $default[0]['note']);
    }

    public function testTheNewModelsArePricedAndOffered(): void
    {
        self::assertSame('Claude Opus 5.6', CourseSettings::AI_MODELS['claude-opus-5-6']);
        self::assertSame('Claude Sonnet 5.6', CourseSettings::AI_MODELS['claude-sonnet-5-6']);
        self::assertSame('claude-opus-5-6', (new CourseSettings())->setAiModel('claude-opus-5-6')->getAiModel());
        self::assertSame('claude-opus-5-6', (new CourseSettings())->setProductAiModel('claude-opus-5-6')->getProductAiModel());
        self::assertTrue(AnthropicGateway::offersFallback('claude-opus-5-6'));
        self::assertTrue(AnthropicGateway::offersFallback('claude-sonnet-5-6'));

        $million = ['inputTokens' => 1_000_000, 'outputTokens' => 1_000_000, 'cachedTokens' => 1_000_000];
        self::assertSame(24.2, CourseAiPricing::cost(['model' => 'claude-opus-5-6'] + $million));
        self::assertSame(12.1, CourseAiPricing::cost(['model' => 'claude-sonnet-5-6'] + $million));
        // Servi par le repli Opus 5: 5 $ et 25 $, et non le prix du modele par defaut.
        self::assertSame(30.5, CourseAiPricing::cost(['model' => 'claude-opus-5'] + $million));
        self::assertSame(CourseAiPricing::ceiling('claude-opus-5-5', 10_000, 16_000), CourseAiPricing::ceiling('claude-opus-5-6', 10_000, 16_000));
        foreach (CourseAiPricing::models() as $model) {
            self::assertNotSame('', $model['note'], $model['id']);
        }
    }

    public function testEarlierTurnsAreSentBackUnchanged(): void
    {
        $content = <<<'JSON'
            [
              {"type":"thinking","thinking":"","signature":"c2lnbmF0dXJl/+=="},
              {"type":"text","text":"Je cherche « été » / web.","citations":null},
              {"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{"query":"café 250 g"},"caller":{"type":"direct"}},
              {"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","caller":{"type":"direct"},"content":[{"type":"web_search_result","url":"https://example.org/a","title":"A","encrypted_content":"abc","page_age":null}]},
              {"type":"thinking","thinking":"","signature":"c2Vjb25k"},
              {"type":"tool_use","id":"toolu_1","name":"search_open_food_facts","input":{"query":"café moulu"},"caller":{"type":"direct"}},
              {"type":"tool_use","id":"toolu_2","name":"unknown_tool","input":{},"caller":{"type":"direct"}}
            ]
            JSON;
        $client = new AnthropicProductClient($this->gateway([$this->message($content, 'tool_use'), $this->message($this->record(), 'tool_use')]));

        $response = $client->research('claude-opus-5-6', 'system', 'instruction', $this->schema(), static fn (string $query): string => 'found ' . $query, 2);

        self::assertSame(['name' => 'Café'], $response['result']);
        self::assertCount(2, $this->sent);
        [$first, $second] = $this->sent;
        self::assertEquals(json_decode($content), $second->messages[1]->content);
        // assertEquals confond {} et []: le texte JSON les distingue.
        self::assertSame(json_encode(json_decode($content)[6]->input), json_encode($second->messages[1]->content[6]->input));
        self::assertEquals($first->messages[0], $second->messages[0]);
        self::assertEquals($first->tools, $second->tools);
        self::assertEquals($first->system, $second->system);
        self::assertSame(['tool_result', 'tool_result'], array_column($second->messages[2]->content, 'type'));
        // Rien de ce que les modeles 5.6 refusent.
        foreach ($this->sent as $body) {
            self::assertSame('default', $body->fallbacks);
            self::assertSame('medium', $body->output_config->effort);
            foreach (['thinking', 'tool_choice', 'temperature', 'top_p', 'top_k', 'speed'] as $field) {
                self::assertObjectNotHasProperty($field, $body);
            }
        }
    }

    public function testAnAnswerOutsideTheSchemaIsDroppedAndAskedOnceMore(): void
    {
        $failed = $this->message($this->record('Faux'), 'schema_enforcement_failed');
        $client = new AnthropicProductClient($this->gateway([$failed, $this->message($this->record(), 'tool_use')]));
        $response = $client->ask('claude-opus-5-6', 'system', 'instruction', 'record_products', 'Record.', $this->schema());
        self::assertSame([['name' => 'Café'], 2, 200], [$response['result'], $response['turns'], $response['inputTokens']]);
        self::assertCount(1, $this->sent[1]->messages);

        $client = new AnthropicProductClient($this->gateway([$failed, $failed]));
        $response = $client->ask('claude-opus-5-6', 'system', 'instruction', 'record_products', 'Record.', $this->schema());
        self::assertSame([null, 'schema_enforcement_failed', 2], [$response['result'], $response['stopReason'], $response['turns']]);
    }

    public function testACutAnswerIsNotKept(): void
    {
        $client = new AnthropicProductClient($this->gateway([$this->message($this->record(), 'max_tokens')]));
        $response = $client->ask('claude-opus-5-6', 'system', 'instruction', 'record_products', 'Record.', $this->schema());
        self::assertSame([null, 'max_tokens', 1], [$response['result'], $response['stopReason'], $response['turns']]);
    }

    public function testAReceiptIsReadFromTheLastTextBlock(): void
    {
        $content = '[{"type":"thinking","thinking":"","signature":"eA=="},{"type":"text","text":"{\"a\":"},{"type":"text","text":"{\"a\":1}"}]';
        $client = new AnthropicReceiptClient($this->gateway([$this->message($content, 'end_turn'), $this->message($content, 'schema_enforcement_failed')]));

        self::assertSame('{"a":1}', $client->send('claude-opus-5-6', 'system', 'instruction', [], $this->schema())['json']);
        $response = $client->send('claude-opus-5-6', 'system', 'instruction', [], $this->schema());
        self::assertSame([null, 'schema_enforcement_failed'], [$response['json'], $response['stopReason']]);
    }

    public function testTheStableStartIsMarkedForTheCache(): void
    {
        $mark = (object) ['type' => 'ephemeral'];
        $system = str_repeat('Consigne. ', 210);
        // Lecture d'un ticket: les consignes seules, jamais l'image ni le texte.
        foreach (['claude-opus-5-6', 'claude-haiku-5-5'] as $model) {
            $client = new AnthropicReceiptClient($this->gateway([$this->message('[{"type":"text","text":"{}"}]', 'end_turn', 40, 1200)]));
            $response = $client->send($model, $system, 'instruction', [['mediaType' => 'image/png', 'data' => 'AA==']], $this->schema());
            self::assertEquals([(object) ['type' => 'text', 'text' => $system, 'cache_control' => $mark]], $this->sent[0]->system);
            self::assertSame(1, $this->marks());
            self::assertSame([100, 1200, 40], [$response['inputTokens'], $response['cachedTokens'], $response['cacheWriteTokens']]);
        }

        // Demande a un seul tour (rangement, lignes de ticket): consignes et debut commun, pas la fin.
        foreach (['claude-opus-5-6', 'claude-haiku-5-5'] as $model) {
            $client = new AnthropicProductClient($this->gateway([$this->message($this->record(), 'tool_use')]));
            $client->ask($model, $system, "\n\nfin", 'record_products', 'Record.', $this->schema(), stable: 'début');
            self::assertEquals($mark, $this->sent[0]->system[0]->cache_control);
            self::assertEquals([(object) ['type' => 'text', 'text' => 'début', 'cache_control' => $mark], (object) ['type' => 'text', 'text' => "\n\nfin"]], $this->sent[0]->messages[0]->content);
            self::assertSame(2, $this->marks());
        }

        // Recherche sur le web: plusieurs tours, la fin de la demande est mise en cache aussi (quatre reperes au plus).
        $client = new AnthropicProductClient($this->gateway([$this->message($this->record(), 'tool_use')]));
        $client->research('claude-opus-5-6', $system, 'fin', $this->schema(), static fn (string $query): string => '', 2, stable: 'début');
        self::assertEquals($mark, $this->sent[0]->cache_control);
        self::assertSame(3, $this->marks());
    }

    public function testEachUseIsMarkedExceptTheShelfLabelTooShortForTheCache(): void
    {
        $marked = [];
        foreach ([CourseAiReader::class, CourseLabelAiReader::class, CourseProductResearcher::class, CourseCatalogueTidier::class, CourseDayPriceFinder::class, CourseLineHinter::class] as $class) {
            $system = (new \ReflectionClassConstant($class, 'SYSTEM'))->getValue();
            $marked[] = isset(AnthropicGateway::stableBlock($system)['cacheControl']);
        }
        self::assertSame([true, false, true, true, true, true], $marked);
    }

    public function testWhatTheCacheSaves(): void
    {
        // Opus 5.6: 4 $ le million; relu 0,20 $, ecrit 5 $.
        self::assertEqualsWithDelta(3.8 - 1.0, CourseAiPricing::cacheSaving('claude-opus-5-6', 2_000_000, 1_000_000, 1_000_000), 0.000001);
        self::assertEqualsWithDelta(-0.001, CourseAiPricing::cacheSaving('claude-opus-5-6', 5000, 0, 1000), 0.000001);
        // Le gain annonce est exactement l'ecart entre le prix sans cache et le prix compte.
        foreach (array_keys(CourseSettings::AI_MODELS) as $model) {
            $with = CourseAiPricing::cost(['model' => $model, 'inputTokens' => 100_000, 'cachedTokens' => 2_000_000, 'cacheWriteTokens' => 300_000, 'outputTokens' => 0]);
            $without = CourseAiPricing::cost(['model' => $model, 'inputTokens' => 2_400_000, 'outputTokens' => 0]);
            self::assertEqualsWithDelta($without - $with, CourseAiPricing::cacheSaving($model, 2_400_000, 2_000_000, 300_000), 0.0002, $model);
        }
        // Haiku: le tarif long se juge a chaque tour. Trois tours de 60 000 jetons restent au tarif court; le cout
        // enregistre le dit.
        $turn = ['model' => 'claude-haiku-5-5', 'inputTokens' => 10_000, 'cachedTokens' => 50_000, 'outputTokens' => 1_000, 'webSearches' => 1];
        self::assertEqualsWithDelta(3 * 50_000 * 0.09 / 1_000_000, CourseAiPricing::cacheSaving('claude-haiku-5-5', 180_000, 150_000, 0, false, 3 * CourseAiPricing::exactCost($turn), 3_000, 3), 0.000001);
        $long = ['inputTokens' => 60_000, 'cachedTokens' => 120_000] + $turn;
        self::assertEqualsWithDelta(120_000 * 0.45 / 1_000_000, CourseAiPricing::cacheSaving('claude-haiku-5-5', 180_000, 120_000, 0, false, CourseAiPricing::exactCost($long), 1_000, 1), 0.000001);
    }

    /** Nombre de reperes de cache dans la derniere demande envoyee. */
    private function marks(): int
    {
        return substr_count((string) json_encode(end($this->sent)), '"cache_control":{"type":"ephemeral"}');
    }

    public function testTheDataRetentionRefusalIsExplained(): void
    {
        $refusal = new MockResponse('{"type":"error","error":{"type":"invalid_request_error","message":"In order to access this model, your organization or workspace must have data retention enabled."}}', ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']]);
        foreach (['receipt', 'product'] as $kind) {
            $gateway = $this->gateway([clone $refusal]);
            try {
                $kind === 'receipt'
                    ? (new AnthropicReceiptClient($gateway))->send('claude-opus-5-6', 'system', 'instruction', [], $this->schema())
                    : (new AnthropicProductClient($gateway))->ask('claude-opus-5-6', 'system', 'instruction', 'record_products', 'Record.', $this->schema());
                self::fail('Le refus doit remonter.');
            } catch (CourseAiException $exception) {
                self::assertStringContainsString('conservées 30 jours', $exception->getMessage());
            }
            // Le refus vaut avec ou sans repli: la demande n'est pas rejouee.
            self::assertCount(1, $this->sent);
        }
    }

    public function testAnotherBadRequestIsStillReplayedWithoutFallback(): void
    {
        $refusal = new MockResponse('{"type":"error","error":{"type":"invalid_request_error","message":"fallbacks: not available"}}', ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']]);
        $client = new AnthropicReceiptClient($this->gateway([$refusal, $this->message('[{"type":"text","text":"{}"}]', 'end_turn')]));

        self::assertSame('{}', $client->send('claude-sonnet-5-6', 'system', 'instruction', [], $this->schema())['json']);
        self::assertObjectHasProperty('fallbacks', $this->sent[0]);
        self::assertObjectNotHasProperty('fallbacks', $this->sent[1]);
    }

    /**
     * Une demande = un envoi: jamais repris en silence.
     *
     * Sans reponse, l'echec le dit (le maximum reserve reste compte); un refus ou une connexion jamais etablie, non.
     *
     * @dataProvider failures
     */
    public function testAFailedDemandIsSentOnceAndSaysWhetherItCouldBeBilled(\Closure $response, bool $unanswered): void
    {
        foreach (['receipt', 'product'] as $kind) {
            $attempts = 0;
            $http = new MockHttpClient(static function () use (&$attempts, $response): MockResponse {
                ++$attempts;

                return $response();
            });
            $gateway = new AnthropicGateway('test');
            foreach ([[180, 300], [300, 600]] as [$timeout, $duration]) {
                // Le client de l'application lui-meme, avec ses reglages; seul le transport est remplace.
                $client = $gateway->client($timeout, $duration);
                $options = (new \ReflectionProperty($client, 'options'))->getValue($client);
                $options->transporter = new Psr18Client($http);
            }
            try {
                $kind === 'receipt'
                    ? (new AnthropicReceiptClient($gateway))->send('claude-haiku-5-5', 'system', 'instruction', [], $this->schema())
                    : (new AnthropicProductClient($gateway))->ask('claude-haiku-5-5', 'system', 'instruction', 'record_products', 'Record.', $this->schema());
                self::fail('L\'échec doit remonter.');
            } catch (CourseAiException $exception) {
                self::assertSame([1, $unanswered], [$attempts, $exception->isUnanswered()], $kind . ': ' . $exception->getMessage());
                self::assertSame($unanswered, str_contains($exception->getMessage(), 'coût maximal reste compté'));
                // Seuls un compte a sa limite et une connexion jamais etablie valent un nouvel essai.
                self::assertSame(in_array($this->dataName(), ['limite du compte', 'serveur introuvable', 'connexion refusee'], true), $exception->isPassing());
            }
        }
    }

    /** @return iterable<string, array{\Closure, bool}> */
    public static function failures(): iterable
    {
        $error = static fn (int $status, string $type): \Closure => static fn (): MockResponse => new MockResponse('{"type":"error","error":{"type":"' . $type . '","message":"x"}}', ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        yield 'delai depasse' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Idle timeout reached for "https://api.anthropic.com/v1/messages".']), true];
        yield 'connexion coupee' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Recv failure: Connection was reset']), true];
        yield 'reponse coupee' => [static fn (): MockResponse => new MockResponse('{"id":"msg_1","type":"mess', ['response_headers' => ['content-type' => 'application/json']]), true];
        yield '500' => [$error(500, 'api_error'), true];
        yield '529' => [$error(529, 'overloaded_error'), true];
        yield '408' => [$error(408, 'timeout_error'), true];
        yield 'cle refusee' => [$error(401, 'authentication_error'), false];
        yield 'limite du compte' => [$error(429, 'rate_limit_error'), false];
        yield 'serveur introuvable' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Could not resolve host: api.anthropic.com']), false];
        yield 'connexion refusee' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Failed to connect to api.anthropic.com port 443 after 2 ms: Couldn\'t connect to server']), false];
    }

    /** Chaque tour a son prix: la longueur qui change le prix d'Haiku se juge tour par tour, pas sur leur somme. */
    /**
     * L'echec d'une recherche Open Food Facts est dit a Claude; le message technique d'une panne du serveur ne part
     * pas.
     */
    public function testATechnicalMessageIsNotSentToClaude(): void
    {
        $search = '[{"type":"tool_use","id":"toolu_1","name":"search_open_food_facts","input":{"query":"café"},"caller":{"type":"direct"}}]';
        foreach ([[new \LogicException('SQLSTATE /srv/secret'), false], [new \App\Service\Course\External\CourseExternalException('Service occupé.'), true]] as [$failure, $sent]) {
            $this->sent = [];
            $client = new AnthropicProductClient($this->gateway([$this->message($search, 'tool_use'), $this->message($this->record(), 'tool_use')]));
            $client->research('claude-opus-5-6', 'system', 'instruction', $this->schema(), static fn (): string => throw $failure, 2);
            $body = (string) json_encode($this->sent[1], \JSON_UNESCAPED_UNICODE);
            self::assertStringContainsString('Open Food Facts could not be reached.', $body);
            self::assertStringNotContainsString('SQLSTATE', $body);
            self::assertSame($sent, str_contains($body, 'Service occupé.'));
        }
    }

    public function testEachTurnIsPricedOnItsOwn(): void
    {
        $turn = static fn (string $content, string $stop, int $input, string $details = 'null', int $output = 10): MockResponse => new MockResponse('{"id":"msg_1","type":"message","role":"assistant","model":"claude-haiku-5-5","content":' . $content . ',"stop_reason":"' . $stop . '","stop_sequence":null,"stop_details":' . $details . ',"usage":{"input_tokens":' . $input . ',"output_tokens":' . $output . ',"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}', ['response_headers' => ['content-type' => 'application/json']]);
        $search = '[{"type":"tool_use","id":"toolu_1","name":"search_open_food_facts","input":{"query":"café"}}]';
        $client = new AnthropicProductClient($this->gateway([$turn($search, 'tool_use', 60_000), $turn($search, 'tool_use', 60_000), $turn($this->record(), 'tool_use', 60_000)]));
        $response = $client->research('claude-haiku-5-5', 'system', 'instruction', $this->schema(), static fn (string $query): string => 'rien', 2);
        $one = CourseAiPricing::exactCost(['model' => 'claude-haiku-5-5', 'inputTokens' => 60_000, 'outputTokens' => 10]);
        self::assertEqualsWithDelta(3 * $one, $response['cost'] ?? null, 0.000001);
        self::assertLessThan(CourseAiPricing::exactCost(['model' => 'claude-haiku-5-5', 'inputTokens' => 180_000, 'outputTokens' => 30]), $response['cost']);

        // Declinee avant toute reponse: facturee ou non selon la categorie, pour un ticket aussi.
        foreach (['cyber' => false, 'bio' => true] as $category => $billed) {
            $refusal = $turn('[]', 'refusal', 1000, '{"type":"refusal","category":"' . $category . '","explanation":null}', 0);
            self::assertSame($billed, (new AnthropicReceiptClient($this->gateway([$refusal])))->send('claude-haiku-5-5', 'system', 'instruction', [], $this->schema())['billed'] ?? null, $category);
        }
    }

    /**
     * Le lot part comme les demandes ordinaires, sans repli (il serait refuse), et ses resultats se relisent dans
     * n'importe quel ordre.
     */
    public function testABatchIsSentReadAndCancelledThroughTheSdk(): void
    {
        $json = ['response_headers' => ['content-type' => 'application/json']];
        $batch = static fn (string $status): MockResponse => new MockResponse('{"id":"msgbatch_1","type":"message_batch","processing_status":"' . $status . '","request_counts":{"processing":1,"succeeded":0,"errored":0,"canceled":0,"expired":0},"created_at":"2026-12-23T10:00:00Z","expires_at":"2026-12-24T10:00:00Z","ended_at":null,"archived_at":null,"cancel_initiated_at":null,"results_url":null}', $json);
        $message = static fn (string $content, string $stop, string $details, int $output): string => '{"type":"succeeded","message":{"id":"msg_1","type":"message","role":"assistant","model":"claude-opus-5-6","content":' . $content . ',"stop_reason":"' . $stop . '","stop_sequence":null,"stop_details":' . $details . ',"usage":{"input_tokens":100,"output_tokens":' . $output . ',"cache_read_input_tokens":40,"cache_creation_input_tokens":7}}}';
        $line = static fn (string $id, string $result): string => '{"custom_id":"' . $id . '","result":' . $result . '}' . "\n";
        $results = $line('B', '{"type":"expired"}')
            . $line('A', $message($this->record('Thé'), 'tool_use', 'null', 10))
            . $line('C', $message('[]', 'refusal', '{"type":"refusal","category":"cyber","explanation":null}', 0))
            . $line('D', $message('[]', 'refusal', '{"type":"refusal","category":"bio","explanation":null}', 0))
            . $line('E', '{"type":"errored","error":{"type":"error","request_id":null,"error":{"type":"invalid_request_error","message":"x"}}}')
            . $line('F', '{"type":"canceled"}')
            . $line('G', $message($this->record(), 'max_tokens', 'null', 10));
        $client = new AnthropicBatchClient($this->gateway([$batch('in_progress'), $batch('in_progress'), $batch('ended'), new MockResponse($results, ['response_headers' => ['content-type' => 'application/x-jsonl']]), $batch('canceling'), $batch('in_progress'),
            new MockResponse('{"type":"error","error":{"type":"not_found_error","message":"x"}}', ['http_code' => 404] + $json)]));

        $request = ['id' => 'A', 'model' => 'claude-opus-5-6', 'system' => str_repeat('consigne ', 400), 'stable' => '', 'instruction' => 'Range.', 'tool' => 'record_products', 'description' => 'Record.', 'schema' => $this->schema(), 'maxTokens' => 9000];
        self::assertSame('msgbatch_1', $client->submit([$request, ['id' => 'B'] + $request]));
        $sent = $this->sent[0]->requests[0];
        self::assertSame('A', $sent->custom_id);
        self::assertSame(['claude-opus-5-6', 9000, 'medium', 'Range.', true, 'ephemeral'], [$sent->params->model, $sent->params->max_tokens, $sent->params->output_config->effort, $sent->params->messages[0]->content, $sent->params->tools[0]->strict, $sent->params->system[0]->cache_control->type]);
        self::assertSame(['name'], $sent->params->tools[0]->input_schema->required);
        self::assertObjectNotHasProperty('fallbacks', $sent->params);

        self::assertFalse($client->ended('msgbatch_1'));
        self::assertTrue($client->ended('msgbatch_1'));
        $answers = iterator_to_array($client->results('msgbatch_1'));
        self::assertSame(['expired', 'succeeded', 'succeeded', 'succeeded', 'errored', 'canceled', 'succeeded'], array_column($answers, 'type'));
        self::assertSame([['name' => 'Thé'], 100, 40, 7, 10, true], [$answers['A']['response']['result'], $answers['A']['response']['inputTokens'], $answers['A']['response']['cachedTokens'], $answers['A']['response']['cacheWriteTokens'], $answers['A']['response']['outputTokens'], $answers['A']['response']['billed']]);
        // Declinee avant toute reponse: facturee ou non selon la categorie.
        self::assertSame([['cyber', false], ['bio', true]], [[$answers['C']['response']['category'], $answers['C']['response']['billed']], [$answers['D']['response']['category'], $answers['D']['response']['billed']]]);
        self::assertNull($answers['G']['response']['result']);
        self::assertStringContainsString('invalid_request_error', $answers['E']['error']);
        $client->cancel('msgbatch_1');
        self::assertStringContainsString('/v1/messages/batches/msgbatch_1/cancel', end($this->sent)->url ?? '');
        // Seule dans son lot, une demande n'ecrit rien en cache.
        $client->submit([$request]);
        self::assertObjectNotHasProperty('cache_control', end($this->sent)->requests[0]->params->system[0]);
        self::assertNull($client->ended('msgbatch_1'));

        // Moitie prix, sans le prix d'un modele de repli.
        self::assertSame(0.007, CourseAiPricing::cost(['model' => 'claude-opus-5-6', 'inputTokens' => 1000, 'outputTokens' => 500], true));
        self::assertSame(0.185, CourseAiPricing::batchCeiling('claude-opus-5-6', 10_000, 16_000));
        self::assertEqualsWithDelta(1.4, CourseAiPricing::cacheSaving('claude-opus-5-6', 2_000_000, 1_000_000, 1_000_000, true), 0.000001);
    }

    /** @param list<MockResponse> $responses */
    private function gateway(array $responses): AnthropicGateway
    {
        $this->sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $body = $options['body'] ?? '';
            if ($body instanceof \Closure) {
                $read = $body;
                $body = '';
                while (($chunk = $read(16384)) !== '') {
                    $body .= $chunk;
                }
            }
            $this->sent[] = $body !== '' ? json_decode((string) $body, false, 512, JSON_THROW_ON_ERROR) : (object) ['url' => $method . ' ' . $url];

            return array_shift($responses) ?? throw new \LogicException('Demande inattendue.');
        });
        $client = new Client(apiKey: 'test', requestOptions: ['transporter' => new Psr18Client($http)]);
        $gateway = new AnthropicGateway('test');
        (new \ReflectionProperty($gateway, 'clients'))->setValue($gateway, array_fill_keys(['300/600', '180/300', '120/300', '60/120', '120/600'], $client));

        return $gateway;
    }

    private function message(string $content, string $stopReason, int $written = 0, int $read = 0): MockResponse
    {
        return new MockResponse('{"id":"msg_1","type":"message","role":"assistant","model":"claude-opus-5-6","content":' . $content . ',"stop_reason":"' . $stopReason . '","stop_sequence":null,"stop_details":null,"usage":{"input_tokens":100,"output_tokens":10,"cache_read_input_tokens":' . $read . ',"cache_creation_input_tokens":' . $written . '}}', ['response_headers' => ['content-type' => 'application/json']]);
    }

    private function record(string $name = 'Café'): string
    {
        return '[{"type":"thinking","thinking":"","signature":"eA=="},{"type":"tool_use","id":"toolu_9","name":"record_products","input":{"name":"' . $name . '"}}]';
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]];
    }
}
