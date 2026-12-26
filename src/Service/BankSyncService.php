<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankSyncConnection;
use App\Entity\BankSyncCredential;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Repository\BankSyncConnectionRepository;
use App\Repository\BankSyncCredentialRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Synchronisation bancaire par un prestataire agree (Enable Banking).
 *
 * Deroule: l'utilisateur enregistre l'identifiant et la cle privee de son application, choisit sa
 * banque, s'identifie chez elle, puis associe chaque compte de la banque a un compte de l'application.
 * Les operations recues passent ensuite par le meme apercu que l'import de fichier: rien n'est ecrit
 * sans confirmation.
 */
final class BankSyncService
{
    /** Duree d'autorisation demandee quand la banque n'annonce pas de maximum. */
    private const DEFAULT_CONSENT_DAYS = 90;
    /** Recouvrement entre deux synchronisations: une operation peut etre comptabilisee avec retard. */
    private const OVERLAP_DAYS = 10;

    public function __construct(
        private readonly EnableBankingClient $client,
        private readonly BankSyncCredentialRepository $credentialRepository,
        private readonly BankSyncConnectionRepository $connectionRepository,
        private readonly BankEncryptionService $encryption,
        private readonly BankAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function credential(User $user): ?BankSyncCredential
    {
        return $this->credentialRepository->findForUser($user);
    }

    public function saveCredential(User $user, string $applicationId, string $privateKey): void
    {
        $applicationId = trim($applicationId);
        $privateKey = trim($privateKey);
        if ($applicationId === '' || mb_strlen($applicationId) > 64) {
            throw new \InvalidArgumentException('L\'identifiant d\'application est obligatoire.');
        }
        if (!EnableBankingClient::isPrivateKey($privateKey)) {
            throw new \InvalidArgumentException('La clé privée n\'est pas une clé RSA valide : collez tout le contenu du fichier .pem, lignes BEGIN et END comprises.');
        }
        $credential = $this->credential($user);
        if ($credential === null) {
            $credential = (new BankSyncCredential())->setUser($user);
            $this->entityManager->persist($credential);
        }
        $credential->update($applicationId, $this->encryption->encrypt($privateKey) ?? '');
        $this->auditLogger->record($user, 'bank.sync.credential', 'bank_sync_credential', $credential->getPublicId());
    }

    public function deleteCredential(User $user): void
    {
        foreach ($this->connectionRepository->findForUser($user) as $connection) {
            $this->entityManager->remove($connection);
        }
        $credential = $this->credential($user);
        if ($credential !== null) {
            $this->entityManager->remove($credential);
            $this->auditLogger->record($user, 'bank.sync.credential_delete', 'bank_sync_credential', $credential->getPublicId());
        }
    }

    /** @return list<array{name: string, country: string, maximum_consent_validity: ?int}> */
    public function banks(User $user, string $country = 'FR'): array
    {
        [$applicationId, $privateKey] = $this->keys($user);

        return $this->client->banks($applicationId, $privateKey, $country);
    }

    /**
     * Prepare une connexion a une banque et renvoie l'adresse ou l'utilisateur doit s'identifier.
     *
     * @param int|null $maximumValidity duree maximale d'autorisation annoncee par la banque, en secondes
     */
    public function begin(User $user, string $bankName, string $country, string $redirectUrl, ?int $maximumValidity = null): string
    {
        [$applicationId, $privateKey] = $this->keys($user);
        $seconds = self::DEFAULT_CONSENT_DAYS * 86400;
        if ($maximumValidity !== null && $maximumValidity > 0) {
            $seconds = min($seconds * 2, $maximumValidity);
        }
        $connection = (new BankSyncConnection())->setUser($user)->setBank($bankName, $country)->setState(bin2hex(random_bytes(24)));
        $authorization = $this->client->startAuthorization($applicationId, $privateKey, $bankName, $country, $redirectUrl, (string) $connection->getState(), new \DateTimeImmutable('+' . $seconds . ' seconds'));
        $this->entityManager->persist($connection);
        $this->auditLogger->record($user, 'bank.sync.begin', 'bank_sync_connection', $connection->getPublicId(), ['bank' => $bankName]);

        return $authorization['url'];
    }

    /** Termine la connexion au retour de la banque. */
    public function complete(User $user, string $state, string $code): BankSyncConnection
    {
        $connection = $this->connectionRepository->findOneByState($user, $state);
        if ($connection === null) {
            throw new \InvalidArgumentException('Cette demande de connexion est inconnue ou a déjà été utilisée.');
        }
        [$applicationId, $privateKey] = $this->keys($user);
        $session = $this->client->createSession($applicationId, $privateKey, $code);
        $connection->activate($session['session_id'], $session['valid_until'], $session['accounts']);
        $this->auditLogger->record($user, 'bank.sync.complete', 'bank_sync_connection', $connection->getPublicId(), ['accounts' => count($session['accounts'])]);

        return $connection;
    }

    /** Abandonne une demande restee sans suite (refus ou annulation chez la banque). */
    public function abandon(User $user, string $state): void
    {
        $connection = $this->connectionRepository->findOneByState($user, $state);
        if ($connection !== null && $connection->getStatus() === BankSyncConnection::STATUS_PENDING) {
            $this->entityManager->remove($connection);
        }
    }

    public function link(BankAccount $account, ?BankSyncConnection $connection, ?string $accountUid): void
    {
        if ($connection !== null) {
            if ($account->isLoan()) {
                throw new \InvalidArgumentException('Un prêt ne se synchronise pas.');
            }
            if (!in_array($accountUid, array_column($connection->getRemoteAccounts(), 'uid'), true)) {
                throw new \InvalidArgumentException('Ce compte ne fait pas partie de la connexion choisie.');
            }
        }
        $account->linkSync($connection, $accountUid);
    }

    /**
     * Recupere les operations comptabilisees d'un compte associe, sans rien ecrire.
     *
     * @return list<BankIncomingLine>
     */
    public function fetch(User $user, BankAccount $account): array
    {
        $connection = $account->getSyncConnection();
        if ($connection === null || $account->getSyncAccountUid() === null) {
            throw new \InvalidArgumentException('Ce compte n\'est associé à aucune connexion bancaire.');
        }
        if (!$connection->isActive()) {
            $connection->expire();

            throw new \InvalidArgumentException('L\'autorisation de cette banque a expiré : reconnectez la banque.');
        }
        [$applicationId, $privateKey] = $this->keys($user);
        $start = \DateTimeImmutable::createFromInterface($account->getInitialBalanceDate())->setTime(0, 0);
        $from = $connection->getLastSyncAt() !== null
            ? max($start, \DateTimeImmutable::createFromInterface($connection->getLastSyncAt())->setTime(0, 0)->modify('-' . self::OVERLAP_DAYS . ' days'))
            : $start;
        try {
            $raw = $this->client->transactions($applicationId, $privateKey, $account->getSyncAccountUid(), $from);
        } catch (\RuntimeException $exception) {
            $connection->recordSync(BankSyncException::shown($exception));

            throw $exception;
        }
        $connection->recordSync();

        return array_values(array_filter(array_map([$this, 'line'], $raw)));
    }

    /**
     * Traduit une operation de l'API en ligne a integrer. Les operations non comptabilisees sont ecartees.
     *
     * @param array<string, mixed> $transaction
     */
    public function line(array $transaction): ?BankIncomingLine
    {
        if (($transaction['status'] ?? 'BOOK') !== 'BOOK') {
            return null;
        }
        $amount = $transaction['transaction_amount']['amount'] ?? null;
        $indicator = (string) ($transaction['credit_debit_indicator'] ?? '');
        $rawDate = (string) ($transaction['booking_date'] ?? $transaction['value_date'] ?? $transaction['transaction_date'] ?? '');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($rawDate, 0, 10));
        if (!is_numeric($amount) || !is_finite((float) $amount) || !$date || !in_array($indicator, ['CRDT', 'DBIT'], true)) {
            return null;
        }
        $label = trim(implode(' ', array_filter(array_map('strval', (array) ($transaction['remittance_information'] ?? [])))));
        if ($label === '') {
            $label = trim((string) ($indicator === 'DBIT' ? ($transaction['creditor']['name'] ?? '') : ($transaction['debtor']['name'] ?? '')));
        }
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));
        $reference = isset($transaction['entry_reference']) && $transaction['entry_reference'] !== '' ? (string) $transaction['entry_reference'] : null;

        return new BankIncomingLine(
            $date,
            round($indicator === 'DBIT' ? -abs((float) $amount) : abs((float) $amount), 2),
            $label !== '' ? mb_substr($label, 0, 255) : 'Opération bancaire',
            $reference,
        );
    }

    /** @return array{0: string, 1: string} identifiant d'application et cle privee en clair */
    private function keys(User $user): array
    {
        $credential = $this->credential($user);
        if ($credential === null) {
            throw new \InvalidArgumentException('Enregistrez d\'abord l\'identifiant et la clé de votre application.');
        }

        return [$credential->getApplicationId(), $this->encryption->decrypt($credential->getEncryptedPrivateKey())];
    }
}
