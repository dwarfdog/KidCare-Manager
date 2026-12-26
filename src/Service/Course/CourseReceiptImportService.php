<?php

namespace App\Service\Course;

use App\Entity\BankAccount;
use App\Entity\CourseAttachment;
use App\Entity\CourseImportProfile;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Model\CourseParsedLine;
use App\Repository\CourseAttachmentRepository;
use App\Repository\CourseSettingsRepository;
use App\Model\CourseParsedPayment;
use App\Model\CourseParsedReceipt;
use App\Entity\CourseAiUsage;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptParts;
use App\Service\Course\Recognition\CourseLineHinter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Orchestre l'import d'un ticket: extraction du texte/des lignes (App\Service\Course\CourseReceiptExtractorResolver,
 * App\Service\Course\CourseStructuredRowReader), analyse heuristique (App\Service\Course\CourseReceiptParser),
 * auto-association produit/magasin, puis creation d'un brouillon App\Entity\CourseReceipt en statut "pending_review".
 *
 * Le ticket passe ensuite par l'ecran de relecture (App\Service\Course\CourseReceiptReviewService::confirm()), sauf
 * s'il est juge sur et que la confirmation sans relecture est active (App\Service\Course\CourseReceiptAutoConfirmer).
 *
 * Un fichier porte presque toujours un seul ticket. Quand il en porte plusieurs (bande Auchan Drive de
 * deux commandes), un ticket est cree par bloc: le premier est celui de l'import, les suivants sont
 * rendus par siblings().
 */
final class CourseReceiptImportService implements ResetInterface
{
    private const READING_FAILED = 'La relecture par Claude demandée pour ce ticket n\'a pas abouti';
    private const CSV_EXTENSIONS = ['csv'];
    private const XLSX_EXTENSIONS = ['xlsx', 'xls'];

    /** @var list<CourseReceipt> autres tickets lus dans le meme fichier par la derniere lecture */
    private array $siblings = [];

    /** @var array<string, array{confirmed: bool, reason: string}> issue de la confirmation sans relecture, par ticket */
    private array $outcomes = [];

    public function __construct(
        private readonly CourseReceiptExtractorResolver $extractorResolver,
        private readonly CourseReceiptLocalReader $localReader,
        private readonly CourseReceiptParser $parser,
        private readonly CourseStructuredRowReader $structuredRowReader,
        private readonly CourseProductMatcher $productMatcher,
        private readonly CourseStoreMatcher $storeMatcher,
        private readonly CourseCategorySuggester $categorySuggester,
        private readonly CourseAttachmentManager $attachmentManager,
        private readonly CourseAttachmentRepository $attachments,
        private readonly CourseReceiptFilePreparer $preparer,
        private readonly ImageTextExtractor $imageExtractor,
        private readonly PdfTextExtractor $pdfExtractor,
        private readonly CourseReceiptFormatManager $formatManager,
        private readonly CourseAiReader $aiReader,
        private readonly CourseReceiptAutoConfirmer $autoConfirmer,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseAuditLogger $auditLogger,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseLineHinter $lineHinter,
        private readonly LoggerInterface $logger,
        private readonly CourseQueue $queue,
        private readonly CourseReceiptAssembler $assembler,
        private readonly CourseReadingCrashGuard $crashGuard,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->siblings = $this->outcomes = [];
    }

    /**
     * Fichier deja envoye: le meme fichier, octet pour octet, porte par un ticket non archive.
     *
     * Rend ce premier envoi, ou null. Sert a prevenir avant d'enregistrer un second ticket pour le meme achat.
     */
    public function sentBefore(User $user, UploadedFile $file): ?CourseAttachment
    {
        $hash = @hash_file('sha256', $file->getPathname());

        return is_string($hash) ? $this->attachments->findSentBefore($user, $hash) : null;
    }

    /** @return list<CourseReceipt> autres tickets crees par la derniere lecture, quand le fichier en portait plusieurs */
    public function siblings(): array
    {
        return $this->siblings;
    }

    /**
     * Issue de la confirmation sans relecture tentee a la derniere lecture; null si elle n'a pas ete tentee.
     *
     * @return array{confirmed: bool, reason: string}|null
     */
    public function outcome(CourseReceipt $receipt): ?array
    {
        return $this->outcomes[$receipt->getPublicId()] ?? null;
    }

    /**
     * Enregistre un ticket envoye et le lit.
     *
     * @param bool|null $confirmSure confirmer sans relecture un ticket sur; null: selon le reglage de l'utilisateur
     * @param bool $defer vrai: un fichier qui demande une lecture optique (image, PDF scanne) est seulement
     *                    enregistre, en statut "processing"; il est lu ensuite a part par readPending()
     *                    (commande app:courses:read), pour ne pas faire attendre la page
     * @param (\Closure(CourseReceipt): void)|null $together appelee avant le premier enregistrement du ticket: ce qu'elle
     *                    ajoute a l'unite de travail est ecrit avec lui, ou pas du tout
     * @param bool $keepAsSent image envoyee « Sans retouche »: aucune version legere ne la remplace
     *
     * @throws CourseReadingException quand le fichier ne peut pas etre pris (format, photo HEIC sans outil de conversion)
     */
    public function import(User $user, UploadedFile $file, ?BankAccount $account, ?CourseImportProfile $profile = null, bool $defer = false, ?bool $confirmSure = null, ?\Closure $together = null, bool $keepAsSent = false): CourseReceipt
    {
        $this->siblings = [];
        $this->outcomes = [];
        $extension = strtolower($file->getClientOriginalExtension());
        $mimeType = $this->attachmentManager->mimeTypeOf($file);
        $path = $file->getPathname();
        $converted = null;
        if ($this->preparer->isHeic($file->getMimeType() ?? '', $extension)) {
            $converted = $this->preparer->heicToJpeg($path);
            $path = $converted;
            $extension = 'jpg';
        }
        // Une photo enregistree couchee est remise a l'endroit avant d'etre gardee et lue.
        $upright = CourseReceiptFilePreparer::uprightCopy($path);
        $photoNote = CourseReceiptFilePreparer::photoNote($path, $upright, $keepAsSent);
        if ($upright !== null) {
            if ($converted !== null) {
                @unlink($converted);
            }
            $converted = $path = $upright;
        }

        try {
            $refusal = $this->imageExtractor->supports($mimeType, $extension) ? CourseReceiptFilePreparer::sizeRefusal($path) : null;
            if ($refusal !== null) {
                throw new CourseReadingException($refusal);
            }
            $receipt = (new CourseReceipt())
                ->setUser($user)
                ->setAccount($account)
                ->setPurchaseDate(null)
                ->setSourceFormat($this->extractorResolver->sourceFormatFor($mimeType, $extension))
                ->setStatus(CourseReceipt::STATUS_PROCESSING)
                ->setReadingNotes($photoNote !== null ? [$photoNote] : []);
            // Le ticket n'entre en base qu'avec son fichier: refuse ou impossible a ecrire, il n'en reste rien.
            $attachment = $this->attachmentManager->attach($user, $receipt, $file, $path, $mimeType, $keepAsSent);
            $this->entityManager->persist($receipt);
            if ($together !== null) {
                $together($receipt);
            }

            if (!$defer || !$this->needsOpticalReading($path, $mimeType, $extension)) {
                $this->read($user, $receipt, $path, $mimeType, $extension, $profile);
                $this->finish($user, $receipt, $attachment, $confirmSure);
            }
            $this->auditLogger->record($user, 'courses.receipt.import', 'course_receipt', $receipt->getPublicId(), [
                'source_format' => $receipt->getSourceFormat(),
                'status' => $receipt->getStatus(),
            ]);

            return $receipt;
        } finally {
            if ($converted !== null) {
                @unlink($converted);
            }
        }
    }

    /** Lit un ticket enregistre en attente de lecture (statut "processing"), a partir de son fichier. */
    public function readPending(CourseReceipt $receipt): void
    {
        $user = $receipt->getUser();
        $attachment = $this->attachments->findActiveForReceipt($receipt)[0] ?? null;
        $this->siblings = [];
        $this->outcomes = [];
        if ($user === null || $receipt->isArchived() || $receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING) {
            return;
        }
        if ($attachment === null) {
            $receipt->setStatus(CourseReceipt::STATUS_FAILED)->setProcessingErrors(['Le fichier de ce ticket est introuvable.']);

            return;
        }

        $this->crashGuard->watch($receipt);
        try {
            $path = $this->attachmentManager->temporaryCopy($attachment);
        } catch (\RuntimeException) {
            $this->crashGuard->done();
            // Le ticket ne reste pas « en cours de lecture »: il est rendu avec sa raison, a saisir a la main.
            $receipt->setStatus(CourseReceipt::STATUS_FAILED)->setProcessingErrors([$this->attachmentManager->isAvailable($attachment) ? 'Le fichier de ce ticket ne peut pas être ouvert.' : 'Le fichier de ce ticket est introuvable.']);

            return;
        }
        try {
            $this->read($user, $receipt, $path, $attachment->getMimeType(), $this->attachmentManager->extension($attachment), null);
            $this->finish($user, $receipt, $attachment, null);
        } finally {
            $this->crashGuard->done();
            @unlink($path);
        }
    }

    /**
     * Relecture par Claude, a la demande, a partir du fichier garde avec le ticket.
     *
     * @throws CourseAiException
     */
    public function rereadWithAiFromAttachment(User $user, CourseReceipt $receipt): void
    {
        $attachment = $this->attachments->findActiveForReceipt($receipt)[0] ?? null;
        $this->crashGuard->watch($receipt, true);
        try {
            $path = $attachment !== null ? $this->attachmentManager->temporaryCopy($attachment) : null;
        } catch (\RuntimeException) {
            $this->crashGuard->done();
            throw new CourseAiException('Le fichier original de ce ticket est introuvable ou illisible sur le serveur : rien n\'a été envoyé à Claude, et le ticket n\'a pas changé.');
        }
        try {
            $this->rereadWithAi($user, $receipt, $path, $attachment?->getMimeType() ?? '', $attachment !== null ? $this->attachmentManager->extension($attachment) : '');
        } finally {
            $this->crashGuard->done();
            if ($path !== null) {
                @unlink($path);
            }
        }
    }

    /** Nombre de demandes a Claude prevues pour relire ce ticket, d'apres le texte deja lu (voir CourseAiReader::read()). */
    public function claudeRequests(CourseReceipt $receipt): int
    {
        return $receipt->getFilePart() !== null ? 1 : CourseReceiptParts::count($this->formatManager->rawText($receipt));
    }

    /** Remarque laissee sur un ticket dont la relecture par Claude, faite en arriere-plan, n'a pas abouti. */
    public static function noteFailedReading(CourseReceipt $receipt, string $why): void
    {
        $notes = array_filter($receipt->getReadingNotes(), static fn (string $note): bool => !str_starts_with($note, self::READING_FAILED));
        $receipt->setReadingNotes([...$notes, self::READING_FAILED . ' (' . rtrim($why, '. ') . ') : les lignes affichées n\'ont pas changé.']);
    }

    /** Vrai pour une image ou un PDF sans texte: leur lecture passe par Tesseract, et prend du temps. */
    private function needsOpticalReading(string $path, string $mimeType, string $extension): bool
    {
        if ($this->pdfExtractor->supports($mimeType, $extension)) {
            return !$this->pdfExtractor->hasNativeText($path);
        }

        return $this->imageExtractor->supports($mimeType, $extension);
    }

    private function read(User $user, CourseReceipt $receipt, string $path, string $mimeType, string $extension, ?CourseImportProfile $profile): void
    {
        try {
            $parts = $this->extractParsedReceipts($receipt, $path, $mimeType, $extension, $profile);
            foreach ($parts as $index => $parsed) {
                $target = $receipt;
                if ($index > 0) {
                    // Un autre ticket du meme fichier: il garde le meme texte lu, et son rang dans le fichier.
                    $target = (new CourseReceipt())
                        ->setUser($user)
                        ->setAccount($receipt->getAccount())
                        ->setSourceFormat($receipt->getSourceFormat())
                        ->setEncryptedOcrRawText($receipt->getEncryptedOcrRawText())
                        ->setReadingNotes($receipt->getReadingNotes());
                    $this->entityManager->persist($target);
                    $this->siblings[] = $target;
                }
                if (count($parts) > 1) {
                    $target->setFilePart($index + 1);
                    $parsed = $this->withWarning($parsed, sprintf('Ce fichier porte %d tickets, chacun avec son paiement : celui-ci est le n° %d. Les autres sont dans la liste des tickets.', count($parts), $index + 1));
                }
                $this->applyParsedReceipt($user, $target, $parsed);
                $target->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
            }
        } catch (\Throwable $e) {
            $shown = CourseReadingException::shown($e, 'La lecture de ce fichier s\'est arrêtée sur une erreur inattendue du serveur.');
            if (!$e instanceof CourseReadingException || $e->getPrevious() !== null) {
                $this->logger->error('Ticket non lu.', ['receipt' => $receipt->getPublicId(), 'exception' => $e]);
            }
            $receipt->setStatus(CourseReceipt::STATUS_FAILED);
            $receipt->setProcessingErrors([$shown]);
            // Un autre ticket du meme fichier, cree mais pas encore lu, ne reste pas « Lecture en cours ».
            foreach ($this->siblings as $sibling) {
                if ($sibling->getStatus() === CourseReceipt::STATUS_PROCESSING) {
                    $sibling->setStatus(CourseReceipt::STATUS_FAILED)->setProcessingErrors([$shown]);
                }
            }
        }
    }

    /**
     * Fin d'une lecture: le fichier est allege, copie sur les autres tickets du meme fichier, puis les tickets surs
     * sont confirmes sans relecture si c'est demande.
     */
    private function finish(User $user, CourseReceipt $receipt, CourseAttachment $attachment, ?bool $confirmSure): void
    {
        try {
            $this->attachmentManager->lighten($attachment);
        } catch (\Throwable) {
            // L'allegement du fichier est un confort: son echec ne doit pas faire perdre la lecture.
        }
        foreach ($this->siblings as $sibling) {
            $this->attachmentManager->duplicate($attachment, $sibling);
        }
        if ($confirmSure ?? $this->settings->forUser($user)->isAutoConfirmSure()) {
            // Les tickets doivent exister en base avant de chercher leurs operations.
            $this->entityManager->flush();
            $this->confirmSure($user, $receipt);
        }
        // Les lignes qu'aucun article ne reconnait, sur les tickets qui restent a relire: Claude dit ce qu'elles sont
        // (propositions montrees a la relecture, jamais appliquees d'office), quand la recherche automatique des
        // produits est active et que le budget le permet. Un echec ne fait jamais perdre la lecture.
        foreach ([$receipt, ...$this->siblings] as $candidate) {
            if ($candidate->isPendingReview()) {
                $this->lineHinter->automatic($user, $candidate);
            }
        }
    }

    /**
     * Tente la confirmation sans relecture des tickets d'un fichier, sous le verrou d'ecriture du compte.
     *
     * Le verrou du premier ticket est celui de sa lecture; un autre ticket du fichier deja ouvert ailleurs est laisse a
     * relire.
     */
    private function confirmSure(User $user, CourseReceipt $receipt): void
    {
        $writes = $this->queue->receiptsWriteLock($user);
        if (!CourseQueue::waitFor($writes, 10.0)) {
            foreach ([$receipt, ...$this->siblings] as $candidate) {
                if ($candidate->isPendingReview()) {
                    $candidate->setReadingNotes([...$candidate->getReadingNotes(), CourseReceiptAutoConfirmer::NOTE_PREFIX . ' : un autre ticket était en cours d\'enregistrement. « Revérifier les tickets à relire » refait la tentative.']);
                }
            }

            return;
        }
        $held = [$receipt->getPublicId()];
        try {
            foreach ([$receipt, ...$this->siblings] as $candidate) {
                $lock = $candidate === $receipt ? null : $this->queue->receiptLock($candidate->getPublicId());
                if ($lock !== null && !$lock->acquire()) {
                    continue;
                }
                try {
                    // La lecture dure: le ticket a pu etre archive ou confirme pendant ce temps.
                    $this->entityManager->refresh($candidate);
                    if ($candidate->isPendingReview() && !$candidate->isArchived()) {
                        $this->outcomes[$candidate->getPublicId()] = $this->autoConfirmer->attemptAndNote($user, $candidate, false, $held);
                        $this->entityManager->flush();
                    }
                } finally {
                    $lock?->release();
                }
            }
        } finally {
            $writes->release();
        }
    }

    /**
     * Relit un ticket non confirme a partir du texte deja extrait (apres le reglage d'un format par exemple) et
     * remplace ses lignes.
     *
     * Renvoie faux quand le ticket n'a pas de texte a relire.
     */
    public function reread(User $user, CourseReceipt $receipt): bool
    {
        // Une relecture ne concerne que ce ticket: l'etat laisse par la lecture d'un autre fichier (tickets freres,
        // issues de confirmation) ne doit pas pouvoir etre lu a sa suite.
        $this->siblings = [];
        $this->outcomes = [];
        $rawText = $this->formatManager->rawText($receipt);
        if ($receipt->isConfirmed() || $receipt->isArchived() || trim($rawText) === '') {
            return false;
        }
        $parts = $this->parser->parseAll($rawText, $this->formatManager->readersFor($user));
        $kept = array_filter($receipt->getReadingNotes(), CourseAiReader::saysNotAReceipt(...)) !== [] ? CourseAiReader::NOT_A_RECEIPT
            : (array_filter($receipt->getReadingNotes(), CourseAiReader::saysPartRefused(...)) !== [] ? CourseAiReader::PART_NOT_A_RECEIPT : null);
        // Un ticket lu dans un fichier qui en porte plusieurs ne relit que son bloc.
        $part = $parts[($receipt->getFilePart() ?? 1) - 1] ?? $parts[0];
        // La remarque tient au fichier, que cette relecture ne change pas.
        // Une page restee sans montant ne se relit pas dans le texte: sa remarque reste.
        $unread = array_filter($receipt->getReadingNotes(), static fn (string $note): bool => CourseReceiptParser::isPageNote($note) && str_contains($note, 'aucun montant'));
        $part = array_reduce($unread, CourseReceiptParser::noted(...), $part);
        $this->applyParsedReceipt($user, $receipt, $kept !== null ? $this->withWarning($part, $kept) : $part);
        $receipt->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);

        return true;
    }

    /**
     * @return non-empty-list<CourseParsedReceipt> les tickets du fichier, dans l'ordre
     */
    private function extractParsedReceipts(CourseReceipt $receipt, string $filePath, string $mimeType, string $extension, ?CourseImportProfile $profile): array
    {
        $custom = $receipt->getUser() !== null ? $this->formatManager->readersFor($receipt->getUser()) : [];
        if (in_array($extension, self::CSV_EXTENSIONS, true) || in_array($extension, self::XLSX_EXTENSIONS, true)) {
            $parsed = $this->extractStructured($receipt, $filePath, $extension, $profile, $text);

            return [CourseReceiptImageMasker::isReceiptText($text) ? $parsed : $this->withWarning($parsed, CourseAiReader::NOT_A_RECEIPT)];
        }

        // Lecture par l'application seule (texte, puis lignes): la meme que rejoue le jeu de tickets de reference.
        ['text' => $rawText, 'parts' => $parts] = $this->localReader->read($filePath, $mimeType, $extension, $custom);

        $receipt->setEncryptedOcrRawText($this->encryption->encrypt($rawText));
        $judged = false;
        $verdict = null;
        foreach ($parts as $index => $part) {
            if ($this->asksClaude($receipt, $part)) {
                $reading = $this->withAiReading($receipt, $part, $rawText, $filePath, $mimeType, $extension, CourseAiUsage::TRIGGER_AUTO, $this->focus($index + 1, count($parts), $part));
                $parts[$index] = array_reduce(array_filter($part->warnings, CourseReceiptParser::isPageNote(...)), CourseReceiptParser::noted(...), $reading);
                continue;
            }
            // Le document est juge meme quand Claude n'est pas appele: ses lignes peuvent servir a une demande suivante.
            $verdict = $judged ? $verdict : $this->aiReader->judge($rawText, $filePath, $mimeType, $extension);
            $judged = true;
            $parts[$index] = $verdict !== null ? $this->withWarning($part, $verdict) : $part;
        }

        return $parts;
    }

    /** Consigne donnee a Claude quand le fichier porte plusieurs tickets: ne lire que celui-ci. */
    private function focus(int $rank, int $count, ?CourseParsedReceipt $part): ?string
    {
        if ($count < 2) {
            return null;
        }

        return sprintf(
            'This scan carries %d separate receipts printed one after the other on the same strip, each with its own total and payment. Read only receipt number %d from the top%s and ignore the others.',
            $count,
            $rank,
            $part?->total !== null ? sprintf(' (the OCR read its total as %s)', number_format($part->total, 2, '.', '')) : '',
        );
    }

    /**
     * Relecture par Claude d'un ticket deja importe, a la demande.
     *
     * Remplace les lignes du ticket par la lecture de Claude. Une partie qu'il n'a pas lue garde les lignes affichees, et un
     * total ou une date qu'il n'a pas lus ne remplacent pas ceux deja connus (CourseReceiptAssembler).
     *
     * @throws CourseAiException
     */
    public function rereadWithAi(User $user, CourseReceipt $receipt, ?string $filePath, string $mimeType, string $extension): void
    {
        $this->siblings = [];
        $this->outcomes = [];
        if ($receipt->isArchived()) {
            throw new CourseAiException('Ce ticket est archivé : il n\'est plus modifiable.');
        }
        if ($receipt->isConfirmed()) {
            throw new CourseAiException('Ce ticket est déjà confirmé : corrigez-le à la main.');
        }
        $rawText = $this->formatManager->rawText($receipt);
        $focus = $receipt->getFilePart() !== null ? $this->focus($receipt->getFilePart(), max(2, count($this->parser->parseAll($rawText, $this->formatManager->readersFor($user)))), null) : null;
        try {
            $parsed = $this->aiReader->read($user, $receipt, $rawText, $filePath, $mimeType, $extension, CourseAiUsage::TRIGGER_MANUAL, $focus);
        } catch (CourseAiException $exception) {
            if ($exception->getMessage() === CourseAiReader::NOT_A_RECEIPT && array_filter($receipt->getReadingNotes(), CourseAiReader::saysNotAReceipt(...)) === []) {
                // La remarque reste sur le ticket: ses lignes ne partent pas non plus (CourseLineHinter).
                $receipt->setReadingNotes([...$receipt->getReadingNotes(), CourseAiReader::NOT_A_RECEIPT]);
            }
            $this->notePartRefused($receipt);

            throw $exception;
        }
        if ($parsed->lines === []) {
            $this->notePartRefused($receipt);

            throw new CourseAiException('Claude n\'a trouvé aucune ligne sur ce ticket : la lecture affichée est gardée.');
        }
        // La demande dure: un ticket confirme ou archive pendant ce temps garde ses lignes.
        $this->entityManager->refresh($receipt);
        if ($receipt->isArchived() || $receipt->isConfirmed()) {
            throw new CourseAiException('Ce ticket a été ' . ($receipt->isArchived() ? 'archivé' : 'confirmé') . ' pendant la lecture par Claude : la lecture de Claude n\'a pas été appliquée.');
        }
        $assembled = $this->assembler->assemble($parsed, $this->aiReader->lastParts(), $this->shownReading($receipt), $this->aiReader->unsentLines($rawText));
        if ($assembled === null) {
            throw new CourseAiException('Claude n\'a pas lu tout ce ticket (' . rtrim($this->partFailure(), '. ') . '), et la lecture affichée est trop différente du texte du ticket pour savoir où garder ses lignes : elle n\'a pas changé. Demander une nouvelle lecture enverrait le ticket entier, et serait payé de nouveau.');
        }
        $this->aiReader->markAdopted();
        $assembled = array_reduce(array_filter($receipt->getReadingNotes(), CourseReceiptParser::isPageNote(...)), CourseReceiptParser::noted(...), $assembled);
        $this->applyParsedReceipt($user, $receipt, $this->partFailure() !== '' ? $this->withPartRefused($assembled) : $assembled);
        $receipt->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
    }

    /** Vrai quand la lecture locale ne tombe pas juste et que la lecture automatique par Claude est permise. */
    private function asksClaude(CourseReceipt $receipt, CourseParsedReceipt $local): bool
    {
        $user = $receipt->getUser();

        return !$local->balanced() && $user !== null && $this->aiReader->canReadAutomatically($user);
    }

    /**
     * Quand la lecture locale ne tombe pas juste avec le total et que la lecture automatique par Claude est permise
     * (cle, reglage, budget du compte), demande une relecture a Claude et garde la meilleure des deux.
     *
     * Un echec de Claude ne bloque rien: la lecture locale reste, avec une remarque.
     */
    private function withAiReading(CourseReceipt $receipt, CourseParsedReceipt $local, string $rawText, string $filePath, string $mimeType, string $extension, string $trigger, ?string $focus = null): CourseParsedReceipt
    {
        $user = $receipt->getUser();
        if ($user === null || !$this->asksClaude($receipt, $local)) {
            return $local;
        }

        try {
            $ai = $this->aiReader->read($user, $receipt, $rawText, $filePath, $mimeType, $extension, $trigger, $focus);
        } catch (CourseAiException $exception) {
            if ($exception->getMessage() === CourseAiReader::NOT_A_RECEIPT) {
                return $this->withWarning($local, CourseAiReader::NOT_A_RECEIPT);
            }

            return $this->withWarning($this->withPartRefused($local), 'La relecture par Claude n\'a pas abouti (' . rtrim($exception->getMessage(), '.') . ') : la lecture locale est affichée.');
        } catch (\Throwable) {
            // Toute autre erreur de la relecture (reponse inattendue, panne du service): la lecture locale reste.
            return $this->withWarning($this->withPartRefused($local), 'La relecture par Claude n\'a pas abouti (erreur inattendue) : la lecture locale est affichée.');
        }
        $assembled = $this->assembler->assemble($ai, $this->aiReader->lastParts(), $local, $this->aiReader->unsentLines($rawText));
        // Une lecture incomplete, ou completee par des lignes que Claude n'a pas vues, se juge une fois reunie avec la lecture
        // locale; une lecture entiere, sur ce que Claude a lu.
        $judged = $this->partFailure() !== '' || ($assembled !== null && count($assembled->lines) > count($ai->lines)) ? $assembled : $ai;
        if ($assembled !== null && $judged !== null && $judged->quality() > $local->quality()) {
            $ai = $this->partFailure() !== '' ? $this->withPartRefused($assembled) : $assembled;
            $this->aiReader->markAdopted();

            return $this->withWarning($ai, sprintf(
                'Lecture par %s : la lecture locale ne tombait pas juste avec le total, celle-ci en est plus proche%s.',
                $this->aiReader->modelLabel($ai->format) ?? 'Claude',
                $ai->balanced() ? ' (elle tombe juste)' : '',
            ));
        }

        // Les remarques de la lecture de Claude partent avec elle, sauf celles qui disent ce qui a ete envoye.
        foreach (array_filter($ai->warnings, CourseAiReader::isImageNote(...)) as $note) {
            $local = $this->withWarning($local, $note);
        }

        return $this->withWarning($this->withPartRefused($local), $this->partFailure() !== ''
            ? 'Claude a aussi relu ce ticket, sans en lire toutes les parties (' . rtrim($this->partFailure(), '. ') . ') ni faire mieux que la lecture locale, qui est affichée.'
            : 'Claude a aussi relu ce ticket, sans faire mieux que la lecture locale, qui est affichée.');
    }

    /** Pourquoi une partie du ticket n'a pas ete lue par Claude; vide quand il a tout lu. */
    private function partFailure(): string
    {
        foreach ($this->aiReader->lastParts() as $part) {
            if ($part['lines'] === null) {
                return (string) $part['why'];
            }
        }

        return '';
    }

    /** La lecture affichee d'un ticket a relire, telle que ses lignes la gardent. */
    private function shownReading(CourseReceipt $receipt): CourseParsedReceipt
    {
        $lines = [];
        foreach ($receipt->getLines() as $line) {
            $lines[] = new CourseParsedLine(
                (string) $this->encryption->decrypt($line->getEncryptedRawLabel()),
                $line->getQuantity(),
                $line->getUnit(),
                $line->getUnitPrice(),
                $line->getLineTotal(),
                $line->getConfidence(),
                $line->getDiscountAmount(),
                $line->getKind(),
                $line->getBarcode(),
            );
        }
        $store = (string) $this->encryption->decrypt($receipt->getEncryptedStoreNameGuess());

        return new CourseParsedReceipt(
            $store !== '' ? $store : null,
            $receipt->getPurchaseDate() !== null ? \DateTimeImmutable::createFromInterface($receipt->getPurchaseDate()) : null,
            $receipt->getDetectedTotal(),
            $lines,
            array_map(static fn (array $payment): CourseParsedPayment => new CourseParsedPayment((string) ($payment['label'] ?? ''), (float) ($payment['amount'] ?? 0), (string) ($payment['kind'] ?? CourseParsedPayment::KIND_OTHER)), array_values($receipt->getDetectedPayments())),
            $receipt->getStoreChainGuess(),
            $receipt->getStoreCountryGuess(),
            (string) $receipt->getReadingFormat(),
        );
    }

    /** La lecture locale gardee, avec la remarque qui retient ses lignes quand une partie du document n'est pas un ticket. */
    private function withPartRefused(CourseParsedReceipt $local): CourseParsedReceipt
    {
        return $this->aiReader->hasRefusedPart() ? $this->withWarning($local, CourseAiReader::PART_NOT_A_RECEIPT) : $local;
    }

    /**
     * La meme remarque sur un ticket dont la relecture n'a rien change. Des lignes deja lues par Claude ne viennent que
     * des parties envoyees: elles ne sont pas retenues.
     */
    private function notePartRefused(CourseReceipt $receipt): void
    {
        if ($this->aiReader->hasRefusedPart() && $this->aiReader->modelLabel((string) $receipt->getReadingFormat()) === null && !in_array(CourseAiReader::PART_NOT_A_RECEIPT, $receipt->getReadingNotes(), true)) {
            $receipt->setReadingNotes([...$receipt->getReadingNotes(), CourseAiReader::PART_NOT_A_RECEIPT]);
        }
    }

    private function withWarning(CourseParsedReceipt $receipt, string $warning): CourseParsedReceipt
    {
        return new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $receipt->total, $receipt->lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, [...$receipt->warnings, $warning]);
    }

    /** @param string|null $text recoit le tableau en texte: en-tetes, puis une ligne par rangee */
    private function extractStructured(CourseReceipt $receipt, string $filePath, string $extension, ?CourseImportProfile $profile, ?string &$text = null): CourseParsedReceipt
    {
        if (in_array($extension, self::CSV_EXTENSIONS, true)) {
            $inspection = $this->structuredRowReader->inspectCsv((string) file_get_contents($filePath));
        } else {
            $inspection = $this->structuredRowReader->inspectXlsx($filePath);
        }
        $text = $this->structuredRowReader->rowsToPlainText($inspection['headers'], $inspection['rows']);

        if ($profile !== null) {
            $lines = $this->structuredRowReader->mapRowsToLines($inspection['rows'], $profile);
            $total = array_sum(array_map(static fn (CourseParsedLine $l) => $l->lineTotal, $lines));

            return new CourseParsedReceipt(null, null, $total > 0 ? $total : null, $lines);
        }

        // Pas de profil: les colonnes sont reconnues a leur en-tete quand c'est possible.
        $guessed = $this->structuredRowReader->guessMapping($inspection['headers']);
        if ($guessed !== null) {
            $lines = $this->structuredRowReader->mapRows($inspection['rows'], $guessed);
            $total = array_sum(array_map(static fn (CourseParsedLine $l) => $l->lineTotal, $lines));

            return new CourseParsedReceipt(null, null, $total > 0 ? $total : null, $lines);
        }

        // En-tetes inconnus: repli sur le texte libre, analyse comme un ticket scanne.
        $receipt->setEncryptedOcrRawText($this->encryption->encrypt($text));

        return $this->parser->parse($text);
    }

    private function applyParsedReceipt(User $user, CourseReceipt $receipt, CourseParsedReceipt $parsed): void
    {
        // Une date illisible reste vide: la relecture la demandera, elle n'est jamais devinee.
        $receipt->setPurchaseDate($parsed->date !== null ? \DateTime::createFromImmutable($parsed->date) : null);
        $receipt->setTotalAmount($parsed->total ?? $parsed->paidSum());
        $receipt->setDetectedTotal($parsed->total);
        $receipt->setDetectedPayments(array_map(static fn (CourseParsedPayment $payment): array => ['label' => $payment->label, 'amount' => $payment->amount, 'kind' => $payment->kind], $parsed->payments));
        // Une remarque sur la photo tient au fichier: elle reste, en tete, quelle que soit la lecture.
        $receipt->setReadingNotes([...array_filter($receipt->getReadingNotes(), CourseReceiptFilePreparer::isPhotoNote(...)), ...$parsed->warnings]);
        $receipt->setReadingFormat($parsed->format);
        $receipt->setStoreChainGuess($parsed->chain);
        $receipt->setStoreCountryGuess($parsed->country);
        $receipt->setEncryptedStoreNameGuess($this->encryption->encrypt($parsed->storeNameGuess));
        $store = $this->storeMatcher->match($user, $parsed->storeNameGuess);
        $receipt->setStore($store);

        $catalog = $this->productMatcher->buildCatalog($user);
        foreach ($receipt->getLines()->toArray() as $previous) {
            $receipt->removeLine($previous);
        }
        foreach ($parsed->lines as $parsedLine) {
            $price = CoursePriceObservationWriter::ticketPrice($parsedLine->quantity, $parsedLine->unitPrice, $parsedLine->lineTotal, $parsedLine->discount);
            $product = $parsedLine->kind === CourseReceiptLine::KIND_PRODUCT
                // Rapprochement sur, ou le seul « à vérifier » (voir CourseProductMatcher): une simple ressemblance ne
                // preselectionne rien. Le prix de la ligne departage deux articles qui portent le meme libelle (la
                // bouteille et le pack).
                ? $this->productMatcher->match($user, $parsedLine->rawLabel, $catalog, $store, $parsedLine->barcode, $parsed->chain, $price !== null ? (float) $price['unitPrice'] : null, (string) $parsedLine->unit)
                : null;

            $line = (new CourseReceiptLine())
                ->setUser($user)
                ->setEncryptedRawLabel($this->encryption->encrypt($parsedLine->rawLabel) ?? '')
                ->setKind($parsedLine->kind)
                ->setDiscountAmount($parsedLine->discount)
                ->setBarcode($parsedLine->barcode)
                ->setProduct($product)
                // Sans produit reconnu (ou sans categorie sur le produit), une categorie est proposee
                // d'apres les mots du libelle et les tickets deja classes.
                ->setCategory($product?->getCategory() ?? $this->categorySuggester->suggest($user, $parsedLine->rawLabel, $parsedLine->kind))
                ->setQuantity($parsedLine->quantity)
                ->setUnit($parsedLine->unit)
                ->setUnitPrice($parsedLine->unitPrice)
                ->setLineTotal($parsedLine->lineTotal)
                ->setConfidence($parsedLine->confidence);

            $receipt->addLine($line);
        }
    }
}
