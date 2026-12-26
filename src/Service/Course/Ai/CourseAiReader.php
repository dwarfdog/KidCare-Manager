<?php

namespace App\Service\Course\Ai;

use App\Service\Course\CourseDates;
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
use App\Service\Course\CourseDepositRule;
use App\Service\Course\CourseTimeLimit;

/**
 * Relecture d'un ticket par Claude, en renfort de la lecture locale.
 *
 * Ce qui part: l'image du ticket ou les lignes personnelles sont blanchies (quand il y a une image) et
 * le texte lu, sans ces lignes. Une partie d'image ecartee par CourseReceiptImageMasker ne part pas en texte non plus.
 * Quand aucune image ne part, la raison decide: une image illisible, trop grande, incomplete ou d'un format inconnu laisse
 * partir le texte; une image bien lue sans les mots d'un ticket ne laisse rien partir. Un texte qu'aucune image lisible
 * n'accompagne (PDF qui porte son texte, TXT, DOCX, tableur, image non ouverte) est juge sur ces memes mots. Rien d'autre: ni le nom de l'utilisateur, ni ses comptes, ni ses
 * autres tickets. La reponse est une description du ticket (lignes, remises, total, paiements) qui
 * passe ensuite, comme toute lecture, par l'ecran de relecture.
 *
 * Un long ticket est lu en plusieurs demandes, une par partie (CourseReceiptParts), et les lignes sont remises bout a
 * bout dans l'ordre. Une partie qui n'a pas pu etre lue ne perd pas les autres: une remarque dit ses lignes manquantes, et
 * CourseReceiptAssembler y remet celles de la lecture precedente.
 *
 * Chaque appel est compte (App\Entity\CourseAiUsage): nombre, jetons, cout estime. Les lectures
 * automatiques s'arretent quand le budget Claude du compte est ferme ou epuise (CourseAiBudget).
 */
final class CourseAiReader
{
    /**
     * Remarques posees sur la lecture quand le masquage n'a pas pu etre fait: l'image, ou une partie, n'est pas partie.
     */
    public const IMAGE_NOT_SENT = self::NOT_SENT . self::REASONS[CourseReceiptImageMasker::REASON_ILLEGIBLE] . self::TEXT_ONLY;
    public const IMAGE_PARTLY_SENT = self::PARTLY_SENT . self::REASONS[CourseReceiptImageMasker::REASON_ILLEGIBLE] . self::TEXT_LEFT_OUT;
    /** Une image bien lue ou il manque les mots d'un ticket: ni elle ni son texte ne partent. */
    public const NOT_A_RECEIPT = self::NOTHING_SENT . ' : ce document ne ressemble pas à un ticket de caisse. L' . self::WORDS_MISSING . '. Si c\'est bien un ticket, corrigez ici ce que le serveur a lu, ou reprenez une photo nette et entière.';
    /** Debut de cette remarque, commun a tous ses textes: une remarque enregistree garde le sien. */
    private const NOTHING_SENT = 'Rien n\'a été envoyé à Claude, ni image ni texte';
    /** Une partie bien lue ou il manque les mots d'un ticket, quand les lignes lues par le serveur restent affichees. */
    public const PART_NOT_A_RECEIPT = 'Une partie de ce document ne ressemble pas à un ticket de caisse : les lignes lues par le serveur ne partent dans aucune autre demande à Claude.';
    /** Une page de texte ecartee, dans un document dont le reste part. */
    private const PAGE_LEFT_OUT = self::PAGE_PARTLY_SENT . 'l' . self::WORDS_MISSING . '.';
    private const PAGE_PARTLY_SENT = 'Une partie de ce document n\'a pas été envoyée à Claude : ';
    private const WORDS_MISSING = self::NOT_RECOGNISED . ' au moins 4 mots différents propres à un ticket (total, TVA, caisse…)';
    /** Commun a tous les textes de cette raison, et a eux seuls. */
    private const NOT_RECOGNISED = 'e serveur n\'y a pas reconnu';
    private const NOT_SENT = 'L\'image de ce ticket n\'a pas été envoyée à Claude : ';
    private const PARTLY_SENT = 'Une partie de l\'image de ce ticket n\'a pas été envoyée à Claude : ';
    private const TEXT_ONLY = '. Seul le texte lu par l\'application a été envoyé.';
    /** Une partie ecartee ne part ni en image ni en texte. */
    private const TEXT_LEFT_OUT = '. Le texte lu sur cette partie n\'a pas été envoyé non plus.';
    private const REASONS = [
        CourseReceiptImageMasker::REASON_ILLEGIBLE => 'elle n\'est pas assez lisible pour que ses lignes personnelles soient masquées',
        CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS => 'l' . self::WORDS_MISSING,
        CourseReceiptImageMasker::REASON_FORMAT => 'le serveur ne sait pas ouvrir ce format d\'image',
        CourseReceiptImageMasker::REASON_TOO_LARGE => 'elle est trop grande pour que le serveur y masque les lignes personnelles',
        CourseReceiptImageMasker::REASON_INCOMPLETE => 'son fichier est incomplet ou abîmé',
        CourseReceiptImageMasker::REASON_TOO_LONG => 'ce ticket est trop long, seul son début a été envoyé en image',
        CourseReceiptImageMasker::REASON_UNPREPARED => 'le serveur n\'a pas pu la préparer',
    ];
    /** Ce que l'utilisateur peut faire, quand ni image ni texte ne peuvent partir. */
    private const ADVICE = [
        CourseReceiptImageMasker::REASON_ILLEGIBLE => 'Reprenez la photo, bien droite et nette.',
        CourseReceiptImageMasker::REASON_FORMAT => 'Envoyez une photo en JPEG ou en PNG, ou un PDF.',
        CourseReceiptImageMasker::REASON_TOO_LARGE => 'Reprenez la photo dans une taille plus petite.',
        CourseReceiptImageMasker::REASON_INCOMPLETE => 'Reprenez la photo ou envoyez de nouveau le fichier.',
    ];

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

    /** Remarque sur une partie du ticket que Claude n'a pas lue. */
    public const PART_NOT_READ = 'Lecture par Claude incomplète : ';
    /** Echecs d'envoi de suite apres lesquels les parties restantes ne sont plus demandees. */
    private const SEND_FAILURES_MAX = 2;
    /** Temps laisse a une demande, en secondes: un peu plus que le delai du client. */
    private const PART_SECONDS = 330;

    /** @var list<CourseAiUsage> demandes abouties de la derniere lecture */
    private array $lastUsages = [];
    /** @var list<array{text: string, lines: list<CourseParsedLine>|null, why: string|null}> parties demandees a la derniere lecture */
    private array $lastParts = [];

    /** Texte des seules parties envoyees, quand une partie du document a ete ecartee; null sinon. */
    private ?string $keptText = null;
    private bool $partRefused = false;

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

    /** Vrai quand un ticket peut etre relu automatiquement: cle posee, reglage actif, budget du compte ouvert. */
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
     * compte (CourseAiBudget): sans budget, rien ne part. L'appel est compte, qu'il reussisse ou non. Un long ticket
     * est lu en plusieurs demandes, chacune reservee et comptee a son tour (readParts()).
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
        $this->lastUsages = [];
        $this->lastParts = [];
        $this->partRefused = false;
        $this->keptText = null;

        // Sans budget ouvert, rien ne partira: inutile de preparer l'image (lecture optique de chaque bande).
        $this->budget->assertOpen($user);

        $images = [];
        $notes = [];
        $reasons = [];
        $keptText = null;
        $parts = [];
        if ($filePath !== null && is_file($filePath)) {
            try {
                $masked = $focus === null ? $this->masker->maskedParts($filePath, $mimeType, $extension) : $this->masker->maskedImages($filePath, $mimeType, $extension);
                ['images' => $images, 'reasons' => $reasons, 'text' => $keptText] = $masked;
                $parts = $masked['parts'] ?? [];
            } catch (\Throwable) {
                // Image impossible a preparer (Tesseract ou Ghostscript absent): le texte nettoye part seul.
                $images = [];
                $reasons = [CourseReceiptImageMasker::REASON_UNPREPARED];
            }
            if (!self::isReceipt($images !== [], $keptText, $reasons, $rawText)) {
                throw new CourseAiException(self::NOT_A_RECEIPT);
            }
            $this->partRefused = in_array(CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS, $reasons, true);
            $this->keptText = $this->partRefused ? $keptText : null;
            if ($reasons !== []) {
                $notes[] = $images === [] && $keptText !== null ? self::PAGE_LEFT_OUT : ($images === [] ? self::NOT_SENT . self::reasonText($reasons) . self::TEXT_ONLY : self::PARTLY_SENT . self::reasonText($reasons) . ($keptText !== null ? self::TEXT_LEFT_OUT : '.'));
            }
        } elseif (!self::isReceipt(false, null, [], $rawText)) {
            throw new CourseAiException(self::NOT_A_RECEIPT);
        }
        // Une page ou un morceau ecarte: seul le texte des parties envoyees en image part.
        $cleanText = trim($this->redactor->clean($keptText ?? $rawText));
        if ($images === [] && $cleanText === '' && $notes !== []) {
            throw new CourseAiException(trim('Rien n\'a été envoyé à Claude. L\'image de ce ticket n\'est pas partie : ' . self::reasonText($reasons) . ', et aucun texte n\'y a été lu. ' . (self::ADVICE[$reasons[0] ?? ''] ?? '')));
        }
        if ($images === [] && $cleanText === '') {
            throw new CourseAiException('Il n\'y a ni image ni texte de ce ticket à envoyer à Claude.');
        }

        // Plusieurs tickets dans le meme fichier: une partie ne dirait pas duquel elle vient, rien n'est coupe.
        if ($images === [] && $focus === null) {
            $lines = CourseReceiptParts::lines($cleanText);
            $starts = CourseReceiptParts::split($lines);
            foreach (count($starts) > 1 ? $starts : [] as $rank => $start) {
                $parts[] = ['images' => [], 'text' => implode("\n", array_slice($lines, $start, isset($starts[$rank + 1]) ? $starts[$rank + 1] - $start : null))];
            }
        }
        if ($parts === []) {
            [$data, $usage] = $this->ask($user, $receipt, $model, self::instruction($images, $cleanText, $focus), $images, $trigger, $focus !== null);
            $this->lastUsages = [$usage];

            // Une consigne que Claude a prise pour un article en redevient une, comme dans la lecture locale.
            return CourseDepositRule::mark($this->toParsedReceipt($data, $usage->getModel(), $notes));
        }

        return $this->readParts($user, $receipt, $model, $parts, $trigger, $notes);
    }

    /**
     * Juge un document sans rien demander a Claude: la remarque qui retient ses lignes (CourseWithheldLines), ou null
     * quand le document est un ticket.
     */
    public function judge(string $rawText, string $filePath, string $mimeType, string $extension): ?string
    {
        try {
            ['images' => $images, 'reasons' => $reasons, 'text' => $keptText] = $this->masker->maskedImages($filePath, $mimeType, $extension);
        } catch (\Throwable) {
            [$images, $reasons, $keptText] = [[], [CourseReceiptImageMasker::REASON_UNPREPARED], null];
        }
        // Une image illisible ne dit rien du document: son texte seul le juge.
        if (!self::isReceipt($images !== [], $keptText, array_values(array_diff($reasons, [CourseReceiptImageMasker::REASON_ILLEGIBLE])), $rawText)) {
            return self::NOT_A_RECEIPT;
        }

        return in_array(CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS, $reasons, true) ? self::PART_NOT_A_RECEIPT : null;
    }

    /**
     * Vrai quand le document peut partir. Une image gardee ou une page de texte gardee a deja ete jugee; une image
     * illisible laisse partir son texte; dans les autres cas, le texte doit porter les mots d'un ticket. Un texte vide n'est
     * pas juge: il n'a rien a envoyer.
     *
     * @param list<string> $reasons raisons donnees par CourseReceiptImageMasker
     */
    private static function isReceipt(bool $hasImages, ?string $keptText, array $reasons, string $rawText): bool
    {
        if ($hasImages || $keptText !== null) {
            return true;
        }
        if (in_array(CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS, $reasons, true)) {
            return false;
        }

        return in_array(CourseReceiptImageMasker::REASON_ILLEGIBLE, $reasons, true) || trim($rawText) === '' || CourseReceiptImageMasker::isReceiptText($rawText);
    }

    /**
     * Une demande par partie, dans l'ordre. Les lignes sont mises bout a bout; le magasin et la date viennent de la
     * premiere partie qui les porte, le total et les paiements de la derniere.
     *
     * Une reponse refusee ou inutilisable n'arrete pas la suite. Un budget insuffisant l'arrete, comme des echecs d'envoi
     * repetes. Les parties lues sont gardees.
     *
     * @param non-empty-list<array{images: list<array{mediaType:string, data:string}>, text: string}> $parts
     * @param list<string> $notes
     *
     * @throws CourseAiException quand aucune partie n'a pu etre lue
     */
    private function readParts(User $user, ?CourseReceipt $receipt, string $model, array $parts, string $trigger, array $notes): CourseParsedReceipt
    {
        $count = count($parts);
        /** @var array<int, CourseParsedReceipt> $read */
        $read = [];
        /** @var array<int, CourseAiException> $failures */
        $failures = [];
        $unsent = 0;
        foreach ($parts as $index => $part) {
            // Le temps permis a la page repart a chaque demande.
            CourseTimeLimit::allow(self::PART_SECONDS);
            try {
                [$data, $usage] = $this->ask($user, $receipt, $model, self::instruction($part['images'], $part['text'], self::partOf($index + 1, $count)), $part['images'], $trigger, false, true, $sent);
                $this->lastUsages[] = $usage;
                $read[$index] = $this->toParsedReceipt($data, $usage->getModel(), []);
                $unsent = 0;
            } catch (CourseAiException $exception) {
                $failures[$index] = $exception;
                $unsent = $sent ? 0 : $unsent + 1;
                if ($exception instanceof CourseAiBudgetException || $unsent >= self::SEND_FAILURES_MAX) {
                    // Les parties suivantes ne sont pas demandees, pour la meme raison.
                    for ($next = $index + 1; $next < $count; ++$next) {
                        $failures[$next] = $exception;
                    }
                    break;
                }
            }
        }
        if ($read === []) {
            throw $failures[array_key_first($failures)];
        }

        $this->lastParts = array_map(static fn (int $index): array => ['text' => $parts[$index]['text'], 'lines' => isset($read[$index]) ? array_values($read[$index]->lines) : null, 'why' => isset($failures[$index]) ? $failures[$index]->getMessage() : null], array_keys($parts));

        $store = $chain = $country = $date = $total = null;
        $lines = $payments = [];
        foreach ($read as $index => $one) {
            $store ??= $one->storeNameGuess;
            $chain ??= $one->chain;
            $country ??= $one->country;
            $date ??= $one->date;
            $total = $one->total ?? $total;
            $payments = $one->payments !== [] ? $one->payments : $payments;
            array_push($lines, ...$one->lines);
            foreach ($one->warnings as $warning) {
                $notes[] = sprintf('Partie %d sur %d du ticket. %s', $index + 1, $count, $warning);
            }
        }

        return CourseDepositRule::mark(new CourseParsedReceipt($store, $date, $total, $lines, $payments, $chain, $country, $read[array_key_first($read)]->format, [...$notes, ...self::missing($parts, $failures)]));
    }

    /**
     * Remarques sur les parties non lues: celles qui se suivent, avec la meme raison, n'en font qu'une.
     *
     * @param non-empty-list<array{images: list<array{mediaType:string, data:string}>, text: string}> $parts
     * @param array<int, CourseAiException> $failures par rang de partie
     *
     * @return list<string>
     */
    private static function missing(array $parts, array $failures): array
    {
        $groups = [];
        foreach ($failures as $index => $failure) {
            $last = count($groups) - 1;
            if ($last >= 0 && $groups[$last]['to'] === $index - 1 && $groups[$last]['why'] === $failure->getMessage()) {
                $groups[$last]['to'] = $index;
            } else {
                $groups[] = ['from' => $index, 'to' => $index, 'why' => $failure->getMessage()];
            }
        }
        $count = count($parts);

        return array_map(static function (array $group) use ($parts, $count): string {
            $first = array_values(array_filter(CourseReceiptParts::lines($parts[$group['from']]['text']), static fn (string $line): bool => trim($line) !== ''));
            $final = array_values(array_filter(CourseReceiptParts::lines($parts[$group['to']]['text']), static fn (string $line): bool => trim($line) !== ''));
            $one = $group['from'] === $group['to'];

            return self::PART_NOT_READ . ($one ? sprintf('la partie %d sur %d du ticket n\'a pas été lue', $group['from'] + 1, $count) : sprintf('les parties %d à %d sur %d du ticket n\'ont pas été lues', $group['from'] + 1, $group['to'] + 1, $count))
                . ' (' . rtrim($group['why'], '. ') . '). '
                . ($first !== [] && $final !== [] ? sprintf('Il manque les lignes du ticket de « %s » à « %s »', mb_substr(trim($first[0]), 0, 60), mb_substr(trim($final[count($final) - 1]), 0, 60)) : 'Ses lignes manquent')
                . ($group['to'] === $count - 1 ? ' ; le total et les paiements, imprimés à la fin, peuvent manquer aussi.' : '.')
                . ' Ajoutez-les à la main.';
        }, $groups);
    }

    /** Consigne d'une partie d'un long ticket. */
    private static function partOf(int $rank, int $count): string
    {
        return sprintf(
            'This receipt is long: it was cut between two items into %1$d consecutive parts, each read by its own request, and the results are put end to end afterwards. This is part %2$d of %1$d. Return every item printed in this part, in order, and only those: %3$s. The sum of this part is not the total of the receipt: do not compare it with the total and do not mention it in notes. %4$s',
            $count,
            $rank,
            match (true) {
                $rank === 1 => 'the list of items goes on in the next part',
                $rank === $count => 'the list starts in the middle, without a header',
                default => 'the list starts in the middle, without a header, and goes on in the next part',
            },
            'For store_name, chain, country, purchase_date and total_to_pay, return null when this part does not print them; a section subtotal is not total_to_pay. Return an empty list of payments when none is printed in this part.',
        );
    }

    /** @param list<array{mediaType:string, data:string}> $images */
    private static function instruction(array $images, string $cleanText, ?string $context): string
    {
        return ($images !== []
            ? sprintf("The receipt is shown in the %d image%s above, from top to bottom.\n\n", count($images), count($images) > 1 ? 's' : '')
            : "No image of this receipt is available: only the text below.\n\n")
            . ($context !== null ? $context . "\n\n" : '')
            . "Text read from the receipt by the OCR engine (personal lines removed):\n<ocr_text>\n" . ($cleanText !== '' ? $cleanText : '(nothing was read)') . "\n</ocr_text>";
    }

    /**
     * Une demande: son cout maximal est reserve avant l'envoi, puis remplace par le cout reel, quelle que soit l'issue.
     *
     * @param list<array{mediaType:string, data:string}> $images
     * @param bool      $several le fichier porte plusieurs tickets: il n'est pas coupe en parties
     * @param bool      $part    la demande porte sur une partie du ticket
     * @param bool|null $sent    recoit vrai quand Claude a repondu, meme sans resultat utilisable
     *
     * @return array{array<string, mixed>, CourseAiUsage} reponse et demande comptee
     *
     * @throws CourseAiException
     */
    private function ask(User $user, ?CourseReceipt $receipt, string $model, string $instruction, array $images, string $trigger, bool $several, bool $part = false, ?bool &$sent = null): array
    {
        $sent = false;
        $estimate = CourseAiPricing::ceiling(
            $model,
            CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema()) . $instruction) + count($images) * CourseAiPricing::IMAGE_TOKENS,
            AnthropicReceiptClient::MAX_TOKENS
        );
        $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_READING, $trigger, $estimate, 0, $receipt !== null && $receipt->getId() !== null ? $receipt : null);
        try {
            try {
                $response = $this->client->send($model, self::SYSTEM, $instruction, $images, self::schema());
            } catch (CourseAiException $exception) {
                $this->budget->settleFailure($usage, $exception);

                throw $exception;
            }
            $sent = true;
            $usage
                ->setModel($response['model'] !== '' ? $response['model'] : $model)
                ->setInputTokens($response['inputTokens'] + ($response['cachedTokens'] ?? 0) + ($response['cacheWriteTokens'] ?? 0))
                ->setCacheTokens($response['cachedTokens'] ?? 0, $response['cacheWriteTokens'] ?? 0)
                ->setOutputTokens($response['outputTokens'])
                ->setStatus(CourseAiUsage::STATUS_ERROR)
                ->setEstimatedCost(($response['billed'] ?? true) ? CourseAiPricing::cost(['model' => $usage->getModel()] + $response) : 0);

            if ($response['stopReason'] === 'refusal') {
                $usage->setStatus(CourseAiUsage::STATUS_REFUSED);

                throw new CourseAiException('Claude a décliné la lecture de ce ticket.');
            }
            $data = $response['json'] !== null ? json_decode($response['json'], true) : null;
            if (!is_array($data) || $response['stopReason'] === 'max_tokens') {
                throw new CourseAiException($several && $response['stopReason'] === 'max_tokens'
                    ? 'La réponse de Claude est coupée : ce ticket est long et son fichier en porte plusieurs. Envoyez-le seul dans un fichier, il sera lu en plusieurs demandes.'
                    : 'La réponse de Claude est incomplète ou illisible' . ($part ? '.' : ' : la lecture locale est gardée.'));
            }
            $usage->setStatus(CourseAiUsage::STATUS_OK);

            return [$data, $usage];
        } finally {
            // Le cout reel remplace la somme reservee, quelle que soit l'issue.
            $this->budget->settle($usage);
        }
    }

    /** Vrai quand la remarque dit qu'une partie du ticket n'a pas ete lue par Claude. */
    public static function isPartNote(string $note): bool
    {
        return str_starts_with($note, self::PART_NOT_READ);
    }

    /** Vrai quand la remarque dit que l'image du ticket, ou une partie du document, n'est pas partie. */
    public static function isImageNote(string $note): bool
    {
        return str_starts_with($note, self::PAGE_PARTLY_SENT) || str_starts_with($note, self::NOT_SENT) || str_starts_with($note, self::PARTLY_SENT);
    }

    /** @param list<string> $reasons raisons donnees par CourseReceiptImageMasker */
    private static function reasonText(array $reasons): string
    {
        return implode(' ; ', array_map(static fn (string $reason): string => self::REASONS[$reason], $reasons));
    }

    /**
     * Parties demandees a la derniere lecture, dans l'ordre du ticket; vide quand il a ete lu en une demande.
     *
     * @return list<array{text: string, lines: list<CourseParsedLine>|null, why: string|null}> lines null: partie non lue, pour la raison why
     */
    public function lastParts(): array
    {
        return $this->lastParts;
    }

    /**
     * Lignes d'un texte qui ne partent pas a Claude, ni en texte ni en image: elles sont retirees entieres.
     *
     * @return list<string>
     */
    public function unsentLines(string $rawText): array
    {
        // Une ligne d'une partie ecartee n'est pas une ligne du ticket.
        $lines = CourseReceiptParts::lines($this->keptText ?? $rawText);
        $flags = $this->redactor->personalFlags($lines);

        $unsent = [];
        foreach ($lines as $index => $line) {
            if (!$flags[$index]) {
                continue;
            }
            // Le montant d'un libelle est parfois seul sur la ligne suivante.
            for ($next = $index + 1; trim($lines[$next] ?? '-') === ''; ++$next) {
            }
            $unsent[] = preg_match('/^\s*-?\d{1,4}[.,]\d{2}\s*(?:€|EUR)?\s*\p{L}?\s*$/u', $lines[$next] ?? '') === 1 ? $line . ' ' . trim($lines[$next]) : $line;
        }

        return $unsent;
    }

    /** Vrai quand la derniere lecture, aboutie ou non, a ecarte une partie du document qui n'est pas un ticket. */
    public function hasRefusedPart(): bool
    {
        return $this->partRefused;
    }

    /** Vrai quand la remarque dit qu'une partie ecartee n'est pas un ticket. */
    public static function saysPartRefused(string $note): bool
    {
        return $note === self::PART_NOT_A_RECEIPT || str_starts_with($note, self::PAGE_PARTLY_SENT) || (str_starts_with($note, self::PARTLY_SENT) && str_contains($note, self::NOT_RECOGNISED));
    }

    /** Vrai quand la remarque dit que le document entier n'est pas un ticket. */
    public static function saysNotAReceipt(string $note): bool
    {
        return str_starts_with($note, self::NOTHING_SENT);
    }

    /** Note que la derniere lecture reussie a remplace la lecture locale: toutes ses demandes. */
    public function markAdopted(): void
    {
        foreach ($this->lastUsages as $usage) {
            $usage->setAdopted(true);
        }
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
     * @param list<string>         $notes remarques a joindre a la lecture
     */
    private function toParsedReceipt(array $data, string $model, array $notes): CourseParsedReceipt
    {
        // Un nombre trop grand (« 1e309 ») n'est pas un montant.
        array_walk_recursive($data, static function (mixed &$value): void {
            $value = is_numeric($value) && !is_finite((float) $value) ? null : $value;
        });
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
            $coherent = $unitPrice !== null && CourseParsedLine::multiplies($quantity, $unit, $unitPrice, $total);

            $lines[] = new CourseParsedLine(
                $label,
                $quantity,
                $unit,
                // Le prix a l'unite lu d'une consigne est garde, avec le signe de son montant.
                match ($kind) {
                    CourseReceiptLine::KIND_PRODUCT => $unitPrice ?? round($total / $quantity, 4),
                    CourseReceiptLine::KIND_DEPOSIT => $unitPrice !== null && $total < 0 ? -abs($unitPrice) : $unitPrice,
                    default => null,
                },
                $total,
                // Seules les lignes dont quantite x prix ne redonne pas le montant sont marquees a verifier;
                // l'ecran rappelle de toute facon que la lecture vient de Claude.
                $coherent || $kind === CourseReceiptLine::KIND_ADJUSTMENT || ($kind === CourseReceiptLine::KIND_DEPOSIT && ($unitPrice === null || CourseParsedLine::multiplies($quantity, $unit, abs($unitPrice), abs($total)))) ? CourseReceiptLine::CONFIDENCE_HIGH : CourseReceiptLine::CONFIDENCE_LOW,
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

        $date = CourseDates::purchase(CourseDates::day($data['purchase_date'] ?? null));
        $country = is_string($data['country'] ?? null) && preg_match('/^[A-Za-z]{2}$/', $data['country']) === 1 ? strtoupper($data['country']) : null;
        $remark = trim((string) ($data['notes'] ?? ''));

        return new CourseParsedReceipt(
            is_string($data['store_name'] ?? null) && trim($data['store_name']) !== '' ? trim($data['store_name']) : null,
            $date,
            is_numeric($data['total_to_pay'] ?? null) ? round((float) $data['total_to_pay'], 2) : null,
            $lines,
            $payments,
            is_string($data['chain'] ?? null) && trim($data['chain']) !== '' ? trim($data['chain']) : null,
            $country,
            'claude:' . $model,
            $remark !== '' ? [...$notes, 'Remarque de Claude : ' . $remark] : $notes,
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
