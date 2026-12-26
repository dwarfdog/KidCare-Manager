<?php

namespace App\Service\Course\Ai;

/**
 * Partie de chaque ligne d'un ticket qui repond a une annonce (« Client : », « Livraison pour »), quelle que soit sa forme.
 *
 * - Apres deux-points: tout ce qui suit, sur la ligne ou sur la suivante.
 * - Apres un mot qui introduit un nom (« de », « pour », « chez »…): tout ce qui suit, sauf une suite qui commence par un
 *   mot courant (« Carte de fidélité », « Merci de conserver ce ticket ») ou qui finit par un prix.
 * - Apres une annonce seule sur sa ligne, sans deux-points: la ligne suivante, sous la meme reserve, pour une personne, un
 *   caissier ou une adresse complete (« Adresse de livraison »).
 *
 * Une ligne vide, un prix, une quantite ou une date seuls ne sont pas une reponse: elle est cherchee plus bas. Un total, un
 * paiement ou un article qui porte son contenu (« RIZ 1KG 1,90 A ») non plus: l'annonce est alors restee sans reponse. Des
 * annonces empilees attendent autant de lignes. Un montant en fin de ligne n'est jamais dans la reponse.
 */
final class CourseReceiptAnswers
{
    /** Un nombre en forme de prix en fin de ligne, meme mal lu (« 2,498 » pour « 2,49 B »). */
    private const PRICE_END = '/(?<![\d.,])-?\d{1,4}\s?[.,]\d{2,3}\s*(?:€|(?i:euros?|eur))?\s*\p{L}?\s*$/u';
    /** « Ticket : 47290 », « FD128212 »: un numero et le mot qui l'annonce. */
    private const NUMBERED = '/[\p{L}\-]+\s*[:.]\s*(?=\d)|(?<![\p{L}\d])\p{L}{0,3}\d[\p{L}\d]*/u';
    private const DATE = '/(?<!\d)\d{1,2}\s?[\/.\-]\s?\d{1,2}\s?[\/.\-]\s?(?:\d{4}|\d{2})(?!\d)/u';
    private const HOUR = '/(?<!\d)\d{1,2}\s?[:hH]\s?\d{2}(?::\d{2})?(?!\d)/u';
    private const UNITS = '/(?<!\p{L})(?:kg|gr?|[cm]?l|x|eur|euros?|pcs|pi[eè]ces?|st(?:k|ück)?|unit[ée]s?|\p{L})(?!\p{L})/iu';
    /** Mots d'un total, d'un paiement ou de l'en-tete d'un ticket: une suite qui n'a que ceux-la ne nomme personne. */
    private const TICKET_WORDS = '/^(?:(?:sous-?)?totau?x?|montants?|tva|mwst|ust|ttc|ht|net|netto|brut|brutto|eur|euros?|cb|cartes?|bancaires?|visa|mastercard|maestro|girocard|esp[eè]ces|bar|bargeld|ch[eè]ques?|tickets?|caisses?|kasse|date|datum|du|le|heure|uhr|uhrzeit|no|nr|num[ée]ro|transaction|standard|express|drive|domicile|internet|web|magasin|livraison|retrait|articles?|artikel|personnes?|parts?|remises?|rabatt|points?|solde|cagnotte|fid[ée]lit[ée]|rendu|reste|[àa]|payer|paiement|pay[ée]e?|r[ée]gl[ée]e?|cr[ée]dit|d[ée]bit|bon|beleg|summe|betrag|steuer|taux|nombre|quantit[ée]|qt[ée]|gratuite?|offerte?|kostenlos)$/iu';
    /** Lignes sans reponse passees avant d'abandonner l'annonce. */
    private const SKIPPED_MAX = 2;
    private const WAITING_MAX = 3;
    /** @var array{lines: list<string>, found: array<int, array{from: int, to: int, kind: string, priced: bool}>}|null */
    private static ?array $last = null;
    /** Le nom devant « cagnotte ». */
    private const BEFORE_PURSE = '/^[^\p{L}]{0,40}+(?<name>\p{L}.*?)\s+cagnotte(?!\p{L})/iu';

    /**
     * @param list<string> $lines lignes rendues par CourseReceiptText::lines()
     *
     * @return array<int, array{from: int, to: int, kind: string, priced: bool}> par ligne: places, en octets, de la reponse
     *                                                                         dans la ligne sans ses espaces de bord; priced:
     *                                                                         un montant la suit
     */
    public static function of(array $lines): array
    {
        // Les memes lignes sont lues par plusieurs regles.
        if (self::$last === null || self::$last['lines'] !== $lines) {
            self::$last = ['lines' => $lines, 'found' => self::read($lines)];
        }

        return self::$last['found'];
    }

    /**
     * @param list<string> $lines
     *
     * @return array<int, array{from: int, to: int, kind: string, priced: bool}>
     */
    private static function read(array $lines): array
    {
        $found = $waiting = [];
        $skipped = 0;
        $placeSeen = $afterBlank = false;
        foreach ($lines as $index => $line) {
            $line = trim($line);
            if (preg_match('/[\p{L}\d]/u', $line) !== 1) {
                $afterBlank = $afterBlank || $line === '';
                continue;
            }
            $blank = $afterBlank;
            $afterBlank = false;
            // Le prix d'un article peut etre seul sur la ligne suivante.
            $priceBelow = self::isPriceOrQuantity(self::next($lines, $index));
            $below = $placeSeen;
            // Une date, une heure ou un nombre peut preceder l'annonce.
            $lead = CourseReceiptLabels::lead($line);
            $placeSeen = $placeSeen || ($lead === 0 && CourseReceiptAnnouncements::isPlace($line));
            $label = CourseReceiptLabels::announces(substr($line, $lead), $below);
            if ($label !== null && $label['at'] !== null) {
                $label['at'] += $lead;
            }
            $end = self::priceStart($line);
            $priced = $end !== null;
            $end ??= strlen($line);
            if ($waiting !== [] && ($label === null || !$label['firm'])) {
                $asked = $waiting[0];
                if (self::isInert($line, $asked['kind'])) {
                    $waiting = ++$skipped > self::SKIPPED_MAX ? [] : $waiting;
                    continue;
                }
                $skipped = 0;
                // Apres deux-points, la premiere ligne repond meme quand un prix est seul en dessous.
                if (!($priced && $blank) && self::answersBelow($line, $end, $priced || ($priceBelow && !$asked['firm']), $asked)) {
                    array_shift($waiting);
                    $found[$index] = ['from' => 0, 'to' => $end, 'kind' => self::kindOf($line, $asked['kind']), 'priced' => $priced];
                    // Un nom qui est aussi un mot d'annonce (« Boucher ») peut en etre une: la ligne suivante lui repond.
                    if ($waiting === [] && $label !== null && $label['at'] === null && !$priced) {
                        $waiting = [$label];
                    }
                    continue;
                }
                $waiting = [];
            }
            if ($label === null) {
                if (preg_match(self::BEFORE_PURSE, $line, $purse) === 1 && CourseReceiptAnnouncements::startsLikeAName($purse['name']) && count(preg_split('/\s+/u', $purse['name']) ?: []) <= 4) {
                    $found[$index] = ['from' => 0, 'to' => (int) strpos($line, $purse['name']) + strlen($purse['name']), 'kind' => CourseReceiptLabels::PERSON, 'priced' => true];
                }
                continue;
            }
            if ($label['at'] === null || $label['at'] >= $end) {
                // « Livraison : 3,90 »: l'annonce a son montant, et rien d'autre a masquer.
                if (!$priced) {
                    $waiting = $label['firm'] ? array_slice([...$waiting, $label], 0, self::WAITING_MAX) : [$label];
                    $skipped = 0;
                }
                continue;
            }
            $rest = substr($line, $label['at'], $end - $label['at']);
            if ($label['firm'] && !$priced && CourseReceiptAnnouncements::isOnlyLabels($rest)) {
                $waiting = [$label];
                $skipped = 0;
                continue;
            }
            if (self::answersBeside($rest, $priced, $priceBelow, $label)) {
                $found[$index] = ['from' => $label['at'], 'to' => $end, 'kind' => self::kindOf($rest, $label['kind']), 'priced' => $priced];
            }
        }

        return $found;
    }

    /** Place, en octets, du montant qui finit la ligne; null sans montant. */
    public static function priceStart(string $line): ?int
    {
        return preg_match(self::PRICE_END, $line, $found, \PREG_OFFSET_CAPTURE) === 1 && preg_match(self::DATE, substr($line, max(0, $found[0][1] - 3))) !== 1 ? $found[0][1] : null;
    }

    /** Vrai pour une ligne qui n'est qu'un prix ou une quantite (« 2 x 1,05 € 2,10 A »). */
    public static function isPriceOrQuantity(string $line): bool
    {
        return preg_match('/\d/', $line) === 1 && preg_match('/\d{5}/', $line) !== 1 && preg_match(self::DATE, $line) !== 1 && preg_match('/\p{L}/u', (string) preg_replace(self::UNITS, '', (string) preg_replace('/\d+/', ' ', $line))) !== 1
            && preg_match('/\d[.,]\d{2}|\d\s?(?:x|kg|gr?|pcs|pi[eè]ces?|stk?)(?!\p{L})|^\W*\d{1,3}\W*$|(?<!\p{L})x\s?\d/iu', $line) === 1;
    }

    /** Un prix, une quantite ou une date: rien qui reponde a l'annonce, sauf une date pour un renseignement. */
    private static function isInert(string $line, string $kind): bool
    {
        if (self::isPriceOrQuantity($line)) {
            return $kind !== CourseReceiptLabels::FACT || preg_match('/\d[.,]\d{2}/', $line) === 1;
        }

        return $kind !== CourseReceiptLabels::FACT && self::isMoment($line);
    }

    /** Une date ou une heure, sans autre mot. */
    private static function isMoment(string $text): bool
    {
        $left = (string) preg_replace([self::DATE, self::HOUR], ' ', $text, -1, $count);

        return $count > 0 && preg_match('/[\p{L}\d]/u', $left) !== 1;
    }

    /**
     * Ce qui suit l'annonce sur sa ligne. « Prenom NOM » y repond quoi qui le suive; sans deux-points, un nom d'une autre forme
     * devant un prix est celui d'un article s'il est tout en capitales ou d'un seul mot.
     *
     * @param array{at: ?int, kind: string, firm: bool, link: bool, direct: bool, full: bool, strict: bool, weak: bool, pickup: bool} $label
     */
    private static function answersBeside(string $rest, bool $priced, bool $priceBelow, array $label): bool
    {
        if ($label['strict'] && !$label['full']) {
            return false;
        }
        if ($label['firm']) {
            return self::isPersonal($rest, $label);
        }
        if ($priced && CourseReceiptLabels::hasContent($rest)) {
            return false;
        }
        if ($label['full'] && !self::isShopOf($rest, $label)) {
            return true;
        }
        if (!$label['link']) {
            return false;
        }
        if (!$priced && !$priceBelow) {
            return $label['direct'] || self::isOpenName($rest, $label);
        }

        return !CourseReceiptLabels::hasContent($rest) && preg_match('/\p{L}{2}\P{L}+(?:\p{L}{2}|\p{Lu}\W*$)/u', $rest) === 1 && preg_match('/\p{Ll}/u', $rest) === 1 && self::isOpenName($rest, $label);
    }

    /** @param array{at: ?int, kind: string, firm: bool, link: bool, direct: bool, full: bool, strict: bool, weak: bool, pickup: bool} $asked */
    private static function answersBelow(string $line, int $end, bool $priced, array $asked): bool
    {
        $text = substr($line, 0, $end);
        if ($priced && CourseReceiptLabels::hasContent($text)) {
            return false;
        }
        $full = CourseReceiptLabels::isFullName($text) && !self::isShopOf($text, $asked);
        if ($asked['strict']) {
            return $full;
        }

        // Avec un prix, la ligne est celle d'un article, sauf si elle a la forme d'une personne.
        if ($priced) {
            return $full || ($asked['firm'] && CourseReceiptLabels::isPerson($text));
        }

        return $asked['firm'] ? self::isPersonal($text, $asked) : $full || (self::isOpenName($text, $asked) && ($asked['link'] || CourseReceiptAnnouncements::hasOnlyNames($text) || CourseReceiptAnnouncements::opensWithAName($text)));
    }

    /** @param array{pickup: bool} $label */
    private static function isShopOf(string $text, array $label): bool
    {
        return $label['pickup'] && CourseReceiptAnnouncements::namesShop($text);
    }

    /** Vrai pour un mot de total, de paiement ou d'en-tete. */
    public static function isTicketWord(string $word): bool
    {
        return preg_match(self::TICKET_WORDS, $word) === 1;
    }

    /**
     * Apres deux-points: tout est personnel, sauf un montant, une date, les mots d'un total ou d'un paiement, et le nom du
     * magasin de retrait.
     *
     * @param array{at: ?int, kind: string, firm: bool, link: bool, direct: bool, weak: bool, pickup: bool} $label
     */
    private static function isPersonal(string $text, array $label): bool
    {
        if (preg_match('/[\p{L}\d]/u', $text) !== 1) {
            return false;
        }
        if ($label['kind'] === CourseReceiptLabels::FACT) {
            return preg_match('/^\W*\d{1,4}[.,]\d{2}\W*$/', $text) !== 1;
        }
        if (self::isMoment($text) || self::isShopOf($text, $label)) {
            return false;
        }
        preg_match_all('/\p{L}[\p{L}\'’\-]*/u', (string) preg_replace([self::DATE, self::HOUR], ' ', $text), $words);
        $named = array_filter($words[0], static fn (string $word): bool => preg_match(self::TICKET_WORDS, $word) !== 1);
        if ($label['weak']) {
            // « Ticket : 0045 »: un numero de ticket ou de caisse n'est a personne.
            preg_match_all('/\p{L}[\p{L}\'’\-]+/u', (string) preg_replace(self::NUMBERED, ' ', $text), $left);

            return array_filter($left[0], static fn (string $word): bool => preg_match(self::TICKET_WORDS, $word) !== 1) !== [];
        }

        // « Client fidèle : 2 »: un compte, et non un numero; celui d'un caissier peut etre aussi court.
        if ($label['kind'] !== CourseReceiptLabels::CASHIER && preg_match('/^\W*\d{1,3}\W*$/u', $text) === 1) {
            return false;
        }

        return $named !== [] || ($words[0] === [] && preg_match('/\d{1,4}[.,]\d{2}(?!\d)/', $text) !== 1) || preg_match('/\d{5}/', $text) === 1;
    }

    /**
     * Sans deux-points, une suite est un nom quand son premier mot n'est pas un mot courant.
     *
     * @param array{at: ?int, kind: string, firm: bool, link: bool, direct: bool, weak: bool, pickup: bool} $label
     */
    private static function isOpenName(string $text, array $label): bool
    {
        return !self::isShopOf($text, $label) && CourseReceiptAnnouncements::startsLikeAName($text);
    }

    /** @param list<string> $lines */
    private static function next(array $lines, int $index): string
    {
        for ($next = $index + 1; isset($lines[$next]); ++$next) {
            if (trim($lines[$next]) !== '') {
                return trim($lines[$next]);
            }
        }

        return '';
    }

    private static function kindOf(string $text, string $kind): string
    {
        return $kind === CourseReceiptLabels::PERSON && CourseReceiptAnnouncements::isPlace($text) ? CourseReceiptLabels::PLACE : $kind;
    }
}
