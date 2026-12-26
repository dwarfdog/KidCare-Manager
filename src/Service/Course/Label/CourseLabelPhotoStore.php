<?php

namespace App\Service\Course\Label;

use App\Service\Course\CourseShopSync;
use App\Service\DocumentEncryptionService;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Photos d'etiquettes prises sans reseau ou aucun prix n'a ete lu: gardees jusqu'a une decision (« Demander à Claude »,
 * prix tape, etiquette ecartee), puis supprimees.
 *
 * Sans decision, elles sont supprimees apres KEEP_DAYS jours, le delai des actions faites sans reseau.
 *
 * Un fichier chiffre par photo, nomme d'apres la lecture (CourseLabelReading), dans le dossier « etiquettes » voisin de
 * la base: une copie de la base faite ailleurs a son propre dossier. Le fichier fait foi: absent, la photo n'existe
 * pas. Les sauvegardes (app:backup:database) ne le copient pas.
 */
final class CourseLabelPhotoStore
{
    public const KEEP_DAYS = CourseShopSync::KEEP_DAYS;

    public function __construct(
        private readonly Connection $connection,
        private readonly DocumentEncryptionService $encryption,
        private readonly LoggerInterface $logger,
        private readonly string $projectDir,
    ) {
    }

    public function directory(): string
    {
        $database = (string) ($this->connection->getParams()['path'] ?? '');

        return ($database !== '' && $database !== ':memory:' ? dirname($database) : $this->projectDir . '/var') . '/etiquettes';
    }

    public function keep(string $readingId, string $photo): void
    {
        $directory = $this->directory();
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Le dossier des photos d\'étiquettes ne peut pas être créé.');
        }
        $path = $this->path($readingId);
        $encrypted = $this->encryption->encrypt($photo);
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $encrypted) !== strlen($encrypted) || !@chmod($temporary, 0600) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('La photo de l\'étiquette n\'a pas pu être gardée.');
        }
    }

    /** La photo, ou null si elle n'est plus la (ou n'est plus lisible). */
    public function read(string $readingId): ?string
    {
        $content = is_file($this->path($readingId)) ? @file_get_contents($this->path($readingId)) : false;
        try {
            return $content !== false ? $this->encryption->decrypt($content) : null;
        } catch (\RuntimeException $exception) {
            $this->logger->error('Photo d\'etiquette illisible: ' . $exception->getMessage());

            return null;
        }
    }

    /** Jour ou la photo sera supprimee sans decision; null: pas de photo. */
    public function keptUntil(string $readingId): ?\DateTimeImmutable
    {
        $since = is_file($this->path($readingId)) ? @filemtime($this->path($readingId)) : false;

        return $since !== false ? (new \DateTimeImmutable('@' . $since))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('+' . self::KEEP_DAYS . ' days') : null;
    }

    public function forget(string $readingId): void
    {
        $path = $this->path($readingId);
        if (is_file($path) && !@unlink($path)) {
            $this->logger->error('Photo d\'etiquette non supprimee: ' . basename($path));
        }
    }

    /** Supprime les photos restees sans decision depuis KEEP_DAYS jours. Rend leur nombre. */
    public function purge(): int
    {
        $removed = 0;
        $limit = time() - self::KEEP_DAYS * 86400;
        foreach (glob($this->directory() . '/*') ?: [] as $path) {
            if (is_file($path) && (int) @filemtime($path) < $limit && @unlink($path)) {
                ++$removed;
            }
        }

        return $removed;
    }

    private function path(string $readingId): string
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $readingId) !== 1) {
            throw new \InvalidArgumentException('Étiquette sans identifiant valable.');
        }

        return $this->directory() . '/' . $readingId . '.bin';
    }
}
