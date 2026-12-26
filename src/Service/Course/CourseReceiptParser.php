<?php

namespace App\Service\Course;

use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedPayment;
use App\Model\CourseParsedReceipt;
use App\Service\Course\Reader\ActionReader;
use App\Service\Course\Reader\AuchanDriveInvoiceReader;
use App\Service\Course\Reader\AuchanDriveTicketReader;
use App\Service\Course\Reader\AuchanReader;
use App\Service\Course\Reader\CourseMultiReceiptReaderInterface;
use App\Service\Course\Reader\CourseReceiptReaderInterface;
use App\Service\Course\Reader\DmReader;
use App\Service\Course\Reader\GenericReader;
use App\Service\Course\Reader\GifiReader;
use App\Service\Course\Reader\KauflandReader;
use App\Service\Course\Reader\KikReader;
use App\Service\Course\Reader\LidlReader;
use App\Service\Course\Reader\NormaReader;
use App\Service\Course\Reader\StokomaniReader;
use App\Service\Course\Reader\SuperUReader;

/**
 * Lit le texte brut d'un ticket.
 *
 * Aucune IA: la forme du ticket est reconnue a des mots surs (enseigne, en-tetes de colonnes), puis un lecteur propre a
 * cette forme en tire les lignes, les remises, le total a payer et les moyens de paiement. Une forme inconnue passe par
 * le lecteur de repli. Rien n'est enregistre ici: le resultat passe par la relecture, ou par la confirmation sans
 * relecture (App\Service\Course\CourseReceiptAutoConfirmer).
 */
final class CourseReceiptParser
{
    /** Debut d'une remarque sur un fichier dont une page porte peut-etre un autre ticket: il n'est pas confirme sans relecture. */
    public const PAGE_NOTE = 'Page à vérifier : ';
    private const OTHER_PAGE = self::PAGE_NOTE . 'une page de ce fichier porte des lignes ou un total qui ne sont pas dans cette lecture. C\'est peut-être un autre ticket : envoyez-le à part, ou complétez celui-ci.';
    private const OTHER_RECEIPT = self::PAGE_NOTE . 'ce fichier semble porter plusieurs tickets à la suite, lus comme un seul. Envoyez chaque ticket à part.';

    /** @var CourseReceiptReaderInterface[] */
    private readonly array $readers;

    private readonly GenericReader $generic;

    public function __construct()
    {
        $this->generic = new GenericReader();
        // L'ordre compte: les formes les plus precises d'abord (la facture Drive avant le ticket Drive,
        // le ticket Drive avant le ticket du magasin).
        $this->readers = [
            new AuchanDriveInvoiceReader(),
            new AuchanDriveTicketReader(),
            new AuchanReader(),
            new LidlReader(),
            new KauflandReader(),
            new DmReader(),
            new KikReader(),
            new NormaReader(),
            new ActionReader(),
            new GifiReader(),
            new StokomaniReader(),
            new SuperUReader(),
        ];
    }

    /**
     * @param CourseReceiptReaderInterface[] $customReaders lecteurs des formats propres au compte: ils passent devant
     *     les lecteurs integres
     */
    public function parse(string $rawText, array $customReaders = []): CourseParsedReceipt
    {
        return $this->parseAll($rawText, $customReaders)[0];
    }

    /**
     * Tous les tickets du texte.
     *
     * Presque toujours un seul; plusieurs quand la forme reconnue porte plusieurs tickets a la suite (voir
     * CourseMultiReceiptReaderInterface), ou quand plusieurs pages d'un PDF portent chacune un ticket dont les lignes
     * tombent juste avec son propre total. Ce qui ressemble a un autre ticket sans etre lu comme tel laisse une remarque
     * (PAGE_NOTE).
     *
     * @param CourseReceiptReaderInterface[] $customReaders
     * @return non-empty-list<CourseParsedReceipt>
     */
    public function parseAll(string $rawText, array $customReaders = []): array
    {
        $receipts = $this->parseText($rawText, $customReaders);
        $pages = explode(PdfTextExtractor::PAGE_BREAK, $rawText);
        if (count($pages) < 2) {
            return count($receipts) === 1 && $this->isFollowed($rawText, $customReaders) ? [self::noted($receipts[0], self::OTHER_RECEIPT)] : $receipts;
        }
        $read = array_map(fn (string $page): array => $this->parseText($page, $customReaders), $pages);
        if (self::missing($receipts, $read)) {
            $receipts = $this->byPage($pages, $read, $customReaders) ?? $receipts;
        }

        return self::missing($receipts, $read) ? array_map(static fn (CourseParsedReceipt $receipt): CourseParsedReceipt => self::noted($receipt, self::OTHER_PAGE), $receipts) : $receipts;
    }

    /**
     * Vrai quand une page lue seule porte une ligne ou un total que les tickets retenus n'ont pas. Sur une page sans total,
     * une ligne du montant d'un total ou d'un paiement est celle d'un pied de ticket.
     *
     * @param CourseParsedReceipt[]                    $receipts
     * @param list<non-empty-list<CourseParsedReceipt>> $read tickets de chaque page lue seule
     */
    private static function missing(array $receipts, array $read): bool
    {
        $cents = static fn (float $amount): int => (int) round(abs($amount) * 100);
        $known = $settled = [];
        foreach ($receipts as $receipt) {
            foreach ($receipt->lines as $line) {
                $known[$cents($line->lineTotal)] = ($known[$cents($line->lineTotal)] ?? 0) + 1;
            }
            foreach ([$receipt->total ?? 0.0, ...array_map(static fn (CourseParsedPayment $payment): float => $payment->amount, $receipt->payments)] as $amount) {
                $settled[$cents($amount)] = true;
            }
        }
        $exact = array_filter(array_merge(...$read), static fn (CourseParsedReceipt $one): bool => $one->balanced());
        $kept = array_filter($receipts, static fn (CourseParsedReceipt $one): bool => $one->balanced());
        // Un ticket juste a lui seul sur sa page, perdu dans une lecture qui ne l'est pas.
        $totals = array_map(static fn (CourseParsedReceipt $one): int => $cents((float) $one->total), $receipts);
        $lost = $kept === [] && array_filter($exact, static fn (CourseParsedReceipt $one): bool => !in_array($cents((float) $one->total), $totals, true)) !== [];
        if (count($exact) > count($receipts) || $lost) {
            return true;
        }
        foreach (array_merge(...$read) as $one) {
            foreach ($one->lines as $line) {
                $amount = $cents($line->lineTotal);
                if (($known[$amount] ?? 0) > 0) {
                    --$known[$amount];
                } elseif ($amount > 0 && ($one->total !== null || !isset($settled[$amount]))) {
                    return true;
                }
            }
            // Un total seul est celui du ticket commence sur la page d'avant, ou celui d'un ticket sans ligne lisible.
            if ($one->lines === [] && $one->total !== null && !isset($settled[$cents($one->total)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un ticket par page dont les lignes tombent juste avec son total; une autre page suit celle d'avant. Null avec moins de
     * deux de ces pages, ou quand deux d'entre elles portent le meme ticket.
     *
     * @param list<string>                             $pages
     * @param list<non-empty-list<CourseParsedReceipt>> $read tickets de chaque page lue seule
     * @param CourseReceiptReaderInterface[]           $customReaders
     *
     * @return non-empty-list<CourseParsedReceipt>|null
     */
    private function byPage(array $pages, array $read, array $customReaders): ?array
    {
        $starts = array_keys(array_filter($read, static fn (array $page): bool => array_filter($page, static fn (CourseParsedReceipt $one): bool => !$one->balanced()) === []));
        $same = array_map(static fn (int $rank): string => serialize(array_map(static fn (CourseParsedReceipt $one): array => [$one->date?->format('Y-m-d'), $one->total, count($one->lines)], $read[$rank])), $starts);
        if (count($starts) < 2 || count(array_unique($same)) < count($starts)) {
            return null;
        }
        $receipts = [];
        foreach ($starts as $rank => $start) {
            $from = $rank === 0 ? 0 : $start;
            $group = array_slice($pages, $from, ($starts[$rank + 1] ?? count($pages)) - $from);
            $whole = count($group) > 1 ? $this->parseText(implode("\n", $group), $customReaders) : $read[$start];
            $exact = array_filter($whole, static fn (CourseParsedReceipt $one): bool => !$one->balanced()) === [];
            array_push($receipts, ...($exact ? $whole : $read[$start]));
        }

        return $receipts;
    }

    /**
     * Vrai quand un second ticket suit le premier dans le meme texte: a une ligne donnee, ce qui precede et ce qui suit se
     * lisent chacun comme un ticket date, dont les lignes tombent juste avec son propre total.
     *
     * @param CourseReceiptReaderInterface[] $customReaders
     */
    private function isFollowed(string $rawText, array $customReaders): bool
    {
        $lines = $this->splitLines($rawText);
        $whole = static fn (CourseParsedReceipt $receipt): bool => $receipt->balanced() && $receipt->date !== null;
        for ($index = 1; $index < count($lines); ++$index) {
            // Un ticket commence par un nom, pas par un montant.
            if (preg_match('/\p{L}{2}/u', $lines[$index]) !== 1 || preg_match('/[.,]\s?\d{2}\W*$/u', $lines[$index]) === 1) {
                continue;
            }
            $next = $this->parseText(implode("\n", array_slice($lines, $index)), $customReaders)[0];
            if (!$whole($next)) {
                continue;
            }
            $first = $this->parseText(implode("\n", array_slice($lines, 0, $index)), $customReaders)[0];
            if ($whole($first) && abs((float) $next->total - (float) $first->total) >= 0.005) {
                return true;
            }
        }

        return false;
    }

    public static function noted(CourseParsedReceipt $receipt, string $note): CourseParsedReceipt
    {
        return in_array($note, $receipt->warnings, true) ? $receipt : new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $receipt->total, $receipt->lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, [...$receipt->warnings, $note]);
    }

    /** Vrai pour une remarque sur une page qui porte peut-etre un autre ticket. */
    public static function isPageNote(string $note): bool
    {
        return str_starts_with($note, self::PAGE_NOTE);
    }

    /**
     * Les tickets d'un texte lu d'un seul tenant.
     *
     * @param CourseReceiptReaderInterface[] $customReaders
     * @return non-empty-list<CourseParsedReceipt>
     */
    private function parseText(string $rawText, array $customReaders): array
    {
        $lines = $this->splitLines($rawText);
        foreach ([...$customReaders, ...$this->readers] as $reader) {
            if (!$reader->supports($lines, $rawText)) {
                continue;
            }
            $receipts = $reader instanceof CourseMultiReceiptReaderInterface ? $reader->readAll($lines) : [$reader->read($lines)];

            return array_values(array_map($this->complete(...), $receipts !== [] ? $receipts : [$reader->read($lines)]));
        }

        return [$this->complete($this->generic->read($lines))];
    }

    /**
     * Une consigne lue comme un article redevient une consigne (CourseDepositRule), quel que soit le lecteur.
     *
     * Sans total lu, la somme des paiements lus le remplace: c'est le montant reellement regle.
     */
    private function complete(CourseParsedReceipt $receipt): CourseParsedReceipt
    {
        $receipt = CourseDepositRule::mark($receipt);
        if ($receipt->total !== null || $receipt->payments === []) {
            return $this->sureAdjustments($receipt);
        }
        $paid = round(array_sum(array_map(static fn (CourseParsedPayment $payment): float => $payment->amount, $receipt->payments)), 2);

        return $this->sureAdjustments(new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $paid > 0 ? $paid : null, $receipt->lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, $receipt->warnings));
    }

    /** Une ligne d'ajustement (remise sur tout le panier) est sure quand les lignes tombent juste avec le total. */
    private function sureAdjustments(CourseParsedReceipt $receipt): CourseParsedReceipt
    {
        if (!$receipt->balanced()) {
            return $receipt;
        }
        $lines = array_map(static fn (CourseParsedLine $line): CourseParsedLine => $line->kind !== CourseReceiptLine::KIND_ADJUSTMENT ? $line
            : new CourseParsedLine($line->rawLabel, $line->quantity, $line->unit, $line->unitPrice, $line->lineTotal, CourseReceiptLine::CONFIDENCE_HIGH, $line->discount, $line->kind, $line->barcode), $receipt->lines);

        return new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $receipt->total, $lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, $receipt->warnings);
    }

    /**
     * Lignes du texte telles que les lecteurs les voient (non vides, espaces reduits), pour les montrer
     * numerotees dans l'ecran de reglage d'un format.
     *
     * @return string[]
     */
    public function lines(string $rawText): array
    {
        return $this->splitLines($rawText);
    }

    /** @return string[] */
    private function splitLines(string $rawText): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $rawText) ?: [];
        $lines = array_map(static fn (string $l) => trim(preg_replace('/\s+/u', ' ', $l) ?? ''), $lines);

        return array_values(array_filter($lines, static fn (string $l) => $l !== ''));
    }
}
