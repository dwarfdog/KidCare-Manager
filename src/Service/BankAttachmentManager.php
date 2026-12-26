<?php

namespace App\Service;

use App\Entity\BankAttachment;
use App\Entity\BankTransaction;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class BankAttachmentManager
{
    private const MAX_SIZE = 20 * 1024 * 1024;
    private const ALLOWED_MIME_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * Prefixe du contenu chiffre par DocumentEncryptionService. Un PDF ou une image en clair ne commence jamais ainsi.
     */
    private const ENCRYPTED_PREFIX = 'v1:';

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly DocumentEncryptionService $documents,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
    ) {
    }

    public function attach(User $user, BankTransaction $transaction, UploadedFile $file): BankAttachment
    {
        if ($file->getSize() === false || $file->getSize() > self::MAX_SIZE) {
            throw new \InvalidArgumentException('La pièce jointe ne doit pas dépasser 20 Mo.');
        }

        $mimeType = $file->getMimeType() ?? '';
        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw new \InvalidArgumentException('Seuls les fichiers PDF et les images sont acceptés.');
        }

        $attachment = (new BankAttachment())
            ->setUser($user)
            ->setTransaction($transaction)
            ->setEncryptedOriginalName($this->encryption->encrypt($file->getClientOriginalName()) ?? '')
            ->setMimeType($mimeType);
        // Le fichier est chiffre comme les tickets et les documents des nounous: une copie
        // de la base ou d'une sauvegarde ne livre pas les releves et factures joints.
        $this->store($attachment, (string) file_get_contents($file->getPathname()));

        $this->entityManager->persist($attachment);
        $this->auditLogger->record($user, 'bank.attachment.create', 'bank_attachment', $attachment->getPublicId(), [
            'transaction' => $transaction->getPublicId(),
            'mime' => $mimeType,
            'size' => $attachment->getSizeBytes(),
        ]);

        return $attachment;
    }

    public function archive(User $user, BankAttachment $attachment): void
    {
        $attachment->archive();
        $this->auditLogger->record($user, 'bank.attachment.archive', 'bank_attachment', $attachment->getPublicId());
    }

    public function originalName(BankAttachment $attachment): string
    {
        return $this->encryption->decrypt($attachment->getEncryptedOriginalName());
    }

    /** Le fichier lisible: dechiffre, ou tel quel pour une piece enregistree en clair. */
    public function content(BankAttachment $attachment): string
    {
        $stored = $attachment->getStoredContent();

        return self::isEncryptedContent($stored) ? $this->documents->decrypt($stored) : $stored;
    }

    public function isEncrypted(BankAttachment $attachment): bool
    {
        return self::isEncryptedContent($attachment->getStoredContent());
    }

    /**
     * Reprise d'une piece enregistree en clair (app:bank:encrypt-attachments). Le contenu chiffre est relu et compare
     * avant d'etre garde. Faux si la piece etait deja chiffree.
     */
    public function encryptExisting(BankAttachment $attachment): bool
    {
        if ($this->isEncrypted($attachment)) {
            return false;
        }

        $this->store($attachment, $attachment->getStoredContent());

        return true;
    }

    private function store(BankAttachment $attachment, string $plain): void
    {
        $stored = $this->documents->encrypt($plain);
        if (!hash_equals($plain, $this->documents->decrypt($stored))) {
            throw new \RuntimeException('Le chiffrement de la pièce jointe a échoué : rien n\'a été enregistré.');
        }

        $attachment->setStoredContent($stored, hash('sha256', $plain), strlen($plain));
    }

    private static function isEncryptedContent(string $stored): bool
    {
        return str_starts_with($stored, self::ENCRYPTED_PREFIX);
    }
}
