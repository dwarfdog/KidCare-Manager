<?php

namespace App\Service\Course;

use App\Entity\User;
use App\Service\DocumentEncryptionService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Garde une heure un fichier de ticket dont l'envoi attend une decision: le meme fichier a deja ete
 * envoye, et l'utilisateur doit dire s'il l'envoie quand meme. Le fichier n'a ainsi pas a etre choisi une seconde fois.
 * Il est garde chiffre, hors de la base, et ce qui l'accompagne (nom d'origine, compte, contexte de l'envoi) l'est
 * aussi.
 */
final class CoursePendingUploadStore
{
    private const LIFETIME_SECONDS = 3600;

    public function __construct(
        private readonly DocumentEncryptionService $encryption,
        #[Autowire('%app.courses.pending_uploads_dir%')]
        private readonly string $directory,
    ) {
    }

    /**
     * @param array<string, string|null> $context ce qui accompagnait l'envoi (compte, profil d'import)
     *
     * @return string jeton a renvoyer pour reprendre l'envoi
     */
    public function keep(User $user, UploadedFile $file, array $context): string
    {
        $this->purge();
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Impossible de garder le fichier en attente.');
        }
        $token = bin2hex(random_bytes(16));
        file_put_contents($this->path($token, 'bin'), $this->encryption->encrypt((string) file_get_contents($file->getPathname())));
        file_put_contents($this->path($token, 'json'), $this->encryption->encrypt(json_encode([
            'user' => $user->getId(),
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'context' => $context,
        ], JSON_THROW_ON_ERROR)));

        return $token;
    }

    /**
     * Reprend un fichier garde. Le fichier rendu est une copie temporaire en clair, a supprimer par
     * l'appelant une fois l'envoi traite; ce qui etait garde est efface.
     *
     * @return array{file: UploadedFile, context: array<string, string|null>}|null null quand le jeton est inconnu, perime ou d'un autre compte
     */
    public function take(User $user, string $token): ?array
    {
        $this->purge();
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1 || !is_file($this->path($token, 'json')) || !is_file($this->path($token, 'bin'))) {
            return null;
        }
        try {
            $raw = (string) file_get_contents($this->path($token, 'json'));
            // Un envoi garde en clair (une heure au plus) commence par une accolade: il est lu tel quel.
            $meta = json_decode(str_starts_with(ltrim($raw), '{') ? $raw : $this->encryption->decrypt($raw), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($meta) || ($meta['user'] ?? null) !== $user->getId()) {
                return null;
            }
            $content = $this->encryption->decrypt((string) file_get_contents($this->path($token, 'bin')));
        } catch (\Throwable) {
            return null;
        }
        @unlink($this->path($token, 'json'));
        @unlink($this->path($token, 'bin'));

        $path = @tempnam(sys_get_temp_dir(), 'course_pending_');
        if ($path === false) {
            return null;
        }
        @chmod($path, 0600);
        file_put_contents($path, $content);
        $context = [];
        foreach (is_array($meta['context'] ?? null) ? $meta['context'] : [] as $key => $value) {
            $context[(string) $key] = is_string($value) ? $value : null;
        }

        return [
            'file' => new UploadedFile($path, (string) ($meta['name'] ?? 'ticket'), is_string($meta['mime'] ?? null) ? $meta['mime'] : null, null, true),
            'context' => $context,
        ];
    }

    /** Efface les fichiers gardes depuis plus d'une heure. */
    public function purge(): void
    {
        foreach (glob($this->directory . '/*.{bin,json}', GLOB_BRACE) ?: [] as $path) {
            if ((int) @filemtime($path) < time() - self::LIFETIME_SECONDS) {
                @unlink($path);
            }
        }
    }

    /** Suppression du compte: ses envois en attente partent avec lui. */
    public function discardAllFor(int $userId): void
    {
        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            try {
                $raw = (string) file_get_contents($path);
                $meta = json_decode(str_starts_with(ltrim($raw), '{') ? $raw : $this->encryption->decrypt($raw), true, 8, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                // Illisible: son compte est inconnu; purge() l'efface au plus tard une heure apres l'envoi.
                continue;
            }
            if (is_array($meta) && ($meta['user'] ?? null) === $userId) {
                @unlink($path);
                @unlink(substr($path, 0, -4) . 'bin');
            }
        }
    }

    private function path(string $token, string $extension): string
    {
        return $this->directory . '/' . $token . '.' . $extension;
    }
}
