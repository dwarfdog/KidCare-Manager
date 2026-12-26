<?php

namespace App\Service\Course;

use Doctrine\DBAL\Connection;

/**
 * Fichiers des tickets, hors de la base: un fichier chiffre par piece, dans le dossier « tickets » voisin
 * du fichier de la base (bdd/tickets/ pour bdd/data.db). La base ne garde que l'empreinte du contenu.
 *
 * Le dossier suit la base: une copie de la base faite ailleurs pour un essai a son propre dossier, et ne touche jamais
 * aux fichiers de la base d'origine. Le nom d'un fichier porte l'identifiant de la piece et le debut de l'empreinte de
 * son contenu: un fichier ne change donc jamais de contenu. Quand une piece est remplacee (image allegee apres
 * lecture), le nouveau fichier est ecrit a cote et l'ancien n'est supprime qu'une fois la base enregistree (voir
 * CourseAttachmentFilesListener).
 */
final class CourseAttachmentStorage
{
    /** @var array<string, true> fichiers remplaces, a supprimer une fois la base enregistree */
    private array $obsolete = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly string $projectDir,
    ) {
    }

    public function directory(): string
    {
        $database = (string) ($this->connection->getParams()['path'] ?? '');

        // Une base en memoire n'a pas de dossier: les fichiers vont alors dans var/.
        return ($database !== '' && $database !== ':memory:' ? dirname($database) : $this->projectDir . '/var') . '/tickets';
    }

    public static function fileName(string $publicId, string $contentHash): string
    {
        if (preg_match('/^[0-9A-Za-z]{10,40}$/', $publicId) !== 1 || preg_match('/^[0-9a-f]{64}$/', $contentHash) !== 1) {
            throw new \InvalidArgumentException('Pièce jointe sans identifiant ou sans empreinte valable.');
        }

        return $publicId . '-' . substr($contentHash, 0, 16) . '.bin';
    }

    public function path(string $publicId, string $contentHash): string
    {
        return $this->directory() . '/' . self::fileName($publicId, $contentHash);
    }

    public function exists(string $publicId, string $contentHash): bool
    {
        return is_file($this->path($publicId, $contentHash));
    }

    /** Ecrit le contenu (deja chiffre) d'une piece. Le fichier apparait d'un coup, complet. */
    public function write(string $publicId, string $contentHash, string $encrypted): void
    {
        $directory = $this->directory();
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Le dossier des fichiers des tickets ne peut pas être créé : %s', $directory));
        }
        $path = $this->path($publicId, $contentHash);
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $encrypted) !== strlen($encrypted)) {
            @unlink($temporary);
            throw new \RuntimeException('Le fichier du ticket n\'a pas pu être écrit.');
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Le fichier du ticket n\'a pas pu être mis en place.');
        }
        unset($this->obsolete[$path]);
    }

    /** Contenu (chiffre) d'une piece. */
    public function read(string $publicId, string $contentHash): string
    {
        $path = $this->path($publicId, $contentHash);
        $content = is_file($path) ? @file_get_contents($path) : false;
        if ($content === false) {
            throw new \RuntimeException(sprintf('Le fichier du ticket est introuvable : %s', basename($path)));
        }

        return $content;
    }

    /** Ce fichier ne sert plus: il sera supprime une fois la base enregistree. */
    public function discard(string $publicId, string $contentHash): void
    {
        $this->obsolete[$this->path($publicId, $contentHash)] = true;
    }

    /** Supprime les fichiers remplaces. Appele apres chaque enregistrement de la base. */
    public function purge(): int
    {
        $removed = 0;
        foreach (array_keys($this->obsolete) as $path) {
            if (is_file($path) && @unlink($path)) {
                ++$removed;
            }
        }
        $this->obsolete = [];

        return $removed;
    }

    /** @return list<string> noms des fichiers presents dans le dossier */
    public function files(): array
    {
        return array_values(array_map('basename', glob($this->directory() . '/*.bin') ?: []));
    }
}
