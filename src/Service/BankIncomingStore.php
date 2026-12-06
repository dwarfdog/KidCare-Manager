<?php

namespace App\Service;

use App\Entity\User;
use App\Model\BankIncomingLine;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Garde sur le serveur, le temps de l'apercu, les lignes recues de la banque. Rien de sensible ne
 * transite ainsi par le navigateur ni par la session. Les lots de plus d'un jour sont effaces.
 */
final class BankIncomingStore
{
    private const TTL = 86400;

    public function __construct(#[Autowire('%kernel.project_dir%/var/bank_incoming')] private readonly string $directory)
    {
    }

    /**
     * @param list<BankIncomingLine> $lines
     * @param array<string, mixed>   $meta  compte, origine, reglage de lecture...
     */
    public function put(User $user, array $lines, array $meta): string
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Le dossier de travail des imports ne peut pas être créé.');
        }
        $this->purge();
        $token = bin2hex(random_bytes(16));
        file_put_contents($this->path($user, $token), json_encode([
            'meta' => $meta,
            'lines' => array_map(static fn (BankIncomingLine $line): array => $line->toArray(), $lines),
        ], JSON_THROW_ON_ERROR), LOCK_EX);

        return $token;
    }

    /** @return array{meta: array<string, mixed>, lines: list<BankIncomingLine>}|null */
    public function get(User $user, string $token): ?array
    {
        $path = $this->path($user, $token);
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            return null;
        }

        return [
            'meta' => is_array($data['meta'] ?? null) ? $data['meta'] : [],
            'lines' => array_values(array_filter(array_map(static fn (mixed $row): ?BankIncomingLine => is_array($row) ? BankIncomingLine::fromArray($row) : null, (array) ($data['lines'] ?? [])))),
        ];
    }

    public function discard(User $user, string $token): void
    {
        $path = $this->path($user, $token);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** Efface tous les lots en attente d'un compte (suppression du compte). */
    public function discardAllFor(int $userId): void
    {
        foreach (glob($this->directory . '/' . $userId . '_*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function path(User $user, string $token): string
    {
        return $this->directory . '/' . (int) $user->getId() . '_' . preg_replace('/[^a-f0-9]/', '', $token) . '.json';
    }

    private function purge(): void
    {
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            if (filemtime($file) < time() - self::TTL) {
                @unlink($file);
            }
        }
    }
}
