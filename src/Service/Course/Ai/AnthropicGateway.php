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
 * Ce que les deux demandes a Claude ont en commun (lecture d'un ticket: AnthropicReceiptClient; recherche
 * avec outils: AnthropicProductClient): la cle, lue dans la variable d'environnement CLAUDE_API_KEY, le
 * client du SDK officiel d'Anthropic, les modeles pour lesquels le repli cote serveur est demande, et la
 * phrase montree a l'utilisateur quand l'API echoue.
 */
final class AnthropicGateway
{
    /** En-tete beta du repli cote serveur ("fallbacks: default"). */
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Modeles pour lesquels le repli cote serveur est demande. */
    private const MODELS_WITH_FALLBACK = ['claude-opus-5-6', 'claude-sonnet-5-6', 'claude-opus-5-5', 'claude-sonnet-5-5'];

    private const COUNTED = ' Son coût réel est inconnu : son coût maximal reste compté dans votre budget Claude du mois.';

    /**
     * Longueur a partir de laquelle un debut de demande peut etre mis en cache: 512 jetons, pour tous les modeles
     * proposes.
     */
    private const CACHE_MINIMUM = 512;

    /** Refus jamais factures quand ils arrivent avant toute reponse (null: sans categorie). */
    private const FREE_REFUSALS = ['cyber', 'cryptanalysis', 'general_harms', null];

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
     * Un bloc de texte qui termine un debut de demande commun a plusieurs demandes: Anthropic le garde en cache 5
     * minutes (prolongees a chaque relecture) avec tout ce qui le precede. L'ecrire coute 25 % de plus qu'un envoi
     * ordinaire, le relire bien moins (CourseAiPricing). Trop court pour etre mis en cache, il n'est pas marque: compte
     * prudent, un jeton pour quatre octets.
     *
     * @param string $before ce qui precede le bloc dans la demande (outils, puis consignes)
     *
     * @return array{type: 'text', text: string, cacheControl?: array{type: 'ephemeral'}}
     */
    public static function stableBlock(string $text, string $before = ''): array
    {
        $block = ['type' => 'text', 'text' => $text];

        return intdiv(strlen($before) + strlen($text), 4) >= self::CACHE_MINIMUM ? $block + ['cacheControl' => ['type' => 'ephemeral']] : $block;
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
            // Aucune reprise automatique du SDK (deux par defaut): chaque demande est reservee une fois sur le budget
            // du compte, une reprise pourrait donc etre facturee sans avoir ete comptee.
            requestOptions: ['maxRetries' => 0, 'transporter' => new Psr18Client(HttpClient::create(['timeout' => $timeout, 'max_duration' => $maxDuration]))],
        );
    }

    /**
     * Vrai si la demande passe par l'entree "beta" avec repli: l'API la rejoue sur son modele de repli quand le modele
     * demande la decline.
     */
    public static function offersFallback(string $model): bool
    {
        return in_array($model, self::MODELS_WITH_FALLBACK, true);
    }

    /**
     * Le modele a qui renvoyer une demande de lot declinee (les lots n'ont pas de repli cote serveur), parmi ceux
     * qu'Anthropic permet pour ce modele. Null: aucun (Haiku).
     */
    public static function resendModel(string $model): ?string
    {
        return match ($model) {
            'claude-opus-5-6', 'claude-opus-5-5', 'claude-fable-5-2', 'claude-fable-5-1' => 'claude-opus-4-8',
            'claude-sonnet-5-6', 'claude-sonnet-5-5' => 'claude-sonnet-5',
            default => null,
        };
    }

    /**
     * Vrai si le modele demande est refuse parce que le compte Anthropic ne conserve pas les donnees 30 jours
     * (Opus 5.6 et Fable l'exigent). L'API ne donne pas de code propre a ce refus: seul son message le dit.
     */
    public static function needsDataRetention(APIException $exception): bool
    {
        return $exception instanceof BadRequestException && stripos($exception->getMessage(), 'must have data retention enabled') !== false;
    }

    /**
     * Vrai si la demande est partie sans que sa reponse arrive (delai depasse, connexion coupee, erreur 5xx):
     * Anthropic a pu la traiter, donc la facturer. Faux pour un refus (4xx) et pour une connexion jamais etablie:
     * rien n'a ete traite. Un cas indetermine donne vrai.
     */
    public static function isUnanswered(APIException $exception): bool
    {
        if ($exception instanceof APIStatusException) {
            // 408: le service a lui-meme abandonne l'attente, comme pour une erreur 5xx.
            return $exception->status === 408 || (int) $exception->status >= 500;
        }
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (preg_match('/could ?n[o\']t resolve|failed to connect|could ?n[o\']t connect|connection refused/i', $cause->getMessage()) === 1) {
                return false;
            }
        }

        return true;
    }

    /** L'echec d'une demande, avec sa phrase et ce qu'il faut en compter (CourseAiBudget::settleFailure()). */
    public static function exception(APIException $exception): CourseAiException
    {
        if (!self::isUnanswered($exception)) {
            $failure = new CourseAiException(self::failure($exception), 0, $exception);

            // Trop de demandes a la fois, ou connexion jamais etablie: rien n'a ete traite, la meme demande peut
            // repartir.
            return $exception instanceof RateLimitException || !$exception instanceof APIStatusException ? $failure->passing() : $failure;
        }

        return (new CourseAiException(self::failure($exception) . self::COUNTED, 0, $exception))->withoutReply();
    }

    /**
     * Envoie une demande. Une reponse commencee puis coupee, ou illisible, n'est pas une erreur de l'API pour le SDK:
     * elle devient ici un echec « sans réponse », pour etre comptee comme les autres.
     *
     * @param callable(): object $send
     */
    public static function send(callable $send): object
    {
        try {
            return $send();
        } catch (APIException $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            throw (new CourseAiException('La réponse de Claude n\'est pas arrivée entière.' . self::COUNTED, 0, $exception))->withoutReply();
        }
    }

    /** Faux pour une demande declinee avant toute reponse, dans une categorie qu'Anthropic ne facture pas. */
    public static function isBilled(?string $stopReason, ?string $category, int $outputTokens): bool
    {
        return $stopReason !== 'refusal' || $outputTokens > 0 || !in_array($category, self::FREE_REFUSALS, true);
    }

    /** Categorie d'un refus, telle que l'API la donne; null: aucune. */
    public static function refusalCategory(object $message): ?string
    {
        $category = $message->stopDetails?->category;

        return $category instanceof \BackedEnum ? (string) $category->value : ($category !== null ? (string) $category : null);
    }

    /** Phrase a montrer a l'utilisateur pour une erreur de l'API. */
    public static function failure(APIException $exception): string
    {
        return match (true) {
            $exception instanceof AuthenticationException, $exception instanceof PermissionDeniedException => 'Claude a refusé la clé de l\'API (CLAUDE_API_KEY) : vérifiez-la dans la console Anthropic.',
            self::needsDataRetention($exception) => 'Anthropic refuse ce modèle à votre compte : il n\'est ouvert qu\'aux comptes dont les demandes sont conservées 30 jours chez Anthropic. Activez cette conservation dans la console Anthropic (page « Data retention »), ou choisissez Claude Opus 5.5 dans Courses, Réglages.',
            $exception instanceof RateLimitException => 'Claude est momentanément saturé ou la limite du compte est atteinte : réessayez dans un moment.',
            $exception instanceof APIConnectionException => 'Le service Claude n\'a pas pu être joint (réseau, délai dépassé).',
            $exception instanceof APIStatusException => sprintf('Claude a répondu par une erreur (%s).', $exception->type?->value ?? 'erreur inconnue'),
            default => 'La demande à Claude a échoué.',
        };
    }
}
