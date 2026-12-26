<?php

namespace App\Service\Course;

use App\Entity\CourseAttachment;
use App\Entity\CourseReceipt;
use App\Repository\CourseAttachmentRepository;
use App\Service\BankEncryptionService;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Affichage du ticket pendant la relecture: l'image du fichier importe (photo, ou page d'un PDF), et la position de
 * chaque ligne du ticket sur cette image.
 *
 * L'image servie et les positions viennent du meme fichier, dans le meme repere: l'une et l'autre sont prises sur
 * l'image remise a l'endroit (CourseReceiptFilePreparer::upright()), et les positions sont des fractions de sa
 * largeur et de sa hauteur.
 *
 * Les positions sont retrouvees en relisant l'image (Tesseract), puis en rapprochant chaque libelle du
 * ticket de la ligne lue qui lui ressemble le plus, dans l'ordre du ticket. Le resultat est garde en cache
 * (des nombres seulement, jamais le texte du ticket); rien n'est ecrit en base.
 */
final class CourseReceiptViewer
{
    /** Largeur maximale de l'image servie, en points, et nombre maximal de points (2200 x 2200). */
    private const MAX_SIDE = 2200;
    private const MAX_PIXELS = 4840000;
    /**
     * Resolution d'une page de PDF montree a l'ecran: assez pour lire un ticket, bien plus rapide que celle de la
     * lecture.
     */
    private const DISPLAY_RESOLUTION = 150;
    /** Ressemblance minimale (en pour cent) entre un libelle et une ligne lue pour les rapprocher. */
    private const MIN_SCORE = 62.0;
    /** Delai, en secondes, avant de retenter une lecture qui a echoue. */
    private const RETRY_AFTER = 900;
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    public function __construct(
        private readonly CourseAttachmentRepository $attachments,
        private readonly CourseAttachmentManager $attachmentManager,
        private readonly ImageTextExtractor $imageExtractor,
        private readonly PdfTextExtractor $pdfExtractor,
        private readonly CacheInterface $cache,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /** Le fichier du ticket qui peut se montrer en image (photo ou PDF), ou null. */
    public function attachment(CourseReceipt $receipt): ?CourseAttachment
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        foreach ($this->attachments->findActiveForReceipt($receipt) as $attachment) {
            // Un fichier absent du disque n'a rien a montrer: ni cadre vide, ni adresse d'image en erreur.
            if ((in_array($attachment->getMimeType(), self::IMAGE_TYPES, true) || $attachment->getMimeType() === 'application/pdf') && $this->attachmentManager->isAvailable($attachment)) {
                return $attachment;
            }
        }

        return null;
    }

    /**
     * Pages et positions des lignes d'un ticket tel qu'il est en base.
     *
     * Appele par l'ecran de relecture, et a l'avance par la file (App\Message\Course\PrepareReceiptView): les deux
     * tombent sur la meme entree du cache.
     *
     * @return array{pages: int, boxes: list<array{page: int, x: float, y: float, w: float, h: float}|null>}
     */
    public function layoutOf(CourseReceipt $receipt): array
    {
        $labels = [];
        foreach ($receipt->getLines() as $line) {
            $labels[] = (string) $this->encryption->decrypt($line->getEncryptedRawLabel());
        }

        return $this->layout($receipt, $labels);
    }

    /**
     * Nombre de pages qui se montrent, et position de chaque ligne (dans l'ordre des libelles donnes).
     *
     * Ne leve jamais d'erreur: sans lecture optique, l'image reste montree sans surbrillance.
     *
     * @param list<string> $labels libelles des lignes du ticket, dans l'ordre
     * @return array{pages: int, boxes: list<array{page: int, x: float, y: float, w: float, h: float}|null>}
     */
    public function layout(CourseReceipt $receipt, array $labels): array
    {
        $none = ['pages' => 0, 'boxes' => array_fill(0, count($labels), null)];
        $attachment = $this->attachment($receipt);
        if ($attachment === null) {
            return $none;
        }
        $key = 'course_viewer3_' . $attachment->getPublicId() . '_' . sha1($attachment->getContentHash() . '|' . implode("\n", $labels));
        try {
            return $this->cache->get($key, function (ItemInterface $item) use ($attachment, $labels, $none): array {
                try {
                    $read = $this->read($attachment);
                } catch (\Throwable) {
                    // Fichier illisible, ou PDF sans Ghostscript: rien a montrer. Pas de nouvel essai a chaque
                    // affichage.
                    $item->expiresAfter(self::RETRY_AFTER);

                    return ['pages' => $attachment->getMimeType() === 'application/pdf' ? 0 : 1, 'boxes' => $none['boxes']];
                }
                if (!$read['located']) {
                    // Lecture optique indisponible: l'image est montree sans surbrillance, et la lecture est retentee
                    // plus tard.
                    $item->expiresAfter(self::RETRY_AFTER);
                }

                return ['pages' => $read['pages'], 'boxes' => self::match($labels, $read['lines'])];
            });
        } catch (\Throwable) {
            return $none;
        }
    }

    /**
     * La page demandee en JPEG, ou null (page inconnue, image illisible, PDF sans Ghostscript). Une image trop grande pour
     * etre reduite en memoire est rendue telle qu'elle est gardee.
     */
    public function image(CourseReceipt $receipt, int $page): ?string
    {
        $attachment = $this->attachment($receipt);
        if ($attachment === null || $page < 1) {
            return null;
        }
        $path = null;
        try {
            if ($attachment->getMimeType() !== 'application/pdf') {
                $content = $page === 1 ? $this->attachmentManager->content($attachment) : '';

                return $content === '' || (!CourseReceiptFilePreparer::fitsInMemory($content) && CourseReceiptFilePreparer::isKnownImage($content)) ? ($content ?: null) : self::jpeg($content);
            }
            $path = $this->attachmentManager->temporaryCopy($attachment);
            // Seule la page demandee est convertie, a la resolution de l'ecran. Une page tres grande (long ticket
            // numerique mis en page sur une feuille immense) est reconvertie une fois, a la resolution qui la fait
            // tenir dans les bornes de l'image servie: elle ne serait sinon pas ouvrable en memoire.
            $resolution = self::DISPLAY_RESOLUTION;
            for ($attempt = 0; $attempt < 2; ++$attempt) {
                $result = $this->pdfExtractor->withPageImages($path, static function (array $pages): array {
                    $file = $pages[0] ?? null;
                    $size = $file !== null ? @getimagesize($file) : false;
                    if ($size === false || $size[0] < 1 || $size[1] < 1) {
                        return ['jpeg' => null, 'size' => null];
                    }
                    if ($size[0] > self::MAX_SIDE || $size[0] * $size[1] > self::MAX_PIXELS) {
                        return ['jpeg' => null, 'size' => [$size[0], $size[1]]];
                    }
                    $content = @file_get_contents($file);

                    return ['jpeg' => $content !== false ? self::jpeg($content) : null, 'size' => null];
                }, $resolution, $page);
                if ($result['size'] === null) {
                    return $result['jpeg'];
                }
                [$width, $height] = $result['size'];
                $resolution = max(36, (int) floor($resolution * min(self::MAX_SIDE / $width, sqrt(self::MAX_PIXELS / ($width * $height)))));
            }

            return null;
        } catch (\Throwable) {
            return null;
        } finally {
            if ($path !== null) {
                @unlink($path);
            }
        }
    }

    /**
     * Lignes lues sur chaque page, dans l'ordre de lecture, en fractions de la page.
     *
     * @return array{pages: int, located: bool, lines: list<array{text: string, page: int, x: float, y: float, w: float, h: float}>}
     *               located: faux quand la lecture optique n'a pas pu se faire (les pages restent montrees)
     */
    private function read(CourseAttachment $attachment): array
    {
        $path = $this->attachmentManager->temporaryCopy($attachment);
        try {
            $reader = function (array $pages): array {
                $lines = [];
                $located = true;
                foreach (array_values($pages) as $index => $pagePath) {
                    try {
                        $lines = [...$lines, ...$this->readPage($pagePath, $index + 1)];
                    } catch (\Throwable) {
                        $located = false;
                    }
                }

                return ['pages' => count($pages), 'located' => $located, 'lines' => $lines];
            };

            return $attachment->getMimeType() !== 'application/pdf' ? $reader([$path]) : $this->pdfExtractor->withPageImages($path, $reader);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return list<array{text: string, page: int, x: float, y: float, w: float, h: float}>
     */
    private function readPage(string $imagePath, int $page): array
    {
        $size = @getimagesize($imagePath);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return [];
        }
        [$width, $height] = [$size[0], $size[1]];
        // Un long ticket coupe en deux morceaux poses cote a cote se lit morceau par morceau, gauche puis droite.
        $pieces = $this->imageExtractor->piecesWithOffsets($imagePath);
        $parts = $pieces !== [] ? $pieces : [['path' => $imagePath, 'left' => 0]];
        $lines = [];
        try {
            foreach ($parts as $part) {
                foreach ($this->imageExtractor->lineBoxes($part['path']) as $box) {
                    $lines[] = [
                        'text' => $box['text'],
                        'page' => $page,
                        'x' => round(max(0, $box['left'] + $part['left']) / $width, 4),
                        'y' => round(max(0, $box['top']) / $height, 4),
                        'w' => round(min($width, $box['right'] - $box['left']) / $width, 4),
                        'h' => round(min($height, $box['bottom'] - $box['top']) / $height, 4),
                    ];
                }
            }
        } finally {
            foreach ($pieces as $piece) {
                @unlink($piece['path']);
            }
        }

        return $lines;
    }

    /**
     * Rapproche chaque libelle de la ligne lue qui lui ressemble, dans l'ordre du ticket: l'ensemble des
     * rapprochements retenu est celui qui ressemble le plus au total, sans jamais croiser deux lignes (deux
     * lignes au meme libelle prennent ainsi deux lignes differentes de l'image, et un libelle repete plus bas
     * dans un recapitulatif des remises n'attire pas a lui la suite du ticket).
     *
     * @param list<string>                                                                            $labels
     * @param list<array{text: string, page: int, x: float, y: float, w: float, h: float}> $lines
     * @return list<array{page: int, x: float, y: float, w: float, h: float}|null>
     */
    public static function match(array $labels, array $lines): array
    {
        $labelCount = count($labels);
        $lineCount = count($lines);
        $needles = array_map(static fn (string $label): string => CourseChains::fold($label), $labels);
        $folded = array_map(static fn (array $line): string => CourseChains::fold($line['text']), $lines);

        // Ce que gagne chaque rapprochement possible (0: trop peu ressemblant pour etre retenu).
        $gain = [];
        foreach ($needles as $i => $needle) {
            foreach ($folded as $j => $hay) {
                $gain[$i][$j] = max(0.0, self::score($needle, $hay) - self::MIN_SCORE);
            }
        }
        // Meilleur total pour les i premiers libelles et les j premieres lignes lues.
        $best = array_fill(0, $labelCount + 1, array_fill(0, $lineCount + 1, 0.0));
        for ($i = 1; $i <= $labelCount; ++$i) {
            for ($j = 1; $j <= $lineCount; ++$j) {
                $best[$i][$j] = max($best[$i - 1][$j], $best[$i][$j - 1]);
                if ($gain[$i - 1][$j - 1] > 0 && $best[$i - 1][$j - 1] + $gain[$i - 1][$j - 1] > $best[$i][$j]) {
                    $best[$i][$j] = $best[$i - 1][$j - 1] + $gain[$i - 1][$j - 1];
                }
            }
        }
        // Remontee: quel libelle a pris quelle ligne.
        $boxes = array_fill(0, $labelCount, null);
        for ($i = $labelCount, $j = $lineCount; $i > 0 && $j > 0;) {
            if ($gain[$i - 1][$j - 1] > 0 && abs($best[$i][$j] - ($best[$i - 1][$j - 1] + $gain[$i - 1][$j - 1])) < 1e-9) {
                $line = $lines[$j - 1];
                $boxes[$i - 1] = ['page' => $line['page'], 'x' => $line['x'], 'y' => $line['y'], 'w' => $line['w'], 'h' => $line['h']];
                --$i;
                --$j;
            } elseif ($best[$i][$j - 1] >= $best[$i - 1][$j]) {
                --$j;
            } else {
                --$i;
            }
        }

        return $boxes;
    }

    /**
     * Ressemblance, en pour cent, entre un libelle du ticket et une ligne lue sur l'image (tous deux reduits a leurs
     * lettres et chiffres).
     *
     * Le libelle ouvre la ligne: ce qui suit (quantite, prix, code de TVA) ne compte pas. Un libelle long ecrit sur
     * deux lignes est reconnu a sa premiere ligne.
     */
    private static function score(string $needle, string $hay): float
    {
        if (strlen($needle) < 3 || strlen($hay) < 3) {
            return 0.0;
        }
        if (str_contains($hay, $needle)) {
            return 100.0;
        }
        $head = substr($hay, 0, strlen($needle) + 4);
        $short = min(strlen($needle), strlen($head));
        if ($short < 5 || strlen($head) < 0.4 * strlen($needle)) {
            return 0.0;
        }

        return similar_text($needle, $head) / $short * 100;
    }

    /** L'image en JPEG, a l'endroit et reduite si besoin. */
    private static function jpeg(string $content): ?string
    {
        $image = CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return null;
        }
        $image = CourseReceiptFilePreparer::upright($image, $content);
        try {
            // Largeur et nombre de points bornes, pas le plus long cote: un long ticket numerique garde une
            // largeur lisible au lieu d'etre reduit a une bande etroite.
            $ratio = min(self::MAX_SIDE / imagesx($image), sqrt(self::MAX_PIXELS / (imagesx($image) * imagesy($image))));
            if ($ratio < 1) {
                $scaled = imagescale($image, max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)));
                if ($scaled !== false) {
                    imagedestroy($image);
                    $image = $scaled;
                }
            }
            // Fond blanc sous une image a transparence.
            $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
            if ($flat === false) {
                return null;
            }
            imagefilledrectangle($flat, 0, 0, imagesx($flat) - 1, imagesy($flat) - 1, (int) imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            ob_start();
            imagejpeg($flat, null, 85);
            $jpeg = (string) ob_get_clean();
            imagedestroy($flat);

            return $jpeg !== '' ? $jpeg : null;
        } finally {
            imagedestroy($image);
        }
    }
}
