<?php

namespace App\Service\Course\Ai;

use App\Service\Course\CourseReceiptFilePreparer;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;

/**
 * Prepare l'image d'un ticket pour un service exterieur: les lignes personnelles reperees par la
 * lecture optique (App\Service\Course\Ai\CourseReceiptRedactor) sont recouvertes d'un bandeau blanc,
 * puis l'image est ramenee a une largeur raisonnable et decoupee en bandes qui se chevauchent quand le
 * ticket est long. Un long ticket coupe en deux morceaux scannes cote a cote est rendu morceau par
 * morceau, dans l'ordre de lecture.
 *
 * Le reperage ne vaut que si le ticket a ete lu: une image couchee, a l'envers ou floue donne des mots au hasard, et
 * ses lignes personnelles resteraient visibles. Une image n'est donc rendue que si la lecture optique y reconnait des
 * mots de ticket et lit avec certitude une part suffisante des mots (voir isLegible()); sinon les trois autres sens
 * sont essayes, et l'image est rendue dans le sens lu. Si aucun ne convient, elle est ecartee, comptee dans
 * « refused », et la raison est donnee dans « reasons ».
 *
 * Quand la photo montre deux morceaux, les mots de ticket sont comptes sur la photo entiere: un morceau qui n'a que des
 * articles est rendu avec l'autre. Il doit etre bien lu et fait de lignes qui finissent par un prix (voir
 * isArticleList()). Une lettre posee a cote d'un ticket est ecartee; un papier qui aligne des montants peut etre rendu.
 *
 * Un long ticket se rend aussi en parties, une par demande (maskedParts()): l'image est alors coupee entre deux articles
 * (CourseReceiptParts), sans chevauchement d'une partie a l'autre.
 *
 * Quand une partie est ecartee (un morceau, une page) et une autre rendue, « text » porte le texte des seules parties
 * rendues: c'est lui que l'appelant envoie, a la place du texte lu sur le fichier entier. Sinon « text » est null.
 *
 * Une image trop grande pour la memoire de PHP est d'abord reduite, puis jugee par la meme regle.
 *
 * Une image dont le bandeau ne peut pas etre dessine est ecartee aussi: elle n'est jamais rendue sans lui.
 *
 * Pour un PDF qui porte deja son texte, aucune image n'est produite: chaque page est jugee sur ses mots (isReceiptText()),
 * et « text » porte celui des pages gardees quand une autre est ecartee.
 */
final class CourseReceiptImageMasker
{
    private const MAX_WIDTH = 1200;
    private const STRIP_HEIGHT = 1500;
    private const STRIP_OVERLAP = 80;
    private const MAX_STRIPS = 8;
    private const PADDING = 6;
    /** Lignes gardees d'un morceau a l'autre: davantage que le plus long bloc personnel (celui d'une carte bancaire). */
    private const LINES_ABOVE = 30;

    /** Mots propres aux tickets, differents, a partir desquels un texte est celui d'un ticket. */
    private const RECEIPT_WORDS_MIN = 4;
    /**
     * Mots propres aux tickets, en francais et en allemand, et le mot sous lequel chacun est compte: un singulier et son
     * pluriel n'en font qu'un. Les mots de politesse et les mots courants d'une lettre n'y sont pas.
     */
    private const OWN_WORDS = [
        'total' => 'total', 'ttc' => 'ttc', 'tva' => 'tva', 'eur' => 'eur', 'euro' => 'eur', 'euros' => 'eur',
        'carte' => 'carte', 'bancaire' => 'bancaire', 'ticket' => 'ticket', 'montant' => 'montant', 'article' => 'article',
        'articles' => 'article', 'client' => 'client', 'magasin' => 'magasin', 'payer' => 'payer', 'payé' => 'payer',
        'paye' => 'payer', 'remise' => 'remise', 'remises' => 'remise', 'caisse' => 'caisse', 'siret' => 'siret',
        'facture' => 'facture', 'commande' => 'commande', 'prix' => 'prix', 'quantité' => 'quantité',
        'quantite' => 'quantité', 'summe' => 'summe', 'mwst' => 'mwst', 'betrag' => 'betrag', 'datum' => 'datum',
        'netto' => 'netto', 'brutto' => 'brutto', 'kunde' => 'kunde', 'kunden' => 'kunde', 'kundenbeleg' => 'kunde',
        'beleg' => 'beleg', 'einkauf' => 'einkauf', 'steuer' => 'steuer', 'gegeben' => 'gegeben', 'zahlen' => 'zahlen',
        'filiale' => 'filiale',
    ];
    /** Un mot lu avec certitude: au moins trois lettres ou chiffres, et cette confiance de Tesseract. */
    private const CONFIDENCE_MIN = 60;
    private const LEGIBLE_SHARE_MIN = 0.5;
    /** Mots lus avec certitude a partir desquels une image ecartee l'est faute de mots de ticket, et non de nettete. */
    private const WELL_READ_MIN = 10;
    /** Lignes de ce genre dans un morceau fait d'articles: au moins ce nombre, et cette part de ses lignes. */
    private const PRICED_LINES_MIN = 3;
    private const PRICED_SHARE_MIN = 1 / 3;
    /**
     * Angles essayes, dans l'ordre: l'image telle qu'elle est, puis a l'envers, puis couchee d'un cote et de l'autre.
     */
    private const ANGLES = [0, 180, 90, 270];
    /** Pente des lignes, en degres, a partir de laquelle l'image est redressee avant d'etre relue. */
    private const TILT_MIN = 1.5;
    private const TILT_MAX = 25.0;
    /** Points d'une image a tourner, au plus: trois copies ouvertes tiennent alors dans la memoire de PHP. */
    private const TURNED_PIXELS_MAX = 9_000_000;

    /** Points d'une image a tourner quand la memoire manque, au moins: en dessous, un ticket se lit mal. */
    private const TURNED_PIXELS_MIN = 3_000_000;

    /** Points d'une image trop grande, une fois reduite. */
    private const REDUCED_PIXELS = 6_000_000;

    /** Raisons pour lesquelles une image, ou une partie, est ecartee. */
    public const REASON_ILLEGIBLE = 'illisible';
    public const REASON_NO_RECEIPT_WORDS = 'mots de ticket absents';
    public const REASON_FORMAT = 'format';
    public const REASON_TOO_LARGE = 'trop grande';
    public const REASON_INCOMPLETE = 'incomplete';
    public const REASON_TOO_LONG = 'trop longue';
    public const REASON_UNPREPARED = 'non preparee';

    /** @var list<string> raison de chaque page ou morceau ecarte pendant l'appel en cours */
    private array $refusals = [];

    /** Vrai quand la memoire a manque pour tourner la derniere image lue. */
    private bool $cramped = false;

    /** Pages ou morceaux dont rien n'est rendu, pendant l'appel en cours. */
    private int $dropped = 0;

    /** @var list<string> texte de chaque page ou morceau rendu pendant l'appel en cours */
    private array $texts = [];

    /** Vrai quand l'appel en cours demande un ticket coupe en parties. */
    private bool $split = false;

    /** @var list<list<int>> partie de chaque ligne des textes rendus, pendant l'appel en cours */
    private array $numbers = [];

    /** @var list<list<string>> lignes des parties ecartees au-dessus de chaque texte rendu: elles peuvent annoncer un nom */
    private array $leads = [];

    /** @var list<string> lignes des parties ecartees depuis le dernier texte rendu */
    private array $refusedLines = [];

    /** @var list<string> dernieres lignes lues avant le morceau ou la page en cours: l'annonce d'un nom peut y etre */
    private array $above = [];

    /** @var array{number: int, lines: list<string>, strips: int} partie en cours: son numero, ses lignes et ses bandes, d'une page ou d'un morceau a l'autre */
    private array $open = ['number' => 0, 'lines' => [], 'strips' => 0];

    public function __construct(
        private readonly ImageTextExtractor $imageExtractor,
        private readonly PdfTextExtractor $pdfExtractor,
        private readonly CourseReceiptRedactor $redactor,
    ) {
    }

    /**
     * La meme image masquee, coupee en parties quand le ticket est trop long pour une seule demande.
     *
     * @return array{images: list<array{mediaType:string, data:string}>, refused: int, reasons: list<string>, text: ?string, parts: list<array{images: list<array{mediaType:string, data:string}>, text: string}>} les cles de
     *         maskedImages(), et les parties, de haut en bas: leurs bandes et leur texte sans les lignes personnelles; aucune
     *         partie quand le ticket se lit en une demande
     */
    public function maskedParts(string $filePath, string $mimeType, string $extension): array
    {
        $this->split = true;
        try {
            return $this->masked($filePath, $mimeType, $extension);
        } finally {
            $this->split = false;
        }
    }

    /**
     * @return array{images: list<array{mediaType:string, data:string}>, refused: int, reasons: list<string>, text: ?string} bandes de l'image
     *         masquee, de haut en bas, en base64; nombre de pages ou morceaux ecartes; leurs raisons (REASON_*), sans
     *         repetition; et le texte des parties rendues, sans ses lignes personnelles, null quand aucune n'est ecartee ou que rien n'est rendu
     */
    public function maskedImages(string $filePath, string $mimeType, string $extension): array
    {
        return array_diff_key($this->masked($filePath, $mimeType, $extension), ['parts' => true]);
    }

    /** @return array{images: list<array{mediaType:string, data:string}>, refused: int, reasons: list<string>, text: ?string, parts: list<array{images: list<array{mediaType:string, data:string}>, text: string}>} */
    private function masked(string $filePath, string $mimeType, string $extension): array
    {
        $this->refusals = $this->texts = $this->numbers = $this->above = $this->leads = $this->refusedLines = [];
        $this->dropped = 0;
        $this->open = ['number' => 0, 'lines' => [], 'strips' => 0];
        if ($this->pdfExtractor->supports($mimeType, $extension)) {
            if ($this->pdfExtractor->hasNativeText($filePath)) {
                return $this->nativeText($this->pdfExtractor->nativePages($filePath));
            }
            if (!function_exists('imagecreatefromstring')) {
                return $this->refuse(self::REASON_UNPREPARED);
            }

            return $this->result($this->pdfExtractor->withPageImages($filePath, function (array $pages): array {
                $strips = [];
                foreach ($pages as $page) {
                    $strips = [...$strips, ...$this->maskPage($page)];
                }

                return $strips;
            }));
        }
        if (!$this->imageExtractor->supports($mimeType, $extension)) {
            return str_starts_with($mimeType, 'image/') ? $this->refuse(self::REASON_FORMAT) : $this->result([]);
        }
        if (!function_exists('imagecreatefromstring')) {
            return $this->refuse(self::REASON_UNPREPARED);
        }

        return $this->result($this->maskPage($filePath));
    }

    /**
     * Pages d'un PDF qui porte son texte: une page ou manquent les mots d'un ticket est ecartee.
     *
     * @param list<string> $pages
     *
     * @return array{images: list<array{mediaType:string, data:string}>, refused: int, reasons: list<string>, text: ?string, parts: list<array{images: list<array{mediaType:string, data:string}>, text: string}>}
     */
    private function nativeText(array $pages): array
    {
        $kept = array_values(array_filter($pages, self::isReceiptText(...)));
        $refused = count($pages) - count($kept);
        // Le document entier est nettoye d'un coup: ce qui rend une ligne personnelle peut etre sur une page ecartee.
        $lines = array_map(CourseReceiptParts::lines(...), $pages);
        $clean = $this->redactor->cleanLines(array_merge(...$lines));
        $texts = [];
        $from = 0;
        foreach ($pages as $rank => $page) {
            if (self::isReceiptText($page)) {
                $texts[] = self::joined(array_slice($clean, $from, count($lines[$rank])));
            }
            $from += count($lines[$rank]);
        }

        return ['images' => [], 'refused' => $refused, 'reasons' => $refused > 0 ? [self::REASON_NO_RECEIPT_WORDS] : [], 'text' => $refused > 0 && $kept !== [] ? implode("\n\n", $texts) : null, 'parts' => []];
    }

    /** @param list<?string> $clean lignes rendues par CourseReceiptRedactor::cleanLines() */
    private static function joined(array $clean): string
    {
        return implode("\n", array_filter($clean, static fn (?string $line): bool => $line !== null));
    }

    /**
     * Lignes des textes rendus, mises bout a bout, sans ce qu'elles ont de personnel; null pour une ligne retiree. Les
     * lignes des parties ecartees sont lues avec elles.
     *
     * @return list<?string>
     */
    private function cleanLines(): array
    {
        $lines = $rendered = [];
        foreach ($this->texts as $rank => $text) {
            $own = CourseReceiptParts::lines($text);
            $lead = $this->leads[$rank] ?? [];
            array_push($lines, ...$lead, ...$own);
            array_push($rendered, ...array_fill(0, count($lead), false), ...array_fill(0, count($own), true));
        }

        return array_values(array_filter($this->redactor->cleanLines($lines), static fn (int $index): bool => $rendered[$index], \ARRAY_FILTER_USE_KEY));
    }

    /**
     * Mots propres aux tickets qu'un texte porte, chacun une seule fois.
     *
     * @return list<string>
     */
    public static function receiptWords(string $text): array
    {
        $found = [];
        foreach (preg_split('/\s+/u', $text) ?: [] as $word) {
            $own = self::ownWord($word);
            if ($own !== null) {
                $found[$own] = true;
            }
        }

        return array_keys($found);
    }

    private static function ownWord(string $word): ?string
    {
        return self::OWN_WORDS[mb_strtolower((string) preg_replace('/^\W+|\W+$/u', '', $word))] ?? null;
    }

    /** Vrai quand un texte porte assez de mots propres aux tickets: la regle des images, sans le niveau de certitude de la lecture optique. */
    public static function isReceiptText(string $text): bool
    {
        return count(self::receiptWords($text)) >= self::RECEIPT_WORDS_MIN;
    }

    /**
     * @param list<array{mediaType:string, data:string, part:int}> $strips
     *
     * @return array{images: list<array{mediaType:string, data:string}>, refused: int, reasons: list<string>, text: ?string, parts: list<array{images: list<array{mediaType:string, data:string}>, text: string}>}
     */
    private function result(array $strips): array
    {
        $parts = $this->parts($strips);
        $strips = array_map(self::image(...), $strips);
        foreach ($parts !== [] ? array_column($parts, 'images') : [$strips] as $images) {
            if (count($images) > self::MAX_STRIPS) {
                $this->refusals[] = self::REASON_TOO_LONG;
            }
        }
        $parts = array_map(static fn (array $part): array => ['images' => array_slice($part['images'], 0, self::MAX_STRIPS)] + $part, $parts);

        return ['images' => array_slice($strips, 0, self::MAX_STRIPS), 'refused' => count($this->refusals), 'reasons' => array_values(array_unique($this->refusals)), 'text' => $strips !== [] && $this->dropped > 0 ? self::joined($this->cleanLines()) : null, 'parts' => $parts];
    }

    /**
     * @param array{mediaType:string, data:string, part:int} $strip
     *
     * @return array{mediaType:string, data:string}
     */
    private static function image(array $strip): array
    {
        return ['mediaType' => $strip['mediaType'], 'data' => $strip['data']];
    }

    /**
     * Bandes et lignes rendues, reunies par partie. Une petite derniere partie rejoint la precedente.
     *
     * @param list<array{mediaType:string, data:string, part:int}> $strips
     *
     * @return list<array{images: list<array{mediaType:string, data:string}>, text: string}> vide pour une seule partie
     */
    private function parts(array $strips): array
    {
        if (!$this->split || $strips === []) {
            return [];
        }
        $images = $texts = [];
        foreach ($strips as $strip) {
            $images[$strip['part']][] = self::image($strip);
        }
        // Le ticket entier est nettoye d'un coup: ce qui rend une ligne personnelle peut etre dans la partie d'avant.
        $clean = $this->cleanLines();
        foreach (array_merge(...$this->numbers) as $index => $number) {
            if (($clean[$index] ?? null) !== null) {
                $texts[$number][] = $clean[$index];
            }
        }
        $parts = [];
        foreach ($images as $number => $own) {
            $parts[] = ['images' => $own, 'text' => implode("
", $texts[$number] ?? [])];
        }
        $last = count($parts) - 1;
        if ($last > 0 && count($parts[$last - 1]['images']) + count($parts[$last]['images']) <= self::MAX_STRIPS
            && CourseReceiptParts::joinsPrevious(CourseReceiptParts::size($parts[$last - 1]['text']), CourseReceiptParts::size($parts[$last]['text']), $last === 1)) {
            $tail = array_pop($parts);
            $parts[$last - 1] = ['images' => [...$parts[$last - 1]['images'], ...$tail['images']], 'text' => $parts[$last - 1]['text'] . "
" . $tail['text']];
        }

        return count($parts) > 1 ? $parts : [];
    }

    /** @return array{images: list<array{mediaType:string, data:string}>, refused: int, reasons: list<string>, text: ?string, parts: list<array{images: list<array{mediaType:string, data:string}>, text: string}>} */
    private function refuse(string $reason): array
    {
        $this->refusals[] = $reason;

        return $this->result([]);
    }

    /**
     * Une page: quand elle montre un long ticket coupe en deux morceaux poses cote a cote, chaque
     * morceau est prepare a part et donne dans l'ordre de lecture (gauche, puis droite), pour que le
     * ticket se lise de haut en bas comme s'il n'avait pas ete coupe.
     *
     * @return list<array{mediaType:string, data:string, part:int}>
     */
    private function maskPage(string $imagePath): array
    {
        $kept = count($this->texts);
        $dropped = $this->dropped;
        $open = $this->open;
        $strips = $this->pageStrips($imagePath);
        if ($strips === []) {
            // Rien n'est rendu de cette page: elle compte comme ecartee, et aucun de ses textes n'est garde.
            $own = array_map(fn (int $rank): array => [...$this->leads[$rank] ?? [], ...CourseReceiptParts::lines($this->texts[$rank])], array_keys(array_slice($this->texts, $kept, null, true)));
            $this->refusedLines = [...array_merge([], ...$own), ...$this->refusedLines];
            $this->texts = array_slice($this->texts, 0, $kept);
            $this->leads = array_slice($this->leads, 0, $kept);
            $this->numbers = array_slice($this->numbers, 0, $kept);
            $this->open = $open;
            $this->dropped = $dropped + 1;
        }

        return $strips;
    }

    /** @return list<array{mediaType:string, data:string, part:int}> */
    private function pageStrips(string $imagePath): array
    {
        $content = (string) @file_get_contents($imagePath);
        if ($content !== '' && !CourseReceiptFilePreparer::isKnownImage($content)) {
            $this->refusals[] = self::REASON_FORMAT;

            return [];
        }
        if (CourseReceiptFilePreparer::isIncomplete($content)) {
            $this->refusals[] = self::REASON_INCOMPLETE;

            return [];
        }
        $reduced = null;
        if (!CourseReceiptFilePreparer::fitsInMemory($content)) {
            $reduced = CourseReceiptFilePreparer::reducedCopy($content, self::REDUCED_PIXELS);
            if ($reduced === null) {
                $this->refusals[] = self::REASON_TOO_LARGE;

                return [];
            }
            $imagePath = $reduced;
        }
        unset($content);
        $pieces = $this->imageExtractor->pieces($imagePath);
        try {
            $parts = [];
            $own = [];
            foreach ($pieces !== [] ? $pieces : [$imagePath] as $piece) {
                $part = $this->maskPiece($piece, count($pieces) > 1, $known, $text, $numbers);
                if ($part !== []) {
                    $parts[] = $part;
                    $own = array_unique([...$own, ...$known]);
                    $this->texts[] = $text;
                    $this->leads[] = $this->refusedLines;
                    $this->refusedLines = [];
                    $this->numbers[] = $numbers;
                } else {
                    array_push($this->refusedLines, ...($text !== '' ? CourseReceiptParts::lines($text) : []));
                    ++$this->dropped;
                }
            }
            // Des morceaux rendus sous condition: la photo entiere n'a pas assez de mots de ticket.
            if ($parts !== [] && count($own) < self::RECEIPT_WORDS_MIN) {
                array_push($this->refusals, ...array_fill(0, count($parts), self::REASON_NO_RECEIPT_WORDS));

                return [];
            }

            return array_merge(...$parts);
        } finally {
            foreach ($reduced !== null ? [...$pieces, $reduced] : $pieces as $temporary) {
                @unlink($temporary);
            }
        }
    }

    /**
     * @param bool     $beside vrai pour un morceau pose a cote d'un autre: une liste d'articles suffit alors, sous condition
     *                         des mots de ticket de la photo entiere
     * @param list<string>|null $known recoit les mots propres aux tickets du morceau, chacun une fois
     * @param string|null $text recoit le texte lu sur le morceau, sans masquage
     * @param list<int>|null $numbers recoit la partie de chaque ligne de ce texte
     *
     * @return list<array{mediaType:string, data:string, part:int}>
     */
    private function maskPiece(string $imagePath, bool $beside, ?array &$known = null, ?string &$text = null, ?array &$numbers = null): array
    {
        $known = [];
        $text = '';
        $numbers = [];
        $content = @file_get_contents($imagePath);
        $image = $content !== false && CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            $this->refusals[] = match (true) {
                $content === false => self::REASON_UNPREPARED,
                !CourseReceiptFilePreparer::fitsInMemory($content) => self::REASON_TOO_LARGE,
                CourseReceiptFilePreparer::isKnownImage($content) => self::REASON_INCOMPLETE,
                default => self::REASON_FORMAT,
            };

            return [];
        }

        // Une image a palette n'a pas toujours de blanc a donner au bandeau. Un fond transparent cache des points que
        // le JPEG rendu montrerait, et que la lecture optique n'a pas vus.
        if (!str_starts_with($content, "\xFF\xD8") || !imageistruecolor($image)) {
            $flat = self::onWhite($image);
            imagedestroy($image);
            if ($flat === null) {
                $this->refusals[] = self::REASON_UNPREPARED;

                return [];
            }
            $image = $flat;
        }

        try {
            try {
                $boxes = $this->uprightBoxes($image, $imagePath, $beside, $wellRead, $refused);
            } catch (\RuntimeException) {
                // Tesseract n'ouvre pas un GIF anime; pour un autre format, c'est le programme qui manque ou qui s'arrete.
                $this->refusals[] = str_starts_with($content, 'GIF8') ? self::REASON_FORMAT : self::REASON_UNPREPARED;

                return [];
            }
            if ($boxes === null) {
                array_push($this->refusedLines, ...$refused);
                $this->above = array_slice([...$this->above, ...$refused], -self::LINES_ABOVE);
                $this->refusals[] = match (true) {
                    $wellRead => self::REASON_NO_RECEIPT_WORDS,
                    $this->cramped => self::REASON_TOO_LARGE,
                    default => self::REASON_ILLEGIBLE,
                };

                return [];
            }
            $known = self::legibility($boxes)[2];
            $texts = array_column($boxes, 'text');
            $text = implode("
", $texts);
            // Le repere d'une ligne personnelle peut etre au bas du morceau ou de la page d'avant (« Client : »).
            $before = count($this->above);
            $lines = [...$this->above, ...$texts];
            $flags = array_slice($this->redactor->personalFlags($lines), $before);
            $hiddenWords = array_slice($this->redactor->hiddenWords($lines), $before);
            $this->above = array_slice($lines, -self::LINES_ABOVE);
            $white = imagecolorallocate($image, 255, 255, 255);
            foreach ($boxes as $index => $box) {
                // Toute la ligne; ou, dans une ligne gardee pour son montant, le seul numero de fidelite.
                $areas = $flags[$index] ? [$box] : array_intersect_key($box['words'], array_flip($hiddenWords[$index]));
                foreach ($areas as $area) {
                    if ($white === false || !self::covers($image, $area, $white)) {
                        $this->refusals[] = self::REASON_UNPREPARED;

                        return [];
                    }
                }
            }

            $width = $read = imagesx($image);
            if ($width > self::MAX_WIDTH) {
                $scaled = imagescale($image, self::MAX_WIDTH);
                if ($scaled !== false) {
                    imagedestroy($image);
                    $image = $scaled;
                }
            }

            $width = imagesx($image);
            $height = imagesy($image);
            // Une partie par demande; les bandes d'une meme partie se chevauchent, jamais celles de deux parties.
            $before = $this->open['number'];
            $sections = $this->sections($boxes, $width / $read, $height, $numbers);
            $strips = [];
            foreach ($sections as [$part, $from, $to]) {
                for ($top = $from; $top < $to; $top += self::STRIP_HEIGHT - self::STRIP_OVERLAP) {
                    $stripHeight = min(self::STRIP_HEIGHT, $to - $top);
                    $strip = $stripHeight === $height ? $image : imagecrop($image, ['x' => 0, 'y' => $top, 'width' => $width, 'height' => $stripHeight]);
                    if ($strip === false) {
                        $this->refusals[] = self::REASON_UNPREPARED;
                        break 2;
                    }
                    ob_start();
                    $written = imagejpeg($strip, null, 85);
                    $jpeg = (string) ob_get_clean();
                    if ($strip !== $image) {
                        imagedestroy($strip);
                    }
                    if (!$written || $jpeg === '') {
                        $this->refusals[] = self::REASON_UNPREPARED;
                        break 2;
                    }
                    $strips[] = ['mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg), 'part' => $part];
                    if ($top + $stripHeight >= $to) {
                        break;
                    }
                }
            }
            $own = count(array_filter($strips, fn (array $strip): bool => $strip['part'] === $this->open['number']));
            $this->open['strips'] = count($sections) > 1 || $sections[0][0] !== $before ? $own : $this->open['strips'] + $own;

            return $strips;
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * Zones de l'image, une par partie du ticket: numero de la partie, haut et bas. La partie en cours continue d'un
     * morceau ou d'une page a l'autre tant qu'elle n'est pas pleine.
     *
     * Une coupure passe au milieu du blanc entre deux lignes lues: il doit exister sur toute la largeur, et ne pas etre
     * plus haut qu'une ligne et demie (une ligne non lue pourrait s'y trouver).
     *
     * @param list<array{text:string, top:int, bottom:int, ...}> $boxes
     * @param float          $scale   reduction de l'image depuis la lecture des lignes
     * @param list<int>|null $numbers recoit la partie de chaque ligne
     *
     * @return non-empty-list<array{int, int, int}>
     */
    private function sections(array $boxes, float $scale, int $height, ?array &$numbers): array
    {
        $number = $this->open['number'];
        $texts = array_column($boxes, 'text');
        $numbers = array_fill(0, count($boxes), $number);
        if (!$this->split || $boxes === []) {
            return [[$number, 0, $height]];
        }
        $count = count($boxes);
        $above = $below = $heights = [];
        for ($index = 0, $reach = 0; $index < $count; ++$index) {
            $above[$index] = $reach;
            $reach = max($reach, $boxes[$index]['bottom']);
            $heights[] = $boxes[$index]['bottom'] - $boxes[$index]['top'];
        }
        for ($index = $count - 1, $reach = \PHP_INT_MAX; $index >= 0; --$index) {
            $reach = $below[$index] = min($reach, $boxes[$index]['top']);
        }
        sort($heights);
        $blank = 1.5 * $heights[intdiv($count, 2)];
        $offset = count($this->open['lines']);
        $starts = CourseReceiptParts::split(
            [...$this->open['lines'], ...$texts],
            static fn (int $line): bool => $line === $offset || ($line > $offset && $below[$line - $offset] > $above[$line - $offset] && $below[$line - $offset] - $above[$line - $offset] <= $blank),
            fn (int $start, int $line): bool => $line >= $offset
                && ($start < $offset ? $this->open['strips'] : 0) + self::stripCount((int) round(($boxes[$line - $offset]['top'] - ($start <= $offset ? 0 : $boxes[$start - $offset]['top'])) * $scale)) >= self::MAX_STRIPS,
            false,
        );

        $sections = [];
        $from = 0;
        foreach (array_slice($starts, 1) as $start) {
            $line = $start - $offset;
            $to = $line === 0 ? 0 : (int) round(($above[$line] + $below[$line]) / 2 * $scale);
            if ($to > $from) {
                $sections[] = [$number, $from, $to];
            }
            $from = $to;
            ++$number;
            for ($index = $line; $index < $count; ++$index) {
                $numbers[$index] = $number;
            }
        }
        $sections[] = [$number, $from, $height];
        $this->open['number'] = $number;
        $this->open['lines'] = array_slice([...$this->open['lines'], ...$texts], $starts[count($starts) - 1]);

        return $sections;
    }

    /** Nombre de bandes d'une image de cette hauteur. */
    private static function stripCount(int $height): int
    {
        return 1 + max(0, (int) ceil(($height - self::STRIP_HEIGHT) / (self::STRIP_HEIGHT - self::STRIP_OVERLAP)));
    }

    /** Copie de l'image en vraies couleurs, sur fond blanc opaque; null quand elle ne peut pas etre faite. */
    private static function onWhite(\GdImage $image): ?\GdImage
    {
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        $white = $flat !== false ? imagecolorallocate($flat, 255, 255, 255) : false;
        if ($flat === false || $white === false || !imagefilledrectangle($flat, 0, 0, imagesx($flat) - 1, imagesy($flat) - 1, $white) || !imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image))) {
            return null;
        }

        return $flat;
    }

    /**
     * Recouvre une zone de blanc, avec une marge. Faux quand le blanc n'y est pas, d'apres les points du milieu et des
     * coins de la zone.
     *
     * @param array{left:int, top:int, right:int, bottom:int, ...} $area
     */
    private static function covers(\GdImage $image, array $area, int $white): bool
    {
        if (!imagefilledrectangle($image, max(0, $area['left'] - self::PADDING), max(0, $area['top'] - self::PADDING), $area['right'] + self::PADDING, $area['bottom'] + self::PADDING, $white)) {
            return false;
        }
        $right = min(imagesx($image) - 1, $area['right']);
        $bottom = min(imagesy($image) - 1, $area['bottom']);
        foreach ([[$area['left'], $area['top']], [$right, $bottom], [intdiv($area['left'] + $right, 2), intdiv($area['top'] + $bottom, 2)]] as [$x, $y]) {
            if ((imagecolorat($image, max(0, $x), max(0, $y)) & 0xFFFFFF) !== 0xFFFFFF) {
                return false;
            }
        }

        return true;
    }

    /**
     * Lignes de l'image dans le premier sens ou elle se lit; l'image est remplacee par sa version tournee dans ce sens.
     * Une image penchee se lit mal vers le bas et sur les bords: elle est redressee d'apres la pente de ses lignes.
     *
     * @return list<array{text:string, left:int, top:int, right:int, bottom:int, words:list<array{left:int, top:int, right:int, bottom:int, text:string, confidence:float}>}>|null null: aucun sens ne se lit
     *
     * @param bool      $beside   vrai: une liste d'articles bien lue convient aussi
     * @param bool|null $wellRead recoit vrai quand les mots se lisent bien dans un sens, mais sans etre ceux d'un ticket
     * @param list<string>|null $refused recoit les lignes du sens qui se lit le mieux, quand aucun ne convient
     */
    private function uprightBoxes(\GdImage &$image, string $imagePath, bool $beside, ?bool &$wellRead = null, ?array &$refused = null): ?array
    {
        $wellRead = false;
        $refused = [];
        $most = 0;
        $this->cramped = false;
        $turned = $straight = null;
        $fits = static fn (array $boxes): bool => self::isLegible($boxes) || ($beside && self::isArticleList($boxes));
        foreach (self::ANGLES as $angle) {
            if ($angle === 0) {
                $boxes = $this->imageExtractor->lineBoxes($imagePath);
                if ($fits($boxes) && abs(self::tilt($boxes)) < self::TILT_MIN) {
                    return $boxes;
                }
                $image = self::reduced($image);
                $turned = $image;
            } else {
                // Les copies du sens precedent rendent leur memoire avant la suivante.
                $turned = $straight = null;
                [$turned, $boxes] = $this->turned($image, $angle);
            }
            $tilt = self::tilt($boxes);
            if ($turned !== null && abs($tilt) >= self::TILT_MIN) {
                [$straight, $straightBoxes] = $this->turned($turned, $tilt);
                if ($straight !== null && abs(self::tilt($straightBoxes)) < self::TILT_MIN && $fits($straightBoxes)) {
                    [$turned, $boxes] = [$straight, $straightBoxes];
                } else {
                    // Une pente qui ne se corrige pas vient d'une lecture faite de mots pris au hasard.
                    $boxes = [];
                }
            }
            if ($turned !== null && $fits($boxes)) {
                $image = $turned;

                return $boxes;
            }
            [$words, $sure] = self::legibility($boxes);
            if ($sure > $most) {
                [$most, $refused] = [$sure, array_column($boxes, 'text')];
            }
            $wellRead = $wellRead || ($sure >= self::WELL_READ_MIN && $sure >= self::LEGIBLE_SHARE_MIN * $words);
        }

        return null;
    }

    private static function reduced(\GdImage $image): \GdImage
    {
        // En memoire, une image etroite et haute occupe davantage que ses points.
        $pixels = intdiv(CourseReceiptFilePreparer::imageBytes(imagesx($image), imagesy($image)), 4);
        // Deux copies s'ouvrent a cote de l'image, tournee puis redressee, et imagepng() en tient une de plus en memoire.
        $room = CourseReceiptFilePreparer::freeRoom();
        $most = $room === null ? self::TURNED_PIXELS_MAX : min(self::TURNED_PIXELS_MAX, max(self::TURNED_PIXELS_MIN, intdiv($room + $pixels * 4, 16)));
        $width = max(1, (int) (imagesx($image) * sqrt($most / $pixels)));
        $reduced = $pixels > $most && CourseReceiptFilePreparer::hasRoomFor($width, (int) ceil($width * imagesy($image) / imagesx($image))) ? imagescale($image, $width) : false;

        return $reduced !== false ? $reduced : $image;
    }

    /**
     * Image tournee, sur fond blanc, et lignes qui y sont lues; aucune quand la memoire ne permet pas de la tourner.
     *
     * @return array{\GdImage|null, list<array{text:string, left:int, top:int, right:int, bottom:int, words:list<array{left:int, top:int, right:int, bottom:int, text:string, confidence:float}>}>}
     */
    private function turned(\GdImage $image, float $angle): array
    {
        $turn = deg2rad($angle);
        [$width, $height] = [imagesx($image), imagesy($image)];
        // La copie tournee, puis autant de place: imagepng() tient toutes les lignes de l'image en memoire.
        $size = [(int) ceil(abs($width * cos($turn)) + abs($height * sin($turn))) + 2, (int) ceil(abs($width * sin($turn)) + abs($height * cos($turn))) + 2];
        if (!CourseReceiptFilePreparer::hasRoomFor(...$size, copies: 2)) {
            $this->cramped = true;

            return [null, []];
        }
        $turned = imagerotate($image, $angle, (int) imagecolorallocate($image, 255, 255, 255));
        $path = $turned !== false ? @tempnam(sys_get_temp_dir(), 'course_sens_') : false;
        if ($turned === false || $path === false) {
            return [null, []];
        }
        try {
            imagepng($turned, $path, 1);

            return [$turned, $this->imageExtractor->lineBoxes($path)];
        } finally {
            @unlink($path);
        }
    }

    /**
     * Pente des lignes en degres, positive quand elles descendent vers la droite: mediane des lignes assez longues, du
     * milieu de leur premier mot au milieu du dernier. 0 quand trop peu de lignes se mesurent.
     *
     * @param list<array{left:int, right:int, top:int, bottom:int, words:list<array{left:int, top:int, right:int, bottom:int, ...}>, ...}> $boxes
     */
    private static function tilt(array $boxes): float
    {
        $slopes = [];
        foreach ($boxes as $box) {
            $first = $box['words'][0];
            $last = $box['words'][count($box['words']) - 1];
            $run = ($last['left'] + $last['right'] - $first['left'] - $first['right']) / 2;
            $height = max(1, min(array_map(static fn (array $word): int => $word['bottom'] - $word['top'], $box['words'])));
            if ($run >= 4 * $height) {
                $slopes[] = rad2deg(atan2(($last['top'] + $last['bottom'] - $first['top'] - $first['bottom']) / 2, $run));
            }
        }
        if (count($slopes) < 3) {
            return 0.0;
        }
        sort($slopes);
        $median = $slopes[intdiv(count($slopes), 2)];

        return abs($median) <= self::TILT_MAX ? $median : 0.0;
    }

    /**
     * Vrai quand la lecture optique a effectivement lu un ticket: assez de mots de ticket (une image couchee ou a
     * l'envers n'en donne presque aucun), et une part suffisante de mots lus avec certitude (une image floue ou penchee
     * n'en donne que quelques-uns).
     *
     * @param list<array{words:list<array{text:string, confidence:float, ...}>, ...}> $boxes
     */
    private static function isLegible(array $boxes): bool
    {
        [$words, $sure, $known] = self::legibility($boxes);

        return count($known) >= self::RECEIPT_WORDS_MIN && $sure >= self::LEGIBLE_SHARE_MIN * $words;
    }

    /**
     * Vrai pour une suite d'articles bien lue: assez de mots lus avec certitude, en nombre et en part, et assez de lignes
     * qui finissent par un prix.
     *
     * @param list<array{text:string, words:list<array{text:string, confidence:float, ...}>, ...}> $boxes
     */
    private static function isArticleList(array $boxes): bool
    {
        [$words, $sure] = self::legibility($boxes);
        $priced = count(preg_grep(CourseReceiptParts::PRICED_LINE, array_column($boxes, 'text')) ?: []);

        return $sure >= self::WELL_READ_MIN && $sure >= self::LEGIBLE_SHARE_MIN * $words
            && $priced >= self::PRICED_LINES_MIN && $priced >= self::PRICED_SHARE_MIN * count($boxes);
    }

    /**
     * @param list<array{words:list<array{text:string, confidence:float, ...}>, ...}> $boxes
     *
     * @return array{int, int, list<string>} mots d'au moins trois signes, mots lus avec certitude parmi eux, et mots propres
     *         aux tickets lus avec certitude, chacun une fois
     */
    private static function legibility(array $boxes): array
    {
        $words = $sure = 0;
        $known = [];
        foreach ($boxes as $box) {
            foreach ($box['words'] as $word) {
                if (mb_strlen($word['text']) < 3) {
                    continue;
                }
                ++$words;
                if ($word['confidence'] < self::CONFIDENCE_MIN || preg_match('/^[^\p{L}\d]*[\p{L}\d][\p{L}\d.,:;*%€()\/\-]+[^\p{L}\d]*$/u', $word['text']) !== 1) {
                    continue;
                }
                ++$sure;
                $own = self::ownWord($word['text']);
                if ($own !== null) {
                    $known[$own] = true;
                }
            }
        }

        return [$words, $sure, array_keys($known)];
    }
}
