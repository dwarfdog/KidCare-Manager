<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Appels a l'API Enable Banking (lecture des comptes via les API reglementaires des banques).
 *
 * Chaque appel est signe par un jeton JWT RS256 fabrique avec la cle privee de l'application que
 * l'utilisateur a creee chez le prestataire. Reference: https://enablebanking.com/docs/api/reference/
 */
final class EnableBankingClient
{
    private const BASE_URL = 'https://api.enablebanking.com';
    private const MAX_PAGES = 50;

    public function __construct(private readonly HttpClientInterface $httpClient, private readonly ?LoggerInterface $logger = null)
    {
    }

    /**
     * Banques proposees dans un pays.
     *
     * @return list<array{name: string, country: string, maximum_consent_validity: ?int}>
     */
    public function banks(string $applicationId, string $privateKey, string $country): array
    {
        $data = $this->request($applicationId, $privateKey, 'GET', '/aspsps', ['query' => ['country' => $country, 'psu_type' => 'personal']]);
        $banks = [];
        foreach ((array) ($data['aspsps'] ?? []) as $bank) {
            if (is_array($bank) && isset($bank['name'], $bank['country'])) {
                $banks[] = [
                    'name' => (string) $bank['name'],
                    'country' => (string) $bank['country'],
                    'maximum_consent_validity' => isset($bank['maximum_consent_validity']) ? (int) $bank['maximum_consent_validity'] : null,
                ];
            }
        }

        return $banks;
    }

    /**
     * Demande une autorisation d'acces: renvoie l'adresse de la banque ou l'utilisateur doit s'identifier.
     *
     * @return array{url: string, authorization_id: string}
     */
    public function startAuthorization(string $applicationId, string $privateKey, string $bankName, string $country, string $redirectUrl, string $state, \DateTimeInterface $validUntil): array
    {
        $data = $this->request($applicationId, $privateKey, 'POST', '/auth', ['json' => [
            'access' => ['valid_until' => $validUntil->format(\DATE_RFC3339)],
            'aspsp' => ['name' => $bankName, 'country' => $country],
            'state' => $state,
            'redirect_url' => $redirectUrl,
            'psu_type' => 'personal',
        ]]);
        if (!isset($data['url'])) {
            throw new BankSyncException('Le prestataire n\'a pas renvoyé d\'adresse d\'autorisation.');
        }

        return ['url' => (string) $data['url'], 'authorization_id' => (string) ($data['authorization_id'] ?? '')];
    }

    /**
     * Echange le code rapporte par la banque contre une session et la liste des comptes autorises.
     *
     * @return array{session_id: string, valid_until: ?\DateTimeImmutable, accounts: list<array{uid: string, name: string, iban_tail: string}>}
     */
    public function createSession(string $applicationId, string $privateKey, string $code): array
    {
        $data = $this->request($applicationId, $privateKey, 'POST', '/sessions', ['json' => ['code' => $code]]);
        if (!isset($data['session_id'])) {
            throw new BankSyncException('Le prestataire n\'a pas ouvert de session.');
        }
        $accounts = [];
        foreach ((array) ($data['accounts'] ?? []) as $account) {
            if (!is_array($account) || !isset($account['uid'])) {
                continue;
            }
            $iban = (string) ($account['account_id']['iban'] ?? '');
            $accounts[] = [
                'uid' => (string) $account['uid'],
                'name' => mb_substr(trim((string) ($account['name'] ?? $account['product'] ?? '')), 0, 80),
                // Seuls les quatre derniers caracteres sont conserves: assez pour reconnaitre le compte.
                'iban_tail' => $iban !== '' ? substr($iban, -4) : '',
            ];
        }
        $validUntil = isset($data['access']['valid_until']) ? date_create_immutable((string) $data['access']['valid_until']) : false;

        return ['session_id' => (string) $data['session_id'], 'valid_until' => $validUntil ?: null, 'accounts' => $accounts];
    }

    /**
     * Operations comptabilisees d'un compte depuis une date.
     *
     * @return list<array<string, mixed>> operations telles que renvoyees par l'API
     */
    public function transactions(string $applicationId, string $privateKey, string $accountUid, \DateTimeInterface $from): array
    {
        $transactions = [];
        $continuation = null;
        for ($page = 0; $page < self::MAX_PAGES; ++$page) {
            $query = ['date_from' => $from->format('Y-m-d'), 'transaction_status' => 'BOOK'];
            if ($continuation !== null) {
                $query['continuation_key'] = $continuation;
            }
            $data = $this->request($applicationId, $privateKey, 'GET', '/accounts/' . rawurlencode($accountUid) . '/transactions', ['query' => $query]);
            foreach ((array) ($data['transactions'] ?? []) as $transaction) {
                if (is_array($transaction)) {
                    $transactions[] = $transaction;
                }
            }
            $continuation = isset($data['continuation_key']) && $data['continuation_key'] !== '' ? (string) $data['continuation_key'] : null;
            if ($continuation === null) {
                break;
            }
        }

        return $transactions;
    }

    /** Verifie qu'un texte est bien une cle privee RSA utilisable pour signer. */
    public static function isPrivateKey(string $pem): bool
    {
        $key = @openssl_pkey_get_private($pem);
        if ($key === false) {
            return false;
        }
        $details = openssl_pkey_get_details($key);

        return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function request(string $applicationId, string $privateKey, string $method, string $path, array $options = []): array
    {
        try {
            $response = $this->httpClient->request($method, self::BASE_URL . $path, $options + [
                'headers' => ['Authorization' => 'Bearer ' . $this->jwt($applicationId, $privateKey), 'Accept' => 'application/json'],
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $exception) {
            // Le message technique porte l'adresse appelee (et le numero du compte): il va au journal sans elle, pas a
            // l'ecran.
            $this->logger?->error('Synchronisation bancaire: prestataire injoignable.', ['reason' => preg_replace('~https?://\S+~', '[adresse]', $exception->getMessage())]);
            throw new BankSyncException('Le prestataire de synchronisation ne répond pas : rien n\'a été récupéré. Réessayez dans quelques minutes.', 0, $exception);
        }
        $data = is_array($data) ? $data : [];
        if ($status < 200 || $status >= 300) {
            $message = (string) ($data['message'] ?? $data['error'] ?? 'réponse inattendue');

            throw new BankSyncException(sprintf('Le prestataire de synchronisation a refusé la demande (%d) : %s', $status, mb_substr($message, 0, 200)), $status);
        }

        return $data;
    }

    private function jwt(string $applicationId, string $privateKey): string
    {
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            throw new BankSyncException('La clé privée enregistrée est illisible : enregistrez-la de nouveau.');
        }
        $now = time();
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $unsigned = $encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $applicationId])
            . '.' . $encode(['iss' => 'enablebanking.com', 'aud' => 'api.enablebanking.com', 'iat' => $now, 'exp' => $now + 3600]);
        if (!openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new BankSyncException('La signature de la demande a échoué.');
        }

        return $unsigned . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}
