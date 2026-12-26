<?php

namespace App\Service\Course\External;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Appels HTTP de la partie Courses vers les services ouverts.
 *
 * Un seul endroit pour l'en-tete d'identification (un nom de logiciel generique: aucune donnee personnelle), le delai
 * d'attente et la transformation des erreurs en message lisible.
 */
final class CourseHttp
{
    private const USER_AGENT = 'CoursesMenage/1.0 (application familiale auto-hebergee)';

    public function __construct(private readonly HttpClientInterface $httpClient)
    {
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<mixed>
     */
    public function getJson(string $service, string $url, array $query = [], int $timeout = 20): array
    {
        return $this->request($service, 'GET', $url, ['query' => $query], $timeout);
    }

    /**
     * @param array<string, scalar> $form
     * @return array<mixed>
     */
    public function postFormJson(string $service, string $url, array $form, int $timeout = 20): array
    {
        return $this->request($service, 'POST', $url, ['body' => $form], $timeout);
    }

    /**
     * Telecharge un fichier (une image), redirections suivies.
     *
     * @param array<string, scalar|null> $query
     * @return array{body: string, type: string}|null null quand le fichier n'existe pas ou depasse la taille permise
     */
    public function getBinary(string $service, string $url, array $query = [], int $maxBytes = 3_000_000, int $timeout = 20): ?array
    {
        try {
            $response = $this->httpClient->request('GET', $url, [
                'query' => $query,
                'headers' => ['User-Agent' => self::USER_AGENT],
                'timeout' => $timeout,
                'max_duration' => $timeout * 2,
                'max_redirects' => 5,
            ]);
            $status = $response->getStatusCode();
            if ($status === 404) {
                return null;
            }
            if ($status >= 400) {
                throw new CourseExternalException(sprintf('%s a répondu par une erreur (%d).', $service, $status), $status);
            }
            $body = $response->getContent(false);
            if ($body === '' || strlen($body) > $maxBytes) {
                return null;
            }

            return ['body' => $body, 'type' => strtolower(trim(explode(';', $response->getHeaders(false)['content-type'][0] ?? '')[0]))];
        } catch (ExceptionInterface $exception) {
            throw new CourseExternalException(sprintf('%s n\'a pas pu être joint (réseau ou délai dépassé).', $service), 0, $exception);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array<mixed>
     */
    private function request(string $service, string $method, string $url, array $options, int $timeout): array
    {
        try {
            $response = $this->httpClient->request($method, $url, $options + [
                'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'],
                'timeout' => $timeout,
                'max_duration' => $timeout * 2,
            ]);
            $status = $response->getStatusCode();
            if ($status === 404) {
                return [];
            }
            if (in_array($status, [429, 502, 503, 504], true)) {
                throw new CourseExternalException(sprintf('%s est saturé ou indisponible pour le moment (réponse %d) : réessayez dans une minute.', $service, $status), $status);
            }
            if ($status >= 400) {
                throw new CourseExternalException(sprintf('%s a répondu par une erreur (%d).', $service, $status));
            }
            $data = json_decode($response->getContent(false), true);

            return is_array($data) ? $data : [];
        } catch (ExceptionInterface $exception) {
            throw new CourseExternalException(sprintf('%s n\'a pas pu être joint (réseau ou délai dépassé).', $service), 0, $exception);
        }
    }
}
