<?php

namespace App\Service\Course;

use App\Entity\CourseAttachment;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Repository\CourseAttachmentRepository;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Remplace l'image gardee d'un ticket, trop reduite pour etre relue, par une copie de l'image d'origine prise dans un
 * dossier.
 *
 * Une image gardee est trop reduite quand la somme des lignes qui s'y lisent n'est plus le total enregistre du ticket.
 * Son origine est cherchee en lisant chaque image du dossier. Elle n'est certaine que si le total, la date, le nombre de
 * lignes et le montant de chaque ligne sont ceux du ticket enregistre, si les deux images ont les memes proportions, et
 * si aucune autre image du dossier ni aucun autre ticket ne convient aussi.
 *
 * Seuls changent le fichier et ce qui le decrit dans sa piece jointe (type, taille, empreintes, gardee telle quelle):
 * ni ligne, ni montant, ni date, ni operation de la Banque. Le fichier remplace est mis de cote avec de quoi le remettre.
 */
final class CourseImageRestorer
{
    private const EXTENSIONS = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];
    /** Largeurs, en points, ou une image est relue quand un montant s'y lit mal dans sa taille. */
    private const OTHER_WIDTHS = [800, 620];
    private const ASIDE = '/var/images-de-tickets-remplacees/';
    private const MANIFEST = 'fichiers-remplaces.json';

    public function __construct(
        private readonly CourseAttachmentRepository $attachments,
        private readonly CourseAttachmentManager $manager,
        private readonly CourseAttachmentStorage $storage,
        private readonly CourseReceiptFilePreparer $preparer,
        private readonly CourseReceiptLocalReader $reader,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $projectDir,
    ) {
    }

    /**
     * Images gardees trop reduites, avec leur origine quand elle est certaine. N'ecrit rien.
     *
     * @return list<array{attachment: CourseAttachment, before: string, after: ?string, original: ?string, read: ?int, expected: int, certain: bool, reason: string, untouched: bool}>
     */
    public function plan(string $folder): array
    {
        $originals = $this->originals($folder);
        $rows = [];
        $claims = $taken = [];
        foreach ($this->attachments->findBy(['archivedAt' => null], ['id' => 'ASC']) as $attachment) {
            $receipt = $attachment->getReceipt();
            if ($receipt === null || $receipt->isArchived() || !$receipt->isConfirmed() || !str_starts_with($attachment->getMimeType(), 'image/') || !$this->manager->isAvailable($attachment)) {
                continue;
            }
            $content = $this->manager->content($attachment);
            $size = @getimagesizefromstring($content);
            if ($size === false || $this->readsRight($receipt, $content, $attachment->getMimeType())) {
                continue;
            }
            [$found, $close] = [[], []];
            foreach ($originals as $original) {
                $gaps = $this->gaps($receipt, $original['parsed'], [$size[0], $size[1]], $original['size']);
                if (count($gaps) === 1 && $original['parsed'] !== null && $this->sameTotal($receipt, $original['parsed']) && $this->confirmedSmaller($receipt, $original['path'], [$size[0], $size[1]])) {
                    $gaps = [];
                }
                if ($gaps === []) {
                    $found[$original['hash']] = $original;
                } elseif ($original['parsed'] !== null && $this->sameTotal($receipt, $original['parsed'])) {
                    $close[] = ['original' => $original, 'gaps' => $gaps];
                }
            }
            $row = ['attachment' => $attachment, 'before' => $size[0] . ' x ' . $size[1], 'after' => null, 'original' => null, 'read' => null, 'expected' => $receipt->getLines()->count(), 'certain' => false, 'reason' => '', 'untouched' => false];
            if (count($found) > 1) {
                $row['reason'] = 'plusieurs images conviennent : ' . implode(', ', array_column($found, 'name'));
            } elseif ($found === []) {
                $row['reason'] = match (count($close)) {
                    0 => 'aucune image du dossier n\'a ce total',
                    1 => $close[0]['original']['name'] . ' a le même total, mais ' . implode(', ', $close[0]['gaps']),
                    default => 'aucune image ne correspond en entier parmi : ' . implode(', ', array_map(static fn (array $one): string => $one['original']['name'], $close)),
                };
                if (count($close) === 1) {
                    $row = ['original' => $close[0]['original']['path'], 'read' => count($close[0]['original']['parsed']->lines), 'after' => implode(' x ', $close[0]['original']['size'])] + $row;
                }
            } else {
                $original = array_values($found)[0];
                // La copie gardee est celle qu'un envoi garderait; si elle se lit moins bien que l'image d'origine,
                // celle-ci est gardee telle quelle.
                $light = $this->preparer->light($original['path'], $original['mime']);
                $lightSize = $light !== null ? getimagesizefromstring($light['content']) : false;
                $row['untouched'] = $light !== null && !$this->readsAsWell($original['parsed'], $light['content'], $light['mimeType']);
                $kept = $light !== null && !$row['untouched'] && $lightSize !== false ? [$lightSize[0], $lightSize[1]] : $original['size'];
                $row = ['original' => $original['path'], 'after' => implode(' x ', $kept), 'read' => count($original['parsed']->lines), 'certain' => true, 'reason' => 'certain'] + $row;
                $claims[$original['hash']][] = count($rows);
                // L'image gardee vient deja de cette origine, dans la taille qu'un remplacement lui donnerait. L'origine reste
                // prise: elle ne convient surement a aucun autre ticket.
                if ($attachment->getOriginalHash() === $original['hash'] && $row['after'] === $row['before']) {
                    $taken[$original['hash']] = true;
                    array_pop($claims[$original['hash']]);
                    continue;
                }
            }
            $rows[] = $row;
        }
        foreach ($claims as $hash => $indexes) {
            foreach (count($indexes) > 1 || isset($taken[$hash]) ? $indexes : [] as $index) {
                $rows[$index] = ['certain' => false, 'reason' => 'la même image convient à plusieurs tickets'] + $rows[$index];
            }
        }

        return $rows;
    }

    /**
     * Remplace les images dont l'origine est certaine.
     *
     * @param list<array{attachment: CourseAttachment, original: ?string, certain: bool, untouched: bool}> $plan rendu par plan()
     *
     * @return array{replaced: int, aside: ?string} aside: dossier des fichiers remplaces
     */
    public function apply(array $plan): array
    {
        $plan = array_values(array_filter($plan, static fn (array $row): bool => $row['certain'] && $row['original'] !== null));
        if ($plan === []) {
            return ['replaced' => 0, 'aside' => null];
        }
        $aside = $this->projectDir . self::ASIDE . date('Y-m-d-His') . '-' . bin2hex(random_bytes(2));
        if (!@mkdir($aside, 0700, true) && !is_dir($aside)) {
            throw new \RuntimeException('Le dossier des fichiers remplacés ne peut pas être créé : ' . $aside);
        }
        // Tout est mis de cote avant le premier remplacement.
        $manifest = [];
        foreach ($plan as $row) {
            $attachment = $row['attachment'];
            $source = $this->storage->path($attachment->getPublicId(), $attachment->getContentHash());
            if (!@copy($source, $aside . '/' . basename($source)) || hash_file('sha256', $source) !== hash_file('sha256', $aside . '/' . basename($source))) {
                throw new \RuntimeException('Un fichier n\'a pas pu être mis de côté : aucune image n\'a été remplacée.');
            }
            $manifest[] = ['attachment' => $attachment->getPublicId(), 'file' => basename($source), 'hash' => $attachment->getContentHash(), 'mime' => $attachment->getMimeType(), 'original' => $attachment->getOriginalHash(), 'kept' => $attachment->isKeptAsSent()];
        }
        if (@file_put_contents($aside . '/' . self::MANIFEST, json_encode($manifest, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)) === false) {
            throw new \RuntimeException('La liste des fichiers remplacés n\'a pas pu être écrite : aucune image n\'a été remplacée.');
        }
        foreach ($plan as $row) {
            $path = (string) $row['original'];
            $light = $row['untouched'] ? null : $this->preparer->light($path, self::mimeOf($path));
            $this->manager->replaceContent($row['attachment'], $light['content'] ?? (string) file_get_contents($path), $light['mimeType'] ?? self::mimeOf($path));
            $row['attachment']->setOriginalHash(hash_file('sha256', $path) ?: null)->setKeptAsSent($row['untouched']);
        }
        $this->entityManager->flush();

        return ['replaced' => count($plan), 'aside' => $aside];
    }

    /**
     * Supprime les fichiers mis de cote de ces pieces jointes. Ceux des autres restent, et peuvent toujours etre remis.
     *
     * @param list<string> $publicIds
     */
    public function forget(array $publicIds): void
    {
        foreach ($publicIds !== [] ? glob($this->projectDir . self::ASIDE . '*/' . self::MANIFEST) ?: [] : [] as $path) {
            $manifest = json_decode((string) @file_get_contents($path), true);
            $entries = is_array($manifest) ? array_filter($manifest, is_array(...)) : [];
            $kept = array_values(array_filter($entries, static fn (array $entry): bool => !in_array((string) ($entry['attachment'] ?? ''), $publicIds, true)));
            if (count($kept) === count($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                $file = dirname($path) . '/' . basename((string) ($entry['file'] ?? ''));
                if (in_array((string) ($entry['attachment'] ?? ''), $publicIds, true) && is_file($file)) {
                    @unlink($file);
                }
            }
            if ($kept === []) {
                @unlink($path);
                @rmdir(dirname($path));
            } else {
                file_put_contents($path, json_encode($kept, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));
            }
        }
    }

    /**
     * Remet les fichiers mis de cote par apply(). Tous sont relus et compares a leur empreinte avant le premier remplacement.
     *
     * @return int nombre de fichiers remis
     */
    public function putBack(string $aside): int
    {
        $manifest = json_decode((string) @file_get_contents($aside . '/' . self::MANIFEST), true);
        if (!is_array($manifest) || $manifest === []) {
            throw new \RuntimeException('Ce dossier ne contient pas de fichiers remplacés : ' . $aside);
        }
        $plan = [];
        foreach ($manifest as $entry) {
            $attachment = $this->attachments->findOneBy(['publicId' => (string) $entry['attachment']]);
            if ($attachment === null || $attachment->getContentHash() === $entry['hash']) {
                continue;
            }
            if ($this->asideContent($aside, $entry) === null) {
                throw new \RuntimeException('Un fichier mis de côté manque ou n\'est plus celui qui a été remplacé : ' . basename((string) $entry['file']) . '. Rien n\'a été remis.');
            }
            $plan[] = [$attachment, $entry];
        }
        foreach ($plan as [$attachment, $entry]) {
            $content = $this->asideContent($aside, $entry) ?? throw new \RuntimeException('Un fichier mis de côté a changé pendant la remise : ' . basename((string) $entry['file']) . '. Relancez la commande.');
            $this->manager->replaceContent($attachment, $content, (string) $entry['mime']);
            $attachment->setOriginalHash($entry['original'])->setKeptAsSent((bool) $entry['kept']);
        }
        $this->entityManager->flush();

        return count($plan);
    }

    /**
     * Contenu en clair d'un fichier mis de cote; null quand il manque, ne se dechiffre pas ou n'a plus son empreinte.
     *
     * @param array<string, mixed> $entry ligne de la liste ecrite par apply()
     */
    private function asideContent(string $aside, array $entry): ?string
    {
        $encrypted = @file_get_contents($aside . '/' . basename((string) $entry['file']));
        try {
            $content = $encrypted === false ? null : $this->manager->clear($encrypted);
        } catch (\RuntimeException) {
            return null;
        }

        return $content !== null && hash_equals((string) $entry['hash'], hash('sha256', $content)) ? $content : null;
    }

    /** @return list<array{name: string, path: string, mime: string, hash: string, size: array{int, int}, parsed: ?\App\Model\CourseParsedReceipt}> */
    private function originals(string $folder): array
    {
        $found = [];
        foreach (is_dir($folder) ? scandir($folder) ?: [] : throw new \RuntimeException('Dossier introuvable : ' . $folder) as $name) {
            $path = rtrim($folder, '/\\') . '/' . $name;
            $size = is_file($path) && self::mimeOf($path) !== '' ? @getimagesize($path) : false;
            if ($size === false) {
                continue;
            }
            $found[] = ['name' => $name, 'path' => $path, 'mime' => self::mimeOf($path), 'hash' => (string) hash_file('sha256', $path), 'size' => [$size[0], $size[1]], 'parsed' => $this->parse($path, self::mimeOf($path))];
        }

        return $found;
    }

    private static function mimeOf(string $path): string
    {
        return self::EXTENSIONS[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? '';
    }

    /** Le seul ticket lu sur l'image; null quand rien ne s'y lit, ou plusieurs tickets. */
    private function parse(string $path, string $mimeType): ?\App\Model\CourseParsedReceipt
    {
        try {
            $parts = $this->reader->read($path, $mimeType, '')['parts'];
        } catch (\RuntimeException) {
            return null;
        }

        return count($parts) === 1 ? $parts[0] : null;
    }

    private function parseContent(string $content, string $mimeType): ?\App\Model\CourseParsedReceipt
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'course_image_');
        try {
            file_put_contents($path, $content);

            return $this->parse($path, $mimeType);
        } finally {
            @unlink($path);
        }
    }

    private function readsRight(CourseReceipt $receipt, string $content, string $mimeType): bool
    {
        $parsed = $this->parseContent($content, $mimeType);

        return $parsed !== null && $parsed->lines !== [] && abs($parsed->paidSum() - $receipt->getTotalAmount()) < 0.005;
    }

    /**
     * Un montant mal lu dans une taille se lit parfois dans une autre: l'image du dossier est relue plus petite. Total,
     * date, nombre de lignes et montants doivent alors correspondre tous a la fois.
     *
     * @param array{int, int} $stored
     */
    private function confirmedSmaller(CourseReceipt $receipt, string $path, array $stored): bool
    {
        $content = (string) file_get_contents($path);
        $image = CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        foreach ($image !== false ? self::OTHER_WIDTHS : [] as $width) {
            $small = imagesx($image) > $width ? imagescale($image, $width) : false;
            if ($small === false) {
                continue;
            }
            imagefilter($small, \IMG_FILTER_GRAYSCALE);
            ob_start();
            imagejpeg($small, null, 85);
            unset($small);
            if ($this->readsAs($receipt, (string) ob_get_clean(), 'image/jpeg', $stored)) {
                return true;
            }
        }

        return false;
    }

    /** @param array{int, int} $stored */
    private function readsAs(CourseReceipt $receipt, string $content, string $mimeType, array $stored): bool
    {
        $size = @getimagesizefromstring($content);

        return $size !== false && $this->gaps($receipt, $this->parseContent($content, $mimeType), $stored, [$size[0], $size[1]]) === [];
    }

    /** La copie se lit aussi bien que l'image d'origine: memes montants dans le meme ordre, meme total, meme date. */
    private function readsAsWell(\App\Model\CourseParsedReceipt $original, string $content, string $mimeType): bool
    {
        $copy = $this->parseContent($content, $mimeType);
        $facts = static fn (\App\Model\CourseParsedReceipt $parsed): array => [$parsed->total, $parsed->date?->format('Y-m-d'), array_map(static fn (\App\Model\CourseParsedLine $line): float => $line->paid(), $parsed->lines)];

        return $copy !== null && $facts($copy) == $facts($original);
    }

    private function sameTotal(CourseReceipt $receipt, \App\Model\CourseParsedReceipt $parsed): bool
    {
        return $parsed->total !== null && abs($parsed->total - $receipt->getTotalAmount()) < 0.005;
    }

    /**
     * Ce qui empeche une image d'etre surement celle du ticket enregistre; vide quand tout correspond.
     *
     * @param array{int, int} $stored   taille de l'image gardee
     * @param array{int, int} $original taille de l'image du dossier
     *
     * @return list<string>
     */
    private function gaps(CourseReceipt $receipt, ?\App\Model\CourseParsedReceipt $parsed, array $stored, array $original): array
    {
        if ($parsed === null) {
            return ['aucun ticket ne s\'y lit'];
        }
        $gaps = [];
        if (!$this->sameTotal($receipt, $parsed)) {
            $gaps[] = 'son total est ' . ($parsed->total !== null ? FrenchNumber::money($parsed->total) : 'illisible');
        }
        if ($parsed->date === null || $parsed->date->format('Y-m-d') !== $receipt->getPurchaseDate()?->format('Y-m-d')) {
            $gaps[] = 'sa date est ' . ($parsed->date?->format('d/m/Y') ?? 'illisible');
        }
        $read = array_map(static fn (\App\Model\CourseParsedLine $line): int => (int) round($line->paid() * 100), $parsed->lines);
        $kept = array_map(static fn (CourseReceiptLine $line): int => (int) round($line->getPaidAmount() * 100), array_values($receipt->getLines()->toArray()));
        sort($read);
        sort($kept);
        if (count($read) !== count($kept)) {
            $gaps[] = sprintf('%d ligne(s) s\'y lisent pour %d enregistrée(s)', count($read), count($kept));
        } elseif ($read !== $kept) {
            $counts = [array_count_values($read), array_count_values($kept)];
            $only = static fn (array $here, array $there): string => implode(' ; ', array_map(static fn (int $cents): string => FrenchNumber::money($cents / 100), array_keys(array_filter($here, static fn (int $count, int $cents): bool => $count > ($there[$cents] ?? 0), \ARRAY_FILTER_USE_BOTH))));
            $gaps[] = sprintf('le montant de certaines lignes diffère (lu sur l\'image : %s ; enregistré : %s)', $only(...$counts), $only($counts[1], $counts[0]));
        }
        // Une image reduite garde ses proportions, a un pixel pres.
        if (abs($original[0] * $stored[1] / $original[1] - $stored[0]) > 1.0) {
            $gaps[] = 'ses proportions ne sont pas celles de l\'image gardée';
        }

        return $gaps;
    }
}
