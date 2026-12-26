<?php

namespace App\Service\Course;

use App\Service\Course\Ai\CourseReceiptImageMasker;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Parser as PdfParser;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\XObject\Form;
use Smalot\PdfParser\XObject\Image;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Lit un PDF page par page.
 *
 * Gere les deux cas: texte natif (facture numerique, extrait directement sans OCR) et PDF image (ticket
 * scanne/photographie) qui est rasterise page par page en appelant directement le binaire Ghostscript (voir
 * GHOSTSCRIPT_BINARY_PATH), puis passe a l'OCR local (ImageTextExtractor).
 *
 * Ghostscript seul est requis pour ce second cas; l'extension PHP Imagick n'est pas utilisee ici (son coder PDF est non
 * fiable sur certains builds Windows).
 */
final class PdfTextExtractor implements CourseTextExtractorInterface, CourseAlternativeTextExtractorInterface
{
    private const MIN_NATIVE_TEXT_LENGTH = 20;
    /** Un montant; les nombres d'une date (« 12.03.2026 ») n'en sont pas un. */
    private const AMOUNT = '/(?<![\d.,\/])\d{1,4}\s?[.,]\s?\d{2}(?![\d\/]|[.,]\d)/u';
    private const RASTER_RESOLUTION = 300;
    /** Points que totalisent les images d'une page a partir desquels elles peuvent porter un ticket; un logo en a moins. */
    private const READABLE_IMAGE = 250_000;
    /** Ligne qui separe deux pages dans le texte d'un PDF. */
    public const PAGE_BREAK = "\f\f";

    /** Duree maximale de la conversion d'un PDF en images, en secondes. */
    private const RASTER_TIMEOUT = 180;

    /** @var array{0: string, 1: array<int, array{text: string, image: int}>}|null dernier fichier ouvert: son empreinte et ses pages */
    private ?array $opened = null;

    public function __construct(
        private readonly ImageTextExtractor $imageExtractor,
        private readonly string $ghostscriptBinaryPath,
    ) {
    }

    public function supports(string $mimeType, string $extension): bool
    {
        return $mimeType === 'application/pdf' || strtolower($extension) === 'pdf';
    }

    public function extract(string $filePath): string
    {
        $native = $this->pageTexts($filePath);
        $images = $this->imagePages($filePath);
        $nativeText = trim(implode("\n\n", array_filter($native)));
        if ($native !== [] && $images === []) {
            return self::joined($native);
        }
        if (self::isReading($nativeText)) {
            // Une page sans texte utile est lue sur son image; les autres gardent leur texte.
            foreach (array_keys($images) as $number) {
                try {
                    $optical = $this->withPageImages($filePath, fn (array $pages): string => implode("\n", array_map($this->imageExtractor->extract(...), $pages)), null, $number);
                } catch (CourseReadingException) {
                    continue;
                }
                $native[$number] = self::better($native[$number], $optical);
            }

            return self::joined($native);
        }

        try {
            return $this->extractViaOcr($filePath);
        } catch (CourseReadingException $refusal) {
            // Sans conversion possible en image, le peu de texte du PDF est rendu: il dit ce qu'est le document.
            if (mb_strlen(trim($nativeText)) >= self::MIN_NATIVE_TEXT_LENGTH) {
                return $nativeText;
            }

            throw $refusal;
        }
    }

    /**
     * Texte porte par chaque page, vide pour une page sans texte.
     *
     * @return array<int, string> numero de page (1 = premiere) => texte; vide quand le PDF ne s'ouvre pas
     */
    private function pageTexts(string $filePath): array
    {
        return array_map(static fn (array $page): string => $page['text'], $this->pages($filePath));
    }

    /**
     * Pages a lire sur leur image, avec le peu de texte qu'elles portent: une page dont le texte ne donne aucune ligne et
     * qui porte une image assez grande pour un ticket. Quand aucune page ne porte de texte utile, toutes le sont.
     *
     * @return array<int, string> numero de page (1 = premiere) => texte porte
     */
    public function imagePages(string $filePath): array
    {
        $pages = $this->pages($filePath);
        $texts = array_map(static fn (array $page): string => $page['text'], $pages);
        if (!self::isReading(implode("\n\n", $texts))) {
            return $texts;
        }

        return array_filter($texts, static fn (string $text, int $number): bool => ($text === '' ? $pages[$number]['image'] > 0 : $pages[$number]['image'] >= self::READABLE_IMAGE)
            && (!self::isReading($text) || (new CourseReceiptParser())->parse($text)->lines === []), \ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<int, array{text: string, image: int}> par numero de page: son texte et le nombre de points de ses images */
    private function pages(string $filePath): array
    {
        if (!class_exists(PdfParser::class)) {
            return [];
        }
        $hash = (string) @md5_file($filePath);
        if ($hash !== '' && ($this->opened[0] ?? null) === $hash) {
            return $this->opened[1];
        }
        $pages = [];
        try {
            foreach (array_values((new PdfParser())->parseFile($filePath)->getPages()) as $rank => $page) {
                $pages[$rank + 1] = ['text' => trim((string) $page?->getText()), 'image' => $page !== null ? self::imageSize($page) : 0];
            }
        } catch (\Throwable) {
            $pages = [];
        }
        $this->opened = [$hash, $pages];

        return $pages;
    }

    /** Points des images qu'une page affiche, celles d'un cadre reutilisable et celles ecrites dans la page comprises. */
    private static function imageSize(Page $page, int $depth = 0): int
    {
        try {
            $contents = $page instanceof Form ? $page : $page->get('Contents');
            $content = '';
            foreach ($contents instanceof ElementArray ? $contents->getContent() : [$contents] as $part) {
                $content .= $part instanceof PDFObject ? $part->getContent() . "\n" : '';
            }
            $size = 0;
            foreach (preg_match_all('/(?<!\S)BI\s(.{1,400}?)\sID\s/s', $content, $inline) > 0 ? $inline[1] : [] as $head) {
                $size += preg_match('~/W(?:idth)?\s+(\d+)~', $head, $width) === 1 && preg_match('~/H(?:eight)?\s+(\d+)~', $head, $height) === 1 ? (int) $width[1] * (int) $height[1] : 1;
            }
            preg_match_all('~/([^\s/<>\[\]()]+)\s+Do(?!\S)~', $content, $shown);
            // Les images d'un document peuvent etre rangees avec l'ensemble de ses pages: seules celles affichees ici comptent.
            $objects = $page->getXObjects();
            for ($parent = $page->get('Parent'), $level = 0; $objects === [] && $parent instanceof PDFObject && $level < 10; $parent = $parent->get('Parent'), ++$level) {
                $resources = $parent->get('Resources');
                $list = $resources instanceof PDFObject || $resources instanceof Header ? $resources->get('XObject') : null;
                $objects = match (true) {
                    $list instanceof Header => $list->getElements(),
                    $list instanceof PDFObject => $list->getHeader()?->getElements() ?? [],
                    default => [],
                };
            }
            foreach (array_unique($shown[1]) as $name) {
                $object = $objects[$name] ?? null;
                $details = $object instanceof Image ? $object->getDetails() : [];
                $size += match (true) {
                    $object instanceof Image => max(1, (int) ($details['Width'] ?? 0) * (int) ($details['Height'] ?? 0)),
                    $object instanceof Form && $depth < 3 => self::imageSize($object, $depth + 1),
                    default => 0,
                };
            }

            return $size;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Le texte lu sur l'image d'une page, sauf quand celui que la page porte dit au moins autant de montants. */
    private static function better(string $native, string $optical): string
    {
        if (trim($optical) === '') {
            return $native;
        }
        $more = preg_match_all(self::AMOUNT, $optical) <=> preg_match_all(self::AMOUNT, $native);

        return $more > 0 || ($more === 0 && !self::isReading($native)) ? $optical : $native;
    }

    /** @param array<int, string> $pages */
    private static function joined(array $pages): string
    {
        return implode("\n" . self::PAGE_BREAK . "\n", str_replace("\f", "\n", $pages));
    }

    /** Vrai quand un texte porte au moins un montant. */
    public static function hasAmount(string $text): bool
    {
        return preg_match(self::AMOUNT, $text) === 1;
    }

    public function alternatives(string $filePath): iterable
    {
        // Un PDF qui porte le texte du ticket n'a pas besoin d'une autre lecture.
        if ($this->hasNativeText($filePath) || trim($this->ghostscriptBinaryPath) === '') {
            return;
        }

        $tempDir = null;
        try {
            [$tempDir, $pages] = $this->rasterize($filePath);
            if (count($pages) === 1) {
                // Une seule page (le cas d'un ticket scanne): chaque relecture n'est faite qu'a la demande.
                yield from $this->imageExtractor->alternatives($pages[0]);

                return;
            }
            $perPage = [];
            // Une page qui porte son texte le garde: seules les autres ont plusieurs lectures.
            $native = $this->pageTexts($filePath);
            $images = $this->imagePages($filePath);
            $ranks = 0;
            foreach ($pages as $rank => $pagePath) {
                if (isset($native[$rank + 1]) && !isset($images[$rank + 1])) {
                    continue;
                }
                foreach ($this->imageExtractor->alternatives($pagePath) as $try => $text) {
                    $perPage[$try][$rank] = $text;
                    $ranks = max($ranks, count($perPage[$try]));
                }
            }
            foreach ($perPage as $texts) {
                if (count($texts) === $ranks) {
                    yield self::joined(array_map(static fn (int $rank): string => $texts[$rank] ?? $native[$rank + 1] ?? '', array_keys($pages)));
                }
            }
        } catch (\Throwable) {
            return;
        } finally {
            if ($tempDir !== null) {
                $this->cleanup($tempDir);
            }
        }
    }

    /**
     * Texte de chaque page d'un PDF qui porte son texte, dans l'ordre; les pages sans texte n'y sont pas.
     *
     * @return list<string>
     */
    public function nativePages(string $filePath): array
    {
        return array_values(array_filter($this->pageTexts($filePath), static fn (string $text): bool => $text !== ''));
    }

    /** Vrai quand chaque page du PDF porte son texte (facture, ticket recu par courriel): il se lit sans image. */
    public function hasNativeText(string $filePath): bool
    {
        return $this->pages($filePath) !== [] && $this->imagePages($filePath) === [];
    }

    /**
     * Vrai quand un texte peut etre celui du ticket: il porte un mot propre aux tickets ou un montant. Le tampon d'une
     * application de numerisation, pose sur l'image, n'en porte pas: les pages sont alors lues sur leur image.
     */
    private static function isReading(string $text): bool
    {
        return mb_strlen(trim($text)) >= self::MIN_NATIVE_TEXT_LENGTH
            && (CourseReceiptImageMasker::receiptWords($text) !== [] || preg_match(self::AMOUNT, $text) === 1);
    }

    /**
     * Convertit les pages d'un PDF en images le temps d'un traitement, puis les supprime.
     *
     * Par defaut toutes les pages, a la resolution de la lecture optique. Pour un simple affichage, une
     * resolution plus basse et une seule page suffisent: la conversion est alors bien plus rapide, et l'image
     * d'un long ticket numerique reste assez petite pour etre ouverte en memoire.
     *
     * @template T
     * @param callable(string[]): T $callback recoit les chemins des images des pages, dans l'ordre
     * @param int|null $resolution points par pouce (null: celle de la lecture optique)
     * @param int|null $onlyPage numero de la seule page a convertir (1 = premiere); le callback ne recoit alors qu'elle
     * @return T
     */
    public function withPageImages(string $filePath, callable $callback, ?int $resolution = null, ?int $onlyPage = null): mixed
    {
        if (trim($this->ghostscriptBinaryPath) === '') {
            throw new CourseReadingException("Ghostscript n'est pas installé : ce PDF ne peut pas être converti en image.");
        }
        [$tempDir, $pages] = $this->rasterize($filePath, $resolution ?? self::RASTER_RESOLUTION, $onlyPage);
        try {
            return $callback($pages);
        } finally {
            $this->cleanup($tempDir);
        }
    }

    private function extractViaOcr(string $filePath): string
    {
        if (trim($this->ghostscriptBinaryPath) === '') {
            throw new CourseReadingException(
                "Ce PDF ne contient pas de texte lisible directement (c'est sans doute un ticket scanné) et " .
                "Ghostscript n'est pas installé sur ce serveur pour le convertir en image. Importez le ticket en photo."
            );
        }

        $tempDir = null;
        try {
            [$tempDir, $pages] = $this->rasterize($filePath);
            $text = [];
            foreach ($pages as $pagePath) {
                $text[] = $this->imageExtractor->extract($pagePath);
            }

            return self::joined($text);
        } finally {
            if ($tempDir !== null) {
                $this->cleanup($tempDir);
            }
        }
    }

    /**
     * Convertit chaque page du PDF en image.
     *
     * @return array{0:string, 1:string[]} dossier temporaire et images des pages, dans l'ordre
     */
    private function rasterize(string $filePath, int $resolution = self::RASTER_RESOLUTION, ?int $onlyPage = null): array
    {
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'course_pdf_' . bin2hex(random_bytes(8));
        if (!mkdir($tempDir) && !is_dir($tempDir)) {
            throw new CourseReadingException("Impossible de créer un dossier temporaire pour convertir ce PDF.");
        }

        try {
            $outputPattern = $tempDir . DIRECTORY_SEPARATOR . 'page_%03d.png';
            $process = new Process([
                $this->ghostscriptBinaryPath,
                '-q',
                '-dQUIET',
                '-dSAFER',
                '-dBATCH',
                '-dNOPAUSE',
                '-dNOPROMPT',
                '-sDEVICE=png16m',
                '-r' . max(36, $resolution),
                ...($onlyPage !== null ? ['-dFirstPage=' . max(1, $onlyPage), '-dLastPage=' . max(1, $onlyPage)] : []),
                '-sOutputFile=' . $outputPattern,
                $filePath,
            ]);
            // Ghostscript a besoin de TEMP/TMP pour son propre fichier de travail interne; certains contextes serveur
            // (ex: process Apache lance manuellement, sans session utilisateur normale) n'ont pas ces variables
            // definies, ce qui fait echouer Ghostscript des le demarrage. Elles sont definies explicitement plutot que
            // de dependre de l'environnement du process parent. 60 secondes ne suffisent pas toujours a une petite
            // machine pour un PDF de quelques pages a 300 points par pouce.
            $process->setTimeout(self::RASTER_TIMEOUT);
            try {
                $process->run(null, ['TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir()]);
            } catch (ProcessTimedOutException) {
                // Le message d'origine recopie toute la ligne de commande: il n'est pas affiche.
                throw new CourseReadingException(sprintf('La conversion de ce PDF en image par Ghostscript a dépassé %d secondes et a été arrêtée. Importez le ticket en photo, ou un PDF de moins de pages.', self::RASTER_TIMEOUT));
            }

            if (!$process->isSuccessful()) {
                throw new CourseReadingException(
                    "Ce PDF ne contient pas de texte lisible directement (c'est sans doute un ticket scanné) et " .
                    "sa conversion en image par Ghostscript a échoué. Importez le ticket en photo.",
                    0,
                    // Pour le journal, pas pour l'ecran (reglage GHOSTSCRIPT_BINARY_PATH).
                    new \RuntimeException('code ' . $process->getExitCode() . ' : ' . mb_substr(trim($process->getErrorOutput()) ?: trim($process->getOutput()), 0, 500)),
                );
            }

            $pages = glob($tempDir . DIRECTORY_SEPARATOR . 'page_*.png') ?: [];
            sort($pages);
            if ($pages === []) {
                throw new CourseReadingException("La conversion Ghostscript n'a produit aucune page image pour ce PDF.");
            }

            return [$tempDir, $pages];
        } catch (\Throwable $e) {
            $this->cleanup($tempDir);

            throw $e;
        }
    }

    private function cleanup(string $tempDir): void
    {
        foreach (glob($tempDir . DIRECTORY_SEPARATOR . '*.png') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($tempDir);
    }
}
