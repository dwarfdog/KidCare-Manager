<?php

namespace App\Service\Course;

use App\Entity\CourseAttachment;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\DocumentEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Fichier d'un ticket: chiffre avec la cle des documents de l'application et garde hors de la base (un
 * fichier par piece, voir CourseAttachmentStorage; la base n'en garde que l'empreinte). Pour une image,
 * il est ramene a une version legere une fois le ticket lu (l'original n'est pas garde).
 */
final class CourseAttachmentManager
{
    private const MAX_SIZE = 20 * 1024 * 1024;
    private const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp',
        'text/plain', 'text/csv',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    private const EXTENSIONS = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'image/bmp' => 'bmp', 'image/tiff' => 'tif', 'text/plain' => 'txt', 'text/csv' => 'csv', 'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly DocumentEncryptionService $documentEncryption,
        private readonly CourseReceiptFilePreparer $preparer,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAuditLogger $auditLogger,
        private readonly CourseAttachmentStorage $storage,
    ) {
    }

    /**
     * Type du fichier envoye, tel que l'application le traite. Une photo HEIC est annoncee en JPEG:
     * elle est convertie avant toute lecture (voir CourseReceiptFilePreparer).
     */
    public function mimeTypeOf(UploadedFile $file): string
    {
        $mimeType = $this->resolveMimeType($file);

        return $this->preparer->isHeic($mimeType, $file->getClientOriginalExtension()) ? 'image/jpeg' : $mimeType;
    }

    /**
     * Enregistre le fichier d'un ticket, chiffre.
     *
     * @param string $path     fichier a garder (l'envoi lui-meme, ou sa conversion depuis le HEIC)
     * @param string $mimeType type de ce fichier
     * @param bool $keepAsSent image envoyee « Sans retouche »: lighten() ne la remplace pas
     */
    public function attach(User $user, CourseReceipt $receipt, UploadedFile $file, string $path, string $mimeType, bool $keepAsSent = false): CourseAttachment
    {
        if ($file->getSize() === null || $file->getSize() > self::MAX_SIZE) {
            throw new CourseReadingException('Le fichier ne doit pas dépasser 20 Mo.');
        }
        if ($file->getSize() === 0) {
            throw new CourseReadingException('Ce fichier est vide (0 octet) : il n\'y a rien à lire.');
        }
        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw new CourseReadingException('Format non pris en charge. Formats acceptés : photo (JPEG, PNG, WEBP, HEIC), PDF, TXT, DOCX, CSV, XLSX.');
        }

        $attachment = (new CourseAttachment())
            ->setUser($user)
            ->setReceipt($receipt)
            ->setEncryptedOriginalName($this->encryption->encrypt($file->getClientOriginalName()) ?? '')
            ->setMimeType($mimeType)
            ->setKeptAsSent($keepAsSent)
            // Empreinte de l'envoi lui-meme (avant conversion du HEIC, avant allegement de l'image).
            ->setOriginalHash(hash_file('sha256', $file->getPathname()) ?: null);
        $this->store($attachment, (string) file_get_contents($path));

        $this->entityManager->persist($attachment);
        $this->auditLogger->record($user, 'courses.attachment.create', 'course_attachment', $attachment->getPublicId(), [
            'receipt' => $receipt->getPublicId(),
            'mime' => $mimeType,
            'size' => $attachment->getSizeBytes(),
        ]);

        return $attachment;
    }

    /**
     * Copie le fichier d'un ticket sur un autre ticket lu dans le meme fichier (bande de deux tickets).
     */
    public function duplicate(CourseAttachment $source, CourseReceipt $target): CourseAttachment
    {
        $copy = (new CourseAttachment())
            ->setUser($source->getUser())
            ->setReceipt($target)
            ->setEncryptedOriginalName($source->getEncryptedOriginalName())
            ->setMimeType($source->getMimeType())
            ->setKeptAsSent($source->isKeptAsSent())
            ->setOriginalHash($source->getOriginalHash());
        $this->store($copy, $this->content($source));
        $this->entityManager->persist($copy);

        return $copy;
    }

    /** Le fichier de cette piece est sur le disque (il peut manquer: dossier « tickets » perdu ou pas copie). */
    public function isAvailable(CourseAttachment $attachment): bool
    {
        return $this->storage->exists($attachment->getPublicId(), $attachment->getContentHash());
    }

    /**
     * Contenu en clair du fichier.
     *
     * @throws \RuntimeException fichier absent ou illisible (voir isAvailable())
     */
    public function content(CourseAttachment $attachment): string
    {
        return $this->documentEncryption->decrypt($this->storage->read($attachment->getPublicId(), $attachment->getContentHash()));
    }

    /**
     * Copie en clair du fichier dans un fichier temporaire, le temps d'une lecture. A supprimer par l'appelant.
     * Une photo enregistree couchee y est remise a l'endroit (CourseReceiptFilePreparer::uprightCopy()).
     *
     * @throws \RuntimeException fichier absent ou illisible (voir isAvailable()): aucun fichier temporaire ne reste
     */
    public function temporaryCopy(CourseAttachment $attachment): string
    {
        // Lu d'abord: un fichier absent ne laisse pas un fichier temporaire vide derriere lui.
        $content = $this->content($attachment);
        $path = @tempnam(sys_get_temp_dir(), 'course_att_');
        if ($path === false) {
            throw new \RuntimeException('Impossible de créer un fichier temporaire pour lire le ticket.');
        }
        @unlink($path);
        $path .= '.' . $this->extension($attachment);
        // Le ticket en clair n'est lisible que par le compte du serveur, des sa creation.
        if (@touch($path)) {
            @chmod($path, 0600);
        }
        file_put_contents($path, $content);
        $upright = CourseReceiptFilePreparer::uprightCopy($path);
        if ($upright !== null) {
            @unlink($path);
            $path = $upright;
        }

        return $path;
    }

    public function extension(CourseAttachment $attachment): string
    {
        return self::EXTENSIONS[$attachment->getMimeType()] ?? 'bin';
    }

    /**
     * Une fois le ticket lu, une image est remplacee par sa version legere: l'original n'est pas garde, sauf envoye « Sans
     * retouche ».
     */
    public function lighten(CourseAttachment $attachment): void
    {
        if ($attachment->isKeptAsSent()) {
            return;
        }
        $path = $this->temporaryCopy($attachment);
        try {
            $light = $this->preparer->light($path, $attachment->getMimeType());
            if ($light !== null) {
                $attachment->setMimeType($light['mimeType']);
                $this->store($attachment, $light['content']);
            }
        } finally {
            @unlink($path);
        }
    }

    /** Remplace le fichier d'une piece; l'ancien est supprime une fois la base enregistree. */
    public function replaceContent(CourseAttachment $attachment, string $content, string $mimeType): void
    {
        $attachment->setMimeType($mimeType);
        $this->store($attachment, $content);
    }

    /** Contenu en clair d'un fichier du dossier des tickets. */
    public function clear(string $encrypted): string
    {
        return $this->documentEncryption->decrypt($encrypted);
    }

    public function archive(User $user, CourseAttachment $attachment): void
    {
        $attachment->archive();
        $this->auditLogger->record($user, 'courses.attachment.archive', 'course_attachment', $attachment->getPublicId());
    }

    public function originalName(CourseAttachment $attachment): string
    {
        return $this->encryption->decrypt($attachment->getEncryptedOriginalName());
    }

    private function store(CourseAttachment $attachment, string $content): void
    {
        // La taille et l'empreinte gardees dans la base sont celles du contenu en clair.
        $previous = $attachment->getContentHash();
        $hash = hash('sha256', $content);
        $this->storage->write($attachment->getPublicId(), $hash, $this->documentEncryption->encrypt($content));
        if ($previous !== '' && $previous !== $hash) {
            // Contenu remplace (image allegee): l'ancien fichier part une fois la base enregistree.
            $this->storage->discard($attachment->getPublicId(), $previous);
        }
        $attachment->setEncrypted(true)->setMeasures(strlen($content), $hash);
    }

    /**
     * Certains navigateurs/OS n'envoient pas toujours un mime-type fiable pour .docx/.csv/.heic: l'extension du nom de
     * fichier est alors utilisee.
     */
    private function resolveMimeType(UploadedFile $file): string
    {
        $mimeType = $file->getMimeType() ?? '';
        if ($mimeType !== '' && $mimeType !== 'application/octet-stream' && $mimeType !== 'text/plain') {
            return $mimeType;
        }

        $extension = strtolower($file->getClientOriginalExtension());

        return match ($extension) {
            'csv' => 'text/csv',
            'txt' => 'text/plain',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'heic', 'heif' => 'image/heic',
            default => $mimeType,
        };
    }
}
