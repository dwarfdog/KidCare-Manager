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
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/tiff',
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
     */
    public function attach(User $user, CourseReceipt $receipt, UploadedFile $file, string $path, string $mimeType): CourseAttachment
    {
        if ($file->getSize() === null || $file->getSize() > self::MAX_SIZE) {
            throw new \InvalidArgumentException('Le fichier ne doit pas dépasser 20 Mo.');
        }
        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw new \InvalidArgumentException('Format non pris en charge. Formats acceptés : photo (JPEG, PNG, WEBP, HEIC), PDF, TXT, DOCX, CSV, XLSX.');
        }

        $attachment = (new CourseAttachment())
            ->setUser($user)
            ->setReceipt($receipt)
            ->setEncryptedOriginalName($this->encryption->encrypt($file->getClientOriginalName()) ?? '')
            ->setMimeType($mimeType)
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
            ->setOriginalHash($source->getOriginalHash());
        $this->store($copy, $this->content($source));
        $this->entityManager->persist($copy);

        return $copy;
    }

    /** Contenu en clair du fichier. */
    public function content(CourseAttachment $attachment): string
    {
        return $this->documentEncryption->decrypt($this->storage->read($attachment->getPublicId(), $attachment->getContentHash()));
    }

    /**
     * Copie en clair du fichier dans un fichier temporaire, le temps d'une lecture. A supprimer par l'appelant.
     */
    public function temporaryCopy(CourseAttachment $attachment): string
    {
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
        file_put_contents($path, $this->content($attachment));

        return $path;
    }

    public function extension(CourseAttachment $attachment): string
    {
        return self::EXTENSIONS[$attachment->getMimeType()] ?? 'bin';
    }

    /**
     * Une fois le ticket lu, une image est remplacee par sa version legere: l'original n'est pas garde.
     */
    public function lighten(CourseAttachment $attachment): void
    {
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
     * Certains navigateurs/OS n'envoient pas toujours un mime-type fiable pour .docx/.csv/.heic ;
     * on retombe sur l'extension du nom de fichier dans ce cas.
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
