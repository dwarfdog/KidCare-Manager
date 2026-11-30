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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Orchestre l'import d'un ticket : extraction du texte/des lignes (App\Service\Course\CourseReceiptExtractorResolver,
 * App\Service\Course\CourseStructuredRowReader), analyse heuristique (App\Service\Course\CourseReceiptParser),
 * auto-association produit/magasin, puis creation d'un brouillon App\Entity\CourseReceipt en statut
 * "pending_review". Le ticket passe ensuite par l'ecran de relecture
 * (App\Service\Course\CourseReceiptReviewService::confirm()), sauf s'il est "sûr" et que la confirmation
 * sans relecture est active (App\Service\Course\CourseReceiptAutoConfirmer).
 *
 * Un fichier porte presque toujours un seul ticket. Quand il en porte plusieurs (bande Auchan Drive de
 * deux commandes), un ticket est cree par bloc: le premier est celui de l'import, les suivants sont
 * rendus par siblings().
 */
final class CourseReceiptImportService
{
    private const CSV_EXTENSIONS = ['csv'];
    private const XLSX_EXTENSIONS = ['xlsx', 'xls'];

    /** @var list<CourseReceipt> autres tickets lus dans le meme fichier par la derniere lecture */
    private array $siblings = [];

    /** @var array<string, array{confirmed: bool, reason: string}> issue de la confirmation sans relecture, par ticket */
    private array $outcomes = [];

    public function __construct(
        private readonly CourseReceiptExtractorResolver $extractorResolver,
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
    ) {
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
     * @param bool|null $confirmSure confirmer sans relecture un ticket sûr; null: selon le reglage de l'utilisateur
     * @param bool $defer vrai: un fichier qui demande une lecture optique (image, PDF scanne) est seulement
     *                    enregistre, en statut "processing"; il est lu ensuite a part par readPending()
     *                    (commande app:courses:read), pour ne pas faire attendre la page
     *
     * @throws \RuntimeException|\InvalidArgumentException quand le fichier ne peut pas etre pris (format, photo HEIC sans outil de conversion)
     */
    public function import(User $user, UploadedFile $file, ?BankAccount $account, ?CourseImportProfile $profile = null, bool $defer = false, ?bool $confirmSure = null): CourseReceipt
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

        try {
            $receipt = (new CourseReceipt())
                ->setUser($user)
                ->setAccount($account)
                ->setPurchaseDate(null)
                ->setSourceFormat($this->extractorResolver->sourceFormatFor($mimeType, $extension))
                ->setStatus(CourseReceipt::STATUS_PROCESSING);
            $this->entityManager->persist($receipt);
            $attachment = $this->attachmentManager->attach($user, $receipt, $file, $path, $mimeType);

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

    /**
     * Lit un ticket enregistre en attente de lecture (statut "processing"), a partir de son fichier.
     */
    public function readPending(CourseReceipt $receipt): void
    {
        $user = $receipt->getUser();
        $attachment = $this->attachments->findActiveForReceipt($receipt)[0] ?? null;
        $this->siblings = [];
        $this->outcomes = [];
        if ($user === null || $receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING) {
            return;
        }
        if ($attachment === null) {
            $receipt->setStatus(CourseReceipt::STATUS_FAILED)->setProcessingErrors(['Le fichier de ce ticket est introuvable.']);

            return;
        }

        $path = $this->attachmentManager->temporaryCopy($attachment);
        try {
            $this->read($user, $receipt, $path, $attachment->getMimeType(), $this->attachmentManager->extension($attachment), null);
            $this->finish($user, $receipt, $attachment, null);
        } finally {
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
        $path = $attachment !== null ? $this->attachmentManager->temporaryCopy($attachment) : null;
        try {
            $this->rereadWithAi($user, $receipt, $path, $attachment?->getMimeType() ?? '', $attachment !== null ? $this->attachmentManager->extension($attachment) : '');
        } finally {
            if ($path !== null) {
                @unlink($path);
            }
        }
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
                        ->setEncryptedOcrRawText($receipt->getEncryptedOcrRawText());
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
            $receipt->setStatus(CourseReceipt::STATUS_FAILED);
            $receipt->setProcessingErrors([$e->getMessage()]);
        }
    }

    /**
     * Fin d'une lecture: le fichier est allege, copie sur les autres tickets du meme fichier, puis les
     * tickets sûrs sont confirmes sans relecture si c'est demande.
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
        if (!($confirmSure ?? $this->settings->forUser($user)->isAutoConfirmSure())) {
            return;
        }

        // Les tickets doivent exister en base avant de chercher leurs operations.
        $this->entityManager->flush();
        foreach ([$receipt, ...$this->siblings] as $candidate) {
            if (!$candidate->isPendingReview()) {
                continue;
            }
            $this->outcomes[$candidate->getPublicId()] = $this->autoConfirmer->attemptAndNote($user, $candidate);
            $this->entityManager->flush();
        }
    }

    /**
     * Relit un ticket non confirme a partir du texte deja extrait (apres le reglage d'un format par
     * exemple) et remplace ses lignes. Renvoie faux quand le ticket n'a pas de texte a relire.
     */
    public function reread(User $user, CourseReceipt $receipt): bool
    {
        $rawText = $this->formatManager->rawText($receipt);
        if ($receipt->isConfirmed() || trim($rawText) === '') {
            return false;
        }
        $parts = $this->parser->parseAll($rawText, $this->formatManager->readersFor($user));
        // Un ticket lu dans un fichier qui en porte plusieurs ne relit que son bloc.
        $this->applyParsedReceipt($user, $receipt, $parts[($receipt->getFilePart() ?? 1) - 1] ?? $parts[0]);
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
            return [$this->extractStructured($receipt, $filePath, $extension, $profile)];
        }

        $extractor = $this->extractorResolver->resolve($mimeType, $extension);
        if ($extractor === null) {
            throw new \RuntimeException(sprintf("Format de fichier non reconnu (%s). Formats acceptés : photo, PDF, TXT, DOCX, CSV, XLSX.", $extension !== '' ? '.' . $extension : $mimeType));
        }

        $rawText = $extractor->extract($filePath);
        $parts = $this->parser->parseAll($rawText, $custom);

        // La premiere lecture ne tombe pas juste avec le total: on essaie les autres lectures du meme
        // fichier (ticket coupe en deux morceaux, image adoucie) et on garde celle qui explique le mieux le total.
        if ($this->quality($parts) < 2.0 && $extractor instanceof CourseAlternativeTextExtractorInterface) {
            foreach ($extractor->alternatives($filePath) as $alternative) {
                if (trim($alternative) === '') {
                    continue;
                }
                $candidate = $this->parser->parseAll($alternative, $custom);
                if ($this->quality($candidate) > $this->quality($parts) || trim($rawText) === '') {
                    $parts = $candidate;
                    $rawText = $alternative;
                }
                if ($this->quality($parts) >= 2.0) {
                    break;
                }
            }
        }
        if (trim($rawText) === '') {
            throw new \RuntimeException("Aucun texte n'a pu être extrait de ce fichier. Vérifiez la qualité de la photo ou du scan, ou complétez le ticket à la main.");
        }

        $receipt->setEncryptedOcrRawText($this->encryption->encrypt($rawText));
        foreach ($parts as $index => $part) {
            $parts[$index] = $this->withAiReading($receipt, $part, $rawText, $filePath, $mimeType, $extension, CourseAiUsage::TRIGGER_AUTO, $this->focus($index + 1, count($parts), $part));
        }

        return $parts;
    }

    /**
     * Note d'une lecture de fichier: celle de son ticket le moins bien lu (2 quand tous tombent juste).
     *
     * @param CourseParsedReceipt[] $parts
     */
    private function quality(array $parts): float
    {
        return $parts === [] ? 0.0 : min(array_map(static fn (CourseParsedReceipt $part): float => $part->quality(), $parts));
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
     * Relecture par Claude d'un ticket deja importe, a la demande. Remplace les lignes du ticket par
     * la lecture de Claude et renvoie les remarques a montrer.
     *
     * @throws CourseAiException
     */
    public function rereadWithAi(User $user, CourseReceipt $receipt, ?string $filePath, string $mimeType, string $extension): void
    {
        if ($receipt->isConfirmed()) {
            throw new CourseAiException('Ce ticket est déjà confirmé : corrigez-le à la main.');
        }
        $rawText = $this->formatManager->rawText($receipt);
        $focus = $receipt->getFilePart() !== null ? $this->focus($receipt->getFilePart(), max(2, count($this->parser->parseAll($rawText, $this->formatManager->readersFor($user)))), null) : null;
        $parsed = $this->aiReader->read($user, $receipt, $rawText, $filePath, $mimeType, $extension, CourseAiUsage::TRIGGER_MANUAL, $focus);
        if ($parsed->lines === []) {
            throw new CourseAiException('Claude n\'a trouvé aucune ligne sur ce ticket : la lecture affichée est gardée.');
        }
        $this->aiReader->markAdopted();
        $this->applyParsedReceipt($user, $receipt, $parsed);
        $receipt->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
    }

    /**
     * Quand la lecture locale ne tombe pas juste avec le total et que la lecture automatique par Claude
     * est permise (cle, reglage, plafond du mois), demande une relecture a Claude et garde la meilleure
     * des deux. Un echec de Claude ne bloque rien: la lecture locale reste, avec une remarque.
     */
    private function withAiReading(CourseReceipt $receipt, CourseParsedReceipt $local, string $rawText, string $filePath, string $mimeType, string $extension, string $trigger, ?string $focus = null): CourseParsedReceipt
    {
        $user = $receipt->getUser();
        if ($local->balanced() || $user === null || !$this->aiReader->canReadAutomatically($user)) {
            return $local;
        }

        try {
            $ai = $this->aiReader->read($user, $receipt, $rawText, $filePath, $mimeType, $extension, $trigger, $focus);
        } catch (CourseAiException $exception) {
            return $this->withWarning($local, 'La relecture par Claude n\'a pas abouti (' . rtrim($exception->getMessage(), '.') . ') : la lecture locale est affichée.');
        }
        if ($ai->quality() > $local->quality()) {
            $this->aiReader->markAdopted();

            return $this->withWarning($ai, sprintf(
                'Lecture par %s : la lecture locale ne tombait pas juste avec le total, celle-ci en est plus proche%s.',
                $this->aiReader->modelLabel($ai->format) ?? 'Claude',
                $ai->balanced() ? ' (elle tombe juste)' : '',
            ));
        }

        return $this->withWarning($local, 'Claude a aussi relu ce ticket, sans faire mieux que la lecture locale, qui est affichée.');
    }

    private function withWarning(CourseParsedReceipt $receipt, string $warning): CourseParsedReceipt
    {
        return new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $receipt->total, $receipt->lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, [...$receipt->warnings, $warning]);
    }

    private function extractStructured(CourseReceipt $receipt, string $filePath, string $extension, ?CourseImportProfile $profile): CourseParsedReceipt
    {
        if (in_array($extension, self::CSV_EXTENSIONS, true)) {
            $inspection = $this->structuredRowReader->inspectCsv((string) file_get_contents($filePath));
        } else {
            $inspection = $this->structuredRowReader->inspectXlsx($filePath);
        }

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

        // En-tetes inconnus: on retombe sur le texte libre, analyse comme un ticket scanne.
        $plainText = $this->structuredRowReader->rowsToPlainText($inspection['headers'], $inspection['rows']);
        $receipt->setEncryptedOcrRawText($this->encryption->encrypt($plainText));

        return $this->parser->parse($plainText);
    }

    private function applyParsedReceipt(User $user, CourseReceipt $receipt, CourseParsedReceipt $parsed): void
    {
        // Une date illisible reste vide: la relecture la demandera, elle n'est jamais devinee.
        $receipt->setPurchaseDate($parsed->date !== null ? \DateTime::createFromImmutable($parsed->date) : null);
        $receipt->setTotalAmount($parsed->total ?? $parsed->paidSum());
        $receipt->setDetectedTotal($parsed->total);
        $receipt->setDetectedPayments(array_map(static fn (CourseParsedPayment $payment): array => ['label' => $payment->label, 'amount' => $payment->amount, 'kind' => $payment->kind], $parsed->payments));
        $receipt->setReadingNotes($parsed->warnings);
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
            $product = $parsedLine->kind === CourseReceiptLine::KIND_PRODUCT
                ? $this->productMatcher->match($user, $parsedLine->rawLabel, $catalog, $store, $parsedLine->barcode)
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
