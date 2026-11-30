<?php

namespace App\Service\Course;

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
 * Lit le texte brut d'un ticket. Aucune IA: la forme du ticket est reconnue a des mots sûrs (enseigne,
 * en-tetes de colonnes), puis un lecteur propre a cette forme en tire les lignes, les remises, le
 * total a payer et les moyens de paiement. Une forme inconnue passe par le lecteur de repli.
 * Le resultat est toujours soumis a l'ecran de relecture: rien n'est enregistre sans validation.
 */
final class CourseReceiptParser
{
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
     * @param CourseReceiptReaderInterface[] $customReaders lecteurs decrits par l'utilisateur: ils passent
     *                                                       devant les lecteurs integres
     */
    public function parse(string $rawText, array $customReaders = []): CourseParsedReceipt
    {
        return $this->parseAll($rawText, $customReaders)[0];
    }

    /**
     * Tous les tickets du texte. Presque toujours un seul; plusieurs quand la forme reconnue porte
     * plusieurs tickets a la suite (voir CourseMultiReceiptReaderInterface).
     *
     * @param CourseReceiptReaderInterface[] $customReaders
     * @return non-empty-list<CourseParsedReceipt>
     */
    public function parseAll(string $rawText, array $customReaders = []): array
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
     * Sans total lu, la somme des paiements lus le remplace: c'est le montant reellement regle.
     */
    private function complete(CourseParsedReceipt $receipt): CourseParsedReceipt
    {
        if ($receipt->total !== null || $receipt->payments === []) {
            return $receipt;
        }
        $paid = round(array_sum(array_map(static fn (CourseParsedPayment $payment): float => $payment->amount, $receipt->payments)), 2);

        return new CourseParsedReceipt($receipt->storeNameGuess, $receipt->date, $paid > 0 ? $paid : null, $receipt->lines, $receipt->payments, $receipt->chain, $receipt->country, $receipt->format, $receipt->warnings);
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
