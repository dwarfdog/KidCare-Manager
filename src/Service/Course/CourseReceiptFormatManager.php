<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptFormat;
use App\Entity\User;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedPayment;
use App\Repository\CourseReceiptFormatRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Reader\ConfigurableReader;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Formats de ticket propres au compte: lecteurs a passer au parseur, apercu d'un reglage sur le texte d'un ticket,
 * enregistrement et suppression.
 */
final class CourseReceiptFormatManager
{
    public function __construct(
        private readonly CourseReceiptFormatRepository $formats,
        private readonly CourseReceiptParser $parser,
        private readonly BankEncryptionService $encryption,
        private readonly CourseAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return ConfigurableReader[] lecteurs des formats de l'utilisateur */
    public function readersFor(User $user): array
    {
        return array_map(fn (CourseReceiptFormat $format): ConfigurableReader => $this->reader($format), $this->formats->findActiveForUser($user));
    }

    public function reader(CourseReceiptFormat $format): ConfigurableReader
    {
        return new ConfigurableReader($format->getPublicId(), $format->getName(), $format->getDetectText(), $format->getCountry(), $format->getConfig());
    }

    /** Format de l'utilisateur qui a lu ce ticket, s'il y en a un. */
    public function formatOf(User $user, CourseReceipt $receipt): ?CourseReceiptFormat
    {
        $reading = (string) $receipt->getReadingFormat();

        return str_starts_with($reading, 'custom:') ? $this->formats->findOneForUserByPublicId($user, substr($reading, 7)) : null;
    }

    public function rawText(CourseReceipt $receipt): string
    {
        return $receipt->getEncryptedOcrRawText() !== null ? $this->encryption->decrypt($receipt->getEncryptedOcrRawText()) : '';
    }

    /**
     * Lit le texte d'un ticket avec un reglage en cours de saisie, sans rien enregistrer.
     *
     * @param array<string, mixed> $input champs du formulaire de reglage
     * @return array<string, mixed>
     */
    public function preview(string $rawText, array $input): array
    {
        $lines = $this->parser->lines($rawText);
        $detect = trim(RequestText::of($input['detectText'] ?? null));
        $reader = new ConfigurableReader('apercu', trim(RequestText::of($input['name'] ?? null)) ?: 'Format', $detect, RequestText::of($input['country'] ?? null, 'FR'), $this->configFrom($input));
        $recognised = $detect !== '' && $reader->supports($lines, $rawText);
        $parsed = $reader->read($lines);

        return [
            'recognised' => $recognised,
            'store' => $parsed->storeNameGuess,
            'date' => $parsed->date?->format('d/m/Y'),
            'total' => $parsed->total,
            'sum' => $parsed->paidSum(),
            'balanced' => $parsed->balanced(),
            'lines' => array_map(static fn (CourseParsedLine $line): array => [
                'label' => $line->rawLabel,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unitPrice' => $line->unitPrice,
                'total' => $line->lineTotal,
                'discount' => $line->discount,
                'barcode' => $line->barcode,
            ], $parsed->lines),
            'payments' => array_map(static fn (CourseParsedPayment $payment): array => ['label' => $payment->label, 'amount' => $payment->amount], $parsed->payments),
            'unread' => $reader->unreadLines(),
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function save(User $user, ?CourseReceiptFormat $format, array $input): CourseReceiptFormat
    {
        $name = trim(RequestText::of($input['name'] ?? null));
        $detect = trim(RequestText::of($input['detectText'] ?? null));
        if ($name === '') {
            throw new \InvalidArgumentException('Donnez un nom au format (en général, celui de l\'enseigne).');
        }
        if (mb_strlen($detect) < 3) {
            throw new \InvalidArgumentException('Indiquez un texte d\'au moins 3 caractères présent sur tous les tickets de cette enseigne : c\'est à lui que le format est reconnu.');
        }
        $config = $this->configFrom($input);
        if (!in_array(ConfigurableReader::COLUMN_TOTAL, [...$config['before'], ...$config['after']], true)) {
            throw new \InvalidArgumentException('Une ligne d\'article doit avoir une colonne « Montant de la ligne ».');
        }

        $isNew = $format === null;
        $format ??= (new CourseReceiptFormat())->setUser($user);
        $format->setName($name)->setDetectText($detect)->setCountry(RequestText::of($input['country'] ?? null, 'FR'))->setConfig($config);
        if ($isNew) {
            $this->entityManager->persist($format);
        }
        $this->auditLogger->record($user, $isNew ? 'courses.format.create' : 'courses.format.update', 'course_receipt_format', $format->getPublicId());

        return $format;
    }

    public function delete(User $user, CourseReceiptFormat $format): void
    {
        $format->archive();
        $this->auditLogger->record($user, 'courses.format.delete', 'course_receipt_format', $format->getPublicId());
    }

    /**
     * @param array<string, mixed> $input
     * @return array{start:string, end:string, totalWord:string, label:string, wrap:bool, before:list<string>, after:list<string>, detail:string}
     */
    private function configFrom(array $input): array
    {
        return ConfigurableReader::normalize([
            'start' => RequestText::of($input['start'] ?? null),
            'end' => RequestText::of($input['end'] ?? null),
            'totalWord' => RequestText::of($input['totalWord'] ?? null),
            'label' => RequestText::of($input['label'] ?? null, ConfigurableReader::LABEL_SAME),
            'wrap' => !empty($input['wrap']),
            'before' => array_values(array_filter(RequestText::all($input['before'] ?? []), static fn ($value): bool => $value !== '')),
            'after' => array_values(array_filter(RequestText::all($input['after'] ?? []), static fn ($value): bool => $value !== '')),
            'detail' => RequestText::of($input['detail'] ?? null, ConfigurableReader::DETAIL_NONE),
        ]);
    }
}
