<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedPayment;
use App\Model\CourseParsedReceipt;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;

/**
 * Relecture d'un ticket par Claude, en renfort de la lecture locale.
 *
 * Ce qui part: l'image du ticket ou les lignes personnelles sont blanchies (quand il y a une image) et
 * le texte lu, sans ces lignes. Rien d'autre: ni le nom de l'utilisateur, ni ses comptes, ni ses
 * autres tickets. La reponse est une description du ticket (lignes, remises, total, paiements) qui
 * passe ensuite, comme toute lecture, par l'ecran de relecture.
 *
 * Chaque appel est compte (App\Entity\CourseAiUsage): nombre, jetons, cout estime. Les lectures
 * automatiques s'arretent quand le budget Claude du compte est ferme ou epuise (CourseAiBudget).
 */
final class CourseAiReader
{
    private const SYSTEM = <<<'TEXT'
        You read a shop receipt from France or Germany and return what it says as structured data. The result pre-fills a review screen in a household budgeting application: a person compares each line with the paper receipt, corrects it if needed, then the amounts go into their accounts. Accuracy on amounts matters more than anything else, because a wrong digit becomes a wrong expense.

        What you receive:
        - Usually one or more images of the receipt. A long receipt is cut into strips given from top to bottom; consecutive strips overlap by a few lines, so a line can appear at the bottom of one strip and again at the top of the next: count it once. A very long paper receipt is sometimes cut in two pieces and scanned on one sheet, the beginning on the left and the rest on the right: the images then follow the reading order (the first piece, then its continuation, which starts mid-list without a header), and both pieces belong to the same single receipt. If an image still shows two pieces side by side, read the left piece first, then the right one.
        - The text an OCR engine read from the same receipt. It often misreads digits and letters, loses a decimal comma, or mixes columns. When an image is given, the image is the reference and the OCR text is only a help. When no image is given, the text is all there is.
        - White bands on the image, and missing lines in the text, are personal details removed on purpose before sending. Ignore them and do not try to guess what they contained.

        How to fill the fields:
        - label: the item label as printed, without the tax code letter or number at the end of the line.
        - kind: "product" for an item; "deposit" for a container deposit line (consigne, Pfand, Leergut), negative when a deposit is refunded; "adjustment" for a discount or rounding that applies to the whole basket and not to one item.
        - quantity and unit: number of pieces, or the weight or volume when the item is sold by weight or volume (unit "kg", "g", "l" or "ml"). A weight printed inside the label of a packaged item ("250G") is not a quantity: that item is 1 piece.
        - unit_price: the regular price for one unit, before any discount. Null when it cannot be known.
        - line_total: the amount for the line before discount (regular unit price times quantity). For an adjustment line it is negative for a discount.
        - discount: the immediate discount printed for that item (loyalty discount, promotion, "remise", "Rabatt"), as a positive number; 0 when there is none. Do not also list such a discount as its own line.
        - barcode: the EAN printed for the item when the receipt shows one, otherwise null.
        - total_to_pay: the amount due for the basket after discounts, before looking at how it was paid. Null if it is not legible.
        - payments: each means of payment printed with its amount (card, cash net of change given back, voucher, loyalty credit, meal voucher).
        - purchase_date: the date of the sale as YYYY-MM-DD, null if it is not legible. Prefer the timestamp of the sale over the validity dates of an offer.
        - store_name: the shop name and its town as printed ("Lidl Strasbourg"); chain: the brand alone; country: "FR" or "DE".

        Before answering, add up line_total minus discount over all lines and compare with total_to_pay. If they differ, look again at the image for a line you missed, read twice, or misread. If they still differ, return what the receipt shows without forcing the numbers to match, and say in notes which lines you are unsure of. Never invent an item or an amount to make the sum fit. Write notes in French, in one or two short sentences, or leave it empty when everything is clear.
        TEXT;

    private ?CourseAiUsage $lastUsage = null;

    public function __construct(
        private readonly CourseAiClientInterface $client,
        private readonly CourseReceiptRedactor $redactor,
        private readonly CourseReceiptImageMasker $masker,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseAiUsageRepository $usages,
        private readonly CourseAiBudget $budget,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /** Vrai quand un ticket peut etre relu sans le demander: cle posee, reglage actif, budget du compte ouvert. */
    public function canReadAutomatically(User $user): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        $settings = $this->settings->forUser($user);

        return $settings->isAiAutoEnabled() && $this->budget->isOpen($user);
    }

    /**
     * Compteur du mois pour l'ecran des reglages.
     *
     * @return array{calls:int, auto:int, inputTokens:int, outputTokens:int, cost:float, model:string, autoEnabled:bool, configured:bool}
     */
    public function monthSummary(User $user): array
    {
        $settings = $this->settings->forUser($user);

        return $this->usages->monthSummary($user, new \DateTimeImmutable()) + [
            'model' => $settings->getAiModel(),
            'autoEnabled' => $settings->isAiAutoEnabled(),
            'configured' => $this->isConfigured(),
        ];
    }

    /**
     * Demande a Claude de lire le ticket. Le cout maximal de la lecture est d'abord reserve sur le budget du
     * compte (CourseAiBudget): sans budget, rien ne part. L'appel est compte, qu'il reussisse ou non.
     *
     * @param string      $rawText  texte lu localement (lecture optique ou texte du PDF)
     * @param string|null $filePath fichier du ticket, quand il existe encore, pour en tirer l'image masquee
     * @param string|null $focus    consigne ajoutee quand le fichier porte plusieurs tickets (lequel lire)
     *
     * @throws CourseAiException avec un message a montrer a l'utilisateur
     */
    public function read(User $user, ?CourseReceipt $receipt, string $rawText, ?string $filePath, string $mimeType, string $extension, string $trigger, ?string $focus = null): CourseParsedReceipt
    {
        $settings = $this->settings->forUser($user);
        $model = $settings->getAiModel();
        $this->lastUsage = null;

        // Sans budget ouvert, rien ne partira: inutile de preparer l'image (lecture optique de chaque bande).
        $this->budget->assertOpen($user);

        $images = [];
        if ($filePath !== null && is_file($filePath)) {
            try {
                $images = $this->masker->maskedImages($filePath, $mimeType, $extension);
            } catch (\Throwable) {
                // Image impossible a preparer (Tesseract ou Ghostscript absent): le texte nettoye part seul.
                $images = [];
            }
        }
        $cleanText = trim($this->redactor->clean($rawText));
        if ($images === [] && $cleanText === '') {
            throw new CourseAiException('Il n\'y a ni image ni texte de ce ticket à envoyer à Claude.');
        }

        $instruction = ($images !== []
            ? sprintf("The receipt is shown in the %d image%s above, from top to bottom.\n\n", count($images), count($images) > 1 ? 's' : '')
            : "No image of this receipt is available: only the text below.\n\n")
            . ($focus !== null ? $focus . "\n\n" : '')
            . "Text read from the receipt by the OCR engine (personal lines removed):\n<ocr_text>\n" . ($cleanText !== '' ? $cleanText : '(nothing was read)') . "\n</ocr_text>";

        $estimate = CourseAiPricing::ceiling(
            $model,
            CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema()) . $instruction) + count($images) * CourseAiPricing::IMAGE_TOKENS,
            AnthropicReceiptClient::MAX_TOKENS
        );
        $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_READING, $trigger, $estimate, 0, $receipt !== null && $receipt->getId() !== null ? $receipt : null);
        try {
            $response = $this->client->send($model, self::SYSTEM, $instruction, $images, self::schema());
            $usage
                ->setModel($response['model'] !== '' ? $response['model'] : $model)
                ->setInputTokens($response['inputTokens'])
                ->setOutputTokens($response['outputTokens'])
                ->setStatus(CourseAiUsage::STATUS_ERROR)
                ->setEstimatedCost(CourseAiPricing::cost(['model' => $usage->getModel(), 'inputTokens' => $response['inputTokens'], 'outputTokens' => $response['outputTokens']]));

            if ($response['stopReason'] === 'refusal') {
                $usage->setStatus(CourseAiUsage::STATUS_REFUSED);

                throw new CourseAiException('Claude a décliné la lecture de ce ticket.');
            }
            $data = $response['json'] !== null ? json_decode($response['json'], true) : null;
            if (!is_array($data) || $response['stopReason'] === 'max_tokens') {
                throw new CourseAiException('La réponse de Claude est incomplète ou illisible : la lecture locale est gardée.');
            }

            $usage->setStatus(CourseAiUsage::STATUS_OK);
            $this->lastUsage = $usage;

            return $this->toParsedReceipt($data, $usage->getModel());
        } finally {
            // Le cout reel remplace la somme reservee, quelle que soit l'issue.
            $this->budget->settle($usage);
        }
    }

    /** Note que la derniere lecture reussie a remplace la lecture locale. */
    public function markAdopted(): void
    {
        $this->lastUsage?->setAdopted(true);
    }

    public function modelLabel(string $format): ?string
    {
        if (!str_starts_with($format, 'claude:')) {
            return null;
        }
        $model = substr($format, 7);

        return CourseSettings::AI_MODELS[$model] ?? $model;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function toParsedReceipt(array $data, string $model): CourseParsedReceipt
    {
        $lines = [];
        foreach (is_array($data['lines'] ?? null) ? $data['lines'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            // Les points de suspension d'un libelle tronque par la caisse ("AUCHAN COEUR A COE..") tombent,
            // comme dans la lecture locale: le meme article garde ainsi le meme libelle.
            $label = rtrim(trim((string) ($row['label'] ?? '')), " .\u{2026}");
            $total = round((float) ($row['line_total'] ?? 0), 2);
            if ($label === '') {
                continue;
            }
            $kind = in_array($row['kind'] ?? null, CourseReceiptLine::KINDS, true) ? (string) $row['kind'] : CourseReceiptLine::KIND_PRODUCT;
            $quantity = (float) ($row['quantity'] ?? 1);
            $quantity = $quantity > 0 ? $quantity : 1.0;
            $unit = in_array($row['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $row['unit'] : CourseProduct::UNIT_PIECE;
            $unitPrice = is_numeric($row['unit_price'] ?? null) ? (float) $row['unit_price'] : null;
            $discount = $kind === CourseReceiptLine::KIND_PRODUCT ? max(0.0, round((float) ($row['discount'] ?? 0), 2)) : 0.0;
            $barcode = preg_replace('/\D/', '', (string) ($row['barcode'] ?? '')) ?? '';
            $coherent = $unitPrice !== null && abs(round($quantity * $unitPrice, 2) - $total) < 0.02;

            $lines[] = new CourseParsedLine(
                $label,
                $quantity,
                $unit,
                $kind === CourseReceiptLine::KIND_PRODUCT ? ($unitPrice ?? round($total / $quantity, 4)) : null,
                $total,
                // Seules les lignes dont quantite x prix ne redonne pas le montant sont marquees a verifier;
                // l'ecran rappelle de toute facon que la lecture vient de Claude.
                $kind !== CourseReceiptLine::KIND_PRODUCT || $coherent ? CourseReceiptLine::CONFIDENCE_HIGH : CourseReceiptLine::CONFIDENCE_LOW,
                min($discount, max(0.0, $total)),
                $kind,
                strlen($barcode) >= 8 && strlen($barcode) <= 14 ? $barcode : null,
            );
        }

        $payments = [];
        foreach (is_array($data['payments'] ?? null) ? $data['payments'] : [] as $row) {
            if (is_array($row) && (float) ($row['amount'] ?? 0) > 0) {
                $kind = in_array($row['kind'] ?? null, CourseParsedPayment::KINDS, true) ? (string) $row['kind'] : CourseParsedPayment::KIND_OTHER;
                $payments[] = new CourseParsedPayment(trim((string) ($row['label'] ?? '')), round((float) $row['amount'], 2), $kind);
            }
        }

        $date = null;
        if (is_string($data['purchase_date'] ?? null)) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $data['purchase_date']);
            // Une date qui n'existe pas (30 fevrier) n'est pas decalee en silence au mois suivant: elle est refusee.
            $date = $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $data['purchase_date'] && $parsed <= new \DateTimeImmutable('+1 day') && $parsed->format('Y') >= '2000' ? $parsed : null;
        }
        $country = is_string($data['country'] ?? null) && preg_match('/^[A-Za-z]{2}$/', $data['country']) === 1 ? strtoupper($data['country']) : null;
        $notes = trim((string) ($data['notes'] ?? ''));

        return new CourseParsedReceipt(
            is_string($data['store_name'] ?? null) && trim($data['store_name']) !== '' ? trim($data['store_name']) : null,
            $date,
            is_numeric($data['total_to_pay'] ?? null) ? round((float) $data['total_to_pay'], 2) : null,
            $lines,
            $payments,
            is_string($data['chain'] ?? null) && trim($data['chain']) !== '' ? trim($data['chain']) : null,
            $country,
            'claude:' . $model,
            $notes !== '' ? ['Remarque de Claude : ' . $notes] : [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $nullable = static fn (string $type): array => ['anyOf' => [['type' => $type], ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['store_name', 'chain', 'country', 'purchase_date', 'total_to_pay', 'lines', 'payments', 'notes'],
            'properties' => [
                'store_name' => $nullable('string'),
                'chain' => $nullable('string'),
                'country' => $nullable('string'),
                'purchase_date' => $nullable('string'),
                'total_to_pay' => $nullable('number'),
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['label', 'kind', 'quantity', 'unit', 'unit_price', 'line_total', 'discount', 'barcode'],
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'kind' => ['type' => 'string', 'enum' => CourseReceiptLine::KINDS],
                            'quantity' => ['type' => 'number'],
                            'unit' => ['type' => 'string', 'enum' => CourseProduct::UNITS],
                            'unit_price' => $nullable('number'),
                            'line_total' => ['type' => 'number'],
                            'discount' => ['type' => 'number'],
                            'barcode' => $nullable('string'),
                        ],
                    ],
                ],
                'payments' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['label', 'kind', 'amount'],
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'kind' => ['type' => 'string', 'enum' => CourseParsedPayment::KINDS],
                            'amount' => ['type' => 'number'],
                        ],
                    ],
                ],
                'notes' => ['type' => 'string'],
            ],
        ];
    }
}
