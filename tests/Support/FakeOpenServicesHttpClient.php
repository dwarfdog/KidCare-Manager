<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Remplace les services ouverts (Open Food Facts...) dans les tests: aucune demande ne sort.
 *
 * Une adresse qui contient une des cles de $responses recoit la reponse posee par le test; les autres, une reponse
 * vide.
 */
final class FakeOpenServicesHttpClient extends MockHttpClient
{
    /** @var array<string, array<mixed>> reponse JSON par morceau d'adresse */
    public static array $responses = [];

    /** @var list<string> adresses demandees */
    public static array $requests = [];

    public function __construct()
    {
        parent::__construct(static function (string $method, string $url): MockResponse {
            self::$requests[] = $url;
            foreach (self::$responses as $needle => $body) {
                if (str_contains($url, $needle)) {
                    // Un fichier (image): son contenu brut, sous la cle "__raw".
                    if (isset($body['__raw'])) {
                        return new MockResponse((string) $body['__raw'], ['http_code' => 200, 'response_headers' => ['content-type' => (string) ($body['__type'] ?? 'image/png')]]);
                    }

                    return new MockResponse((string) json_encode($body), ['http_code' => 200]);
                }
            }

            return new MockResponse('{}', ['http_code' => 404]);
        });
    }
}
