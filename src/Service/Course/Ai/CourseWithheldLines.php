<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseChains;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lignes lues par le serveur sur un document, ou une partie de document, qui n'est pas un ticket de caisse: elles ne
 * partent dans aucune demande a un service exterieur.
 *
 * Une remarque de lecture du ticket porte ce constat. Quand une partie seulement est en cause, rien ne dit de quelle
 * partie vient une ligne: toutes celles du document sont retenues, sauf si ses lignes viennent de la lecture de Claude,
 * qui n'a recu que les autres parties.
 *
 * Un ticket sans remarque est juge ici sur son texte lu, a chaque demande: une lecture ancienne n'a pas toujours ete jugee.
 */
final class CourseWithheldLines
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /** @var array<string, bool> texte sans mots de ticket, par empreinte du texte chiffre */
    private array $foreign = [];

    /** Vrai quand aucune ligne de ce ticket ne part. */
    public function isWithheld(CourseReceipt $receipt): bool
    {
        return $this->holds($receipt->getReadingNotes(), $receipt->getEncryptedOcrRawText());
    }

    /**
     * Une image que Claude n'a pas recue pour une autre raison a deja ete jugee. Sans remarque, le texte est juge, quel que
     * soit le lecteur. Un ticket sans texte lu (saisi a la main) n'a pas de document a juger.
     *
     * @param list<string> $notes
     */
    private function holds(array $notes, ?string $encryptedText): bool
    {
        if (self::says($notes)) {
            return true;
        }
        if ($encryptedText === null || array_filter($notes, CourseAiReader::isImageNote(...)) !== []) {
            return false;
        }

        return $this->foreign[md5($encryptedText)] ??= self::isForeign((string) $this->encryption->decrypt($encryptedText));
    }

    private static function isForeign(string $text): bool
    {
        return trim($text) !== '' && !CourseReceiptImageMasker::isReceiptText($text);
    }

    /** @param list<string> $notes */
    private static function says(array $notes): bool
    {
        return array_filter($notes, CourseAiReader::saysNotAReceipt(...)) !== [] || in_array(CourseAiReader::PART_NOT_A_RECEIPT, $notes, true);
    }

    /**
     * Libelles des lignes retenues (reduits par CourseChains::fold()), sauf ceux qu'un autre ticket porte aussi. Un
     * article cree a partir d'une telle ligne garde souvent son libelle pour nom.
     *
     * @return array<string, true>
     */
    public function labels(User $user): array
    {
        /** @var list<array{id: int, readingNotes: list<string>|null, encryptedOcrRawText: string|null}> $receipts */
        $receipts = $this->entityManager->createQuery('SELECT r.id, r.readingNotes, r.encryptedOcrRawText FROM ' . CourseReceipt::class . ' r WHERE r.user = :user')->setParameter('user', $user)->getArrayResult();
        $withheld = [];
        foreach ($receipts as $receipt) {
            if ($this->holds($receipt['readingNotes'] ?? [], $receipt['encryptedOcrRawText'])) {
                $withheld[$receipt['id']] = true;
            }
        }
        if ($withheld === []) {
            return [];
        }
        /** @var list<array{receipt: int|string, label: string}> $lines */
        $lines = $this->entityManager->createQuery('SELECT IDENTITY(l.receipt) AS receipt, l.encryptedRawLabel AS label FROM ' . CourseReceiptLine::class . ' l WHERE l.user = :user')->setParameter('user', $user)->getArrayResult();
        $labels = $elsewhere = [];
        foreach ($lines as $line) {
            $label = CourseChains::fold((string) $this->encryption->decrypt($line['label']));
            if (isset($withheld[(int) $line['receipt']])) {
                $labels[$label] = true;
            } else {
                $elsewhere[$label] = true;
            }
        }
        unset($labels['']);

        return array_diff_key($labels, $elsewhere);
    }
}
