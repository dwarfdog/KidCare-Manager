<?php

namespace App\Tests\Functional;

use App\Service\QueryStringLogProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Yaml\Yaml;

/**
 * Les journaux de l'application ne gardent ni ce qui suit le « ? » d'une adresse (commune, position, recherche), ni les
 * demandes faites aux services exterieurs.
 */
final class LogPrivacyTest extends WebTestCase
{
    public function testARequestIsLoggedWithoutItsQueryString(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $logger = static::getContainer()->get('monolog.logger.request');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($kept = new TestHandler());

        $client->request('GET', '/login?lieu=Zorblax-ville&lat=48.123456');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/adresse-inconnue?lieu=Zorblax-ville', [], [], ['HTTP_REFERER' => 'http://localhost/courses/stores/nearby?place=Zorblax-ville']);
        self::assertResponseStatusCodeSame(404);

        $lines = implode("\n", array_map(static fn (LogRecord $record): string => (string) json_encode($record->toArray(), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES) . (string) ($record->context['exception'] ?? ''), $kept->getRecords()));
        self::assertStringContainsString('/login', $lines);
        self::assertStringContainsString('No route found', $lines);
        self::assertStringNotContainsString('Zorblax', $lines);
        self::assertStringNotContainsString('48.123456', $lines);
    }

    public function testAddressesInMessagesAndErrorsLoseTheirQueryStringToo(): void
    {
        $clean = static fn (string $message, array $context = []): LogRecord => (new QueryStringLogProcessor())(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, $message, $context));

        self::assertSame('Appel de "https://exemple.test/search" refusé. Pourquoi ?', $clean('Appel de "https://exemple.test/search?q=Zorblax&format=json" refusé. Pourquoi ?')->message);
        self::assertSame(['request_uri' => '/courses', 'more' => ['url' => 'https://exemple.test/a'], 'count' => 3], $clean('x', ['request_uri' => '/courses?q=Zorblax', 'more' => ['url' => 'https://exemple.test/a?b=Zorblax'], 'count' => 3])->context);

        // Une erreur sans adresse reste telle quelle; une erreur qui en porte une est redite sans elle, cause comprise.
        $plain = new \RuntimeException('Panne');
        self::assertSame($plain, $clean('x', ['exception' => $plain])->context['exception']);
        $told = $clean('x', ['exception' => new \RuntimeException('Panne', 0, new \RuntimeException('404 pour "https://exemple.test/a?q=Zorblax".'))])->context['exception'];
        self::assertStringNotContainsString('Zorblax', print_r($told, true));
        self::assertStringContainsString('https://exemple.test/a', print_r($told, true));
        // Une page introuvable reste une page introuvable: la production ne la journalise pas (excluded_http_codes).
        $missing = $clean('x', ['exception' => new NotFoundHttpException('No route (from "http://localhost/a?q=Zorblax")')])->context['exception'];
        self::assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $missing);
        self::assertSame([404, 'No route (from "http://localhost/a")'], [$missing->getStatusCode(), $missing->getMessage()]);
    }

    public function testNoFileKeepsTheRequestsToOutsideServicesAndTheDevelopmentLogIsKeptAFewDaysOnly(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2) . '/config/packages/monolog.yaml');
        foreach (['dev', 'test', 'prod'] as $environment) {
            $handlers = $config['when@' . $environment]['monolog']['handlers'];
            self::assertContains('!http_client', $handlers['main']['channels'], $environment);
        }
        $development = $config['when@dev']['monolog']['handlers']['main'];
        self::assertSame('rotating_file', $development['type']);
        self::assertGreaterThan(0, $development['max_files']);
        self::assertLessThanOrEqual(7, $development['max_files']);
    }
}
