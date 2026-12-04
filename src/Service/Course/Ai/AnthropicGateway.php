<?php

namespace App\Service\Course\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Ce que les deux demandes a Claude ont en commun (lecture d'un ticket: AnthropicReceiptClient; recherche
 * avec outils: AnthropicProductClient): la cle, lue dans la variable d'environnement CLAUDE_API_KEY, le
 * client du SDK officiel d'Anthropic, les modeles pour lesquels le repli cote serveur est demande, et la
 * phrase montree a l'utilisateur quand l'API echoue. Un seul endroit: les deux ne peuvent plus diverger.
 */
final class AnthropicGateway
{
    /** En-tete beta du repli cote serveur ("fallbacks: default"). */
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Modeles pour lesquels le repli cote serveur est demande. */
    private const MODELS_WITH_FALLBACK = ['claude-opus-5-5', 'claude-sonnet-5-5'];

    /** @var array<string, Client> un client par couple de delais */
    private array $clients = [];

    public function __construct(private readonly ?string $claudeApiKey)
    {
    }

    public function isConfigured(): bool
    {
        return $this->claudeApiKey !== null && trim($this->claudeApiKey) !== '';
    }

    /**
     * Le SDK laisse le delai d'attente au transport: une lecture avec reflexion peut prendre plus d'une
     * minute, une recherche sur le web plusieurs; le delai par defaut du client HTTP serait trop court.
     *
     * @param int $timeout     secondes sans rien recevoir
     * @param int $maxDuration duree totale permise, en secondes
     */
    public function client(int $timeout, int $maxDuration): Client
    {
        return $this->clients[$timeout . '/' . $maxDuration] ??= new Client(
            apiKey: trim((string) $this->claudeApiKey),
            requestOptions: ['transporter' => new Psr18Client(HttpClient::create(['timeout' => $timeout, 'max_duration' => $maxDuration]))],
        );
    }

    /** Vrai si la demande passe par l'entree "beta" avec repli: l'API la rejoue sur son modele de repli quand le modele demande la decline. */
    public static function offersFallback(string $model): bool
    {
        return in_array($model, self::MODELS_WITH_FALLBACK, true);
    }

    /** Phrase a montrer a l'utilisateur pour une erreur de l'API. */
    public static function failure(APIException $exception): string
    {
        return match (true) {
            $exception instanceof AuthenticationException, $exception instanceof PermissionDeniedException => 'Claude a refusé la clé de l\'API (CLAUDE_API_KEY) : vérifiez-la dans la console Anthropic.',
            $exception instanceof RateLimitException => 'Claude est momentanément saturé ou la limite du compte est atteinte : réessayez dans un moment.',
            $exception instanceof APIConnectionException => 'Le service Claude n\'a pas pu être joint (réseau, délai dépassé).',
            $exception instanceof APIStatusException => sprintf('Claude a répondu par une erreur (%s).', $exception->type?->value ?? 'erreur inconnue'),
            default => 'La demande à Claude a échoué.',
        };
    }
}
