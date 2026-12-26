<?php

namespace App\Tests\Unit\Bank;

use App\Service\EnableBankingClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EnableBankingClientTest extends TestCase
{
    public function testRequestsAreSignedAndTransactionsFollowThePagination(): void
    {
        $pem = $this->testKey();
        $key = openssl_pkey_get_private($pem);
        self::assertNotFalse($key);
        self::assertTrue(EnableBankingClient::isPrivateKey($pem));
        self::assertFalse(EnableBankingClient::isPrivateKey('pas une cle'));

        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers']];
            $page = count($calls);

            return new MockResponse(json_encode($page === 1
                ? ['transactions' => [['entry_reference' => 'A']], 'continuation_key' => 'next']
                : ['transactions' => [['entry_reference' => 'B']], 'continuation_key' => null]), ['http_code' => 200]);
        });

        $transactions = (new EnableBankingClient($http))->transactions('app-123', $pem, 'uid/1', new \DateTimeImmutable('2026-11-01'));

        self::assertSame(['A', 'B'], array_column($transactions, 'entry_reference'));
        self::assertCount(2, $calls);
        self::assertStringStartsWith('https://api.enablebanking.com/accounts/uid%2F1/transactions?', $calls[0]['url']);
        self::assertStringContainsString('date_from=2026-11-01', $calls[0]['url']);
        self::assertStringContainsString('continuation_key=next', $calls[1]['url']);

        $authorization = '';
        foreach ($calls[0]['headers'] as $header) {
            if (stripos($header, 'authorization:') === 0) {
                $authorization = trim(substr($header, strlen('authorization:')));
            }
        }
        self::assertStringStartsWith('Bearer ', $authorization);
        [$head, $payload, $signature] = explode('.', substr($authorization, 7));
        $decode = static fn (string $part): array => json_decode(base64_decode(strtr($part, '-_', '+/')), true);
        self::assertSame(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'app-123'], $decode($head));
        self::assertSame('enablebanking.com', $decode($payload)['iss']);
        self::assertSame('api.enablebanking.com', $decode($payload)['aud']);
        self::assertSame(1, openssl_verify($head . '.' . $payload, base64_decode(strtr($signature, '-_', '+/')), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256));
    }

    public function testAnApiErrorBecomesAReadableException(): void
    {
        $pem = $this->testKey();
        $key = openssl_pkey_get_private($pem);
        self::assertNotFalse($key);
        $http = new MockHttpClient(new MockResponse(json_encode(['message' => 'Session expired', 'code' => 401]), ['http_code' => 401]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Session expired');
        (new EnableBankingClient($http))->banks('app-123', $pem, 'FR');
    }

    /** Une panne de reseau: ni adresse appelee (elle porte le numero du compte), ni texte technique a l'ecran. */
    public function testANetworkFailureIsSaidWithoutTheCalledAddress(): void
    {
        $http = new MockHttpClient(static fn () => throw new \Symfony\Component\HttpClient\Exception\TransportException('Could not resolve host for "https://api.enablebanking.com/accounts/uid-secret/transactions".'));
        try {
            (new EnableBankingClient($http))->transactions('app-123', $this->testKey(), 'uid-secret', new \DateTimeImmutable('2026-01-01'));
            self::fail('La panne devait etre dite.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Le prestataire de synchronisation ne répond pas : rien n\'a été récupéré. Réessayez dans quelques minutes.', $exception->getMessage());
        }
    }

    /** Cle RSA jetable, generee pour ces tests uniquement: elle ne donne acces a rien. */
    private function testKey(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../fixtures/enable-banking-test-key.pem');
    }
}
