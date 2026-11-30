<?php

namespace App\Service\Course;

use Symfony\Component\Process\Process;
use thiagoalessio\TesseractOCR\TesseractOCR;

/**
 * Lecture optique locale par le binaire Tesseract (aucun appel exterieur). Le binaire et les langues
 * (tesseract-ocr-fra, tesseract-ocr-deu pour les tickets allemands) doivent etre installes sur la
 * machine; voir TESSERACT_BINARY_PATH / TESSERACT_LANGUAGES.
 *
 * Lectures de rechange (voir alternatives()): un long ticket scanne en plusieurs morceaux poses cote a
 * cote est relu colonne par colonne (sinon Tesseract lit les morceaux en travers et melange leurs
 * lignes), puis l'image est relue adoucie, ce qui aide sur les impressions claires ou a gros points.
 */
final class ImageTextExtractor implements CourseTextExtractorInterface, CourseAlternativeTextExtractorInterface
{
    private const SUPPORTED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/tiff'];
    private const SUPPORTED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'tif', 'tiff'];

    /** Langues ajoutees a celles de la configuration quand elles sont installees. */
    private const EXTRA_LANGUAGES = ['deu'];

    /** Largeur de l'image reduite qui sert a chercher les colonnes. */
    private const ANALYSIS_WIDTH = 600;

    /** @var string[]|null */
    private ?array $languages = null;

    public function __construct(
        private readonly string $tesseractBinaryPath,
        private readonly string $tesseractLanguages,
    ) {
    }

    public function supports(string $mimeType, string $extension): bool
    {
        return in_array($mimeType, self::SUPPORTED_MIME_TYPES, true)
            || in_array(strtolower($extension), self::SUPPORTED_EXTENSIONS, true);
    }

    public function extract(string $filePath): string
    {
        if (!class_exists(TesseractOCR::class)) {
            throw new \RuntimeException('La librairie thiagoalessio/tesseract_ocr est manquante.');
        }

        // Un long ticket coupe en deux morceaux poses cote a cote se lit morceau par morceau, le debut
        // (a gauche) puis la suite (a droite): lue d'un trait, l'image melangerait leurs lignes.
        $pieces = $this->pieces($filePath);
        if ($pieces !== []) {
            try {
                return implode("\n", array_map(fn (string $path): string => $this->read($path), $pieces));
            } finally {
                foreach ($pieces as $path) {
                    @unlink($path);
                }
            }
        }

        return $this->read($filePath);
    }

    public function alternatives(string $filePath): iterable
    {
        $columns = $this->columns($filePath);
        if ($columns !== []) {
            try {
                yield implode("\n", array_map(fn (string $path): string => $this->read($path), $columns));
            } finally {
                foreach ($columns as $path) {
                    @unlink($path);
                }
            }
        }

        $softened = $this->softened($filePath);
        if ($softened !== null) {
            try {
                yield $this->read($softened);
            } finally {
                @unlink($softened);
            }
        }
    }

    /**
     * Morceaux d'un long ticket coupe en deux et scanne sur une seule feuille, le debut a gauche et la
     * suite a droite: un fichier temporaire par morceau, dans l'ordre de lecture. Tableau vide quand
     * l'image ne montre qu'un seul morceau. Les fichiers sont a supprimer par l'appelant.
     *
     * @return string[]
     */
    public function pieces(string $filePath): array
    {
        $columns = $this->columns($filePath);
        // Deux morceaux d'un ticket occupent chacun une bonne part de la feuille. Un decoupage en
        // bandes etroites vient d'un ticket seul, imprime clair, dont une marge interieure parait vide.
        $full = (int) (@getimagesize($filePath)[0] ?? 0);
        $wide = array_filter($columns, static fn (string $column): bool => $full > 0 && (int) (@getimagesize($column)[0] ?? 0) >= 0.3 * $full);
        if (count($columns) !== 2 || count($wide) !== 2) {
            foreach ($columns as $column) {
                @unlink($column);
            }

            return [];
        }

        return $columns;
    }

    private function read(string $filePath): string
    {
        try {
            $ocr = new TesseractOCR($filePath);
            $ocr->executable($this->binary());
            // PSM 6 (bloc de texte uniforme): sans cela, Tesseract regroupe le texte par colonnes
            // (tous les libelles, puis tous les prix) des qu'un ticket a un grand espace entre le
            // libelle et le prix aligne a droite, ce qui casse la lecture ligne par ligne.
            // ->psm()/->lang() sont des methodes magiques (TesseractOCR::__call) sans annotation @method
            // fournie par la librairie; call_user_func_array evite un faux positif d'analyse statique.
            call_user_func_array([$ocr, 'psm'], [6]);
            $languages = $this->languages();
            if ($languages !== []) {
                call_user_func_array([$ocr, 'lang'], $languages);
            }

            return (string) $ocr->run();
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf(
                "La lecture de l'image par Tesseract a échoué. Vérifiez que Tesseract est installé et accessible " .
                "(TESSERACT_BINARY_PATH=%s). Erreur : %s",
                $this->tesseractBinaryPath,
                $e->getMessage()
            ), 0, $e);
        }
    }

    /**
     * Lignes lues sur une image, avec leur position: sert a blanchir les lignes personnelles avant
     * d'envoyer l'image a un service exterieur (App\Service\Course\Ai\CourseReceiptImageMasker).
     *
     * @return list<array{text:string, left:int, top:int, right:int, bottom:int}>
     */
    public function lineBoxes(string $imagePath): array
    {
        $command = [$this->binary(), $imagePath, 'stdout', '--psm', '6'];
        $languages = $this->languages();
        if ($languages !== []) {
            $command[] = '-l';
            $command[] = implode('+', $languages);
        }
        $command[] = 'tsv';
        $process = new Process($command);
        $process->setTimeout(120);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('La position des lignes n\'a pas pu être lue par Tesseract : ' . trim($process->getErrorOutput()));
        }

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $process->getOutput()) ?: [] as $row) {
            $columns = explode("\t", $row);
            // level, page, block, paragraph, line, word, left, top, width, height, confidence, text
            if (count($columns) < 12 || $columns[0] !== '5' || trim($columns[11]) === '') {
                continue;
            }
            $key = $columns[1] . '-' . $columns[2] . '-' . $columns[3] . '-' . $columns[4];
            $left = (int) $columns[6];
            $top = (int) $columns[7];
            $right = $left + (int) $columns[8];
            $bottom = $top + (int) $columns[9];
            if (!isset($lines[$key])) {
                $lines[$key] = ['text' => $columns[11], 'left' => $left, 'top' => $top, 'right' => $right, 'bottom' => $bottom];
                continue;
            }
            $lines[$key]['text'] .= ' ' . $columns[11];
            $lines[$key]['left'] = min($lines[$key]['left'], $left);
            $lines[$key]['top'] = min($lines[$key]['top'], $top);
            $lines[$key]['right'] = max($lines[$key]['right'], $right);
            $lines[$key]['bottom'] = max($lines[$key]['bottom'], $bottom);
        }

        return array_values($lines);
    }

    private function binary(): string
    {
        return $this->tesseractBinaryPath !== '' ? $this->tesseractBinaryPath : 'tesseract';
    }

    /**
     * Langues de la configuration, plus l'allemand quand il est installe (tickets des magasins
     * frontaliers). Sans liste lisible des langues installees, la configuration est gardee telle quelle.
     *
     * @return string[]
     */
    private function languages(): array
    {
        if ($this->languages !== null) {
            return $this->languages;
        }
        $languages = array_values(array_filter(array_map('trim', explode('+', $this->tesseractLanguages)), static fn (string $l): bool => $l !== ''));
        try {
            $process = new Process([$this->binary(), '--list-langs']);
            $process->setTimeout(10);
            $process->run();
            $installed = array_map('trim', preg_split('/\r\n|\r|\n/', $process->getOutput() . "\n" . $process->getErrorOutput()) ?: []);
            foreach (self::EXTRA_LANGUAGES as $extra) {
                if ($languages !== [] && !in_array($extra, $languages, true) && in_array($extra, $installed, true)) {
                    $languages[] = $extra;
                }
            }
        } catch (\Throwable) {
            // Liste illisible: on lit avec les langues de la configuration.
        }

        return $this->languages = $languages;
    }

    /**
     * Decoupe l'image en colonnes quand elle montre plusieurs morceaux de ticket cote a cote, separes
     * par une bande blanche sur toute la hauteur. Renvoie les fichiers temporaires des colonnes, de
     * gauche a droite, ou un tableau vide quand l'image ne se decoupe pas.
     *
     * @return string[]
     */
    private function columns(string $filePath): array
    {
        if (!function_exists('imagecreatefromstring')) {
            return [];
        }
        $content = @file_get_contents($filePath);
        $image = $content !== false ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return [];
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 400 || $height < 400) {
                return [];
            }
            $ranges = $this->columnRanges($image, $width, $height);
            if (count($ranges) < 2) {
                return [];
            }

            $files = [];
            foreach ($ranges as [$from, $to]) {
                $crop = imagecrop($image, ['x' => $from, 'y' => 0, 'width' => $to - $from + 1, 'height' => $height]);
                $path = @tempnam(sys_get_temp_dir(), 'course_col_');
                if ($crop === false || $path === false) {
                    foreach ($files as $file) {
                        @unlink($file);
                    }

                    return [];
                }
                @unlink($path);
                $path .= '.png';
                imagepng($crop, $path);
                imagedestroy($crop);
                $files[] = $path;
            }

            return $files;
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * Copie de l'image en gris, reduite et legerement floutee: les points d'une impression matricielle
     * se rejoignent et le verso vu par transparence s'efface.
     */
    private function softened(string $filePath): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $content = @file_get_contents($filePath);
        $image = $content !== false ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return null;
        }
        $width = imagesx($image);
        $small = $width >= 800 ? imagescale($image, (int) ($width * 0.6)) : false;
        imagedestroy($image);
        if ($small === false) {
            return null;
        }
        imagefilter($small, IMG_FILTER_GRAYSCALE);
        $path = @tempnam(sys_get_temp_dir(), 'course_soft_');
        if ($path === false) {
            imagedestroy($small);

            return null;
        }
        @unlink($path);
        $path .= '.png';
        imagepng($small, $path);
        imagedestroy($small);

        return $path;
    }

    /**
     * @return array<int, array{0:int, 1:int}> bornes (en pixels de l'image d'origine) de chaque colonne
     */
    private function columnRanges(\GdImage $image, int $width, int $height): array
    {
        $smallWidth = min(self::ANALYSIS_WIDTH, $width);
        $small = imagescale($image, $smallWidth);
        if ($small === false) {
            return [];
        }
        $smallHeight = imagesy($small);

        // Nombre de points d'encre par colonne de pixels.
        $ink = array_fill(0, $smallWidth, 0);
        for ($y = 0; $y < $smallHeight; ++$y) {
            for ($x = 0; $x < $smallWidth; ++$x) {
                $rgb = imagecolorat($small, $x, $y);
                $luminance = (int) (0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF));
                if ($luminance < 110) {
                    ++$ink[$x];
                }
            }
        }
        imagedestroy($small);

        $blankLimit = max(1, (int) ($smallHeight * 0.004));
        $first = null;
        $last = null;
        foreach ($ink as $x => $count) {
            if ($count > $blankLimit) {
                $first ??= $x;
                $last = $x;
            }
        }
        if ($first === null || $last === null || $last - $first < $smallWidth * 0.3) {
            return [];
        }

        // Bandes blanches a l'interieur du contenu, assez larges pour separer deux morceaux.
        $minGutter = max(4, (int) ($smallWidth * 0.012));
        $minPart = ($last - $first) * 0.25;
        $cuts = [];
        $runStart = null;
        for ($x = $first; $x <= $last; ++$x) {
            $blank = $ink[$x] <= $blankLimit;
            if ($blank && $runStart === null) {
                $runStart = $x;
            } elseif (!$blank && $runStart !== null) {
                if ($x - $runStart >= $minGutter) {
                    $cuts[] = (int) (($runStart + $x) / 2);
                }
                $runStart = null;
            }
        }

        // Une colonne etroite (les prix alignes a droite d'un ticket) n'est pas un morceau de ticket:
        // elle rejoint la colonne a sa gauche, celle de ses libelles.
        $ranges = [];
        $from = $first;
        foreach ([...$cuts, $last] as $cut) {
            if ($cut - $from < $minPart && $ranges !== []) {
                $ranges[array_key_last($ranges)][1] = $cut;
            } else {
                $ranges[] = [$from, $cut];
            }
            $from = $cut;
        }
        if (count($ranges) >= 2 && $ranges[0][1] - $ranges[0][0] < $minPart) {
            $ranges[1][0] = $ranges[0][0];
            array_shift($ranges);
        }
        if (count($ranges) < 2) {
            return [];
        }

        $scale = $width / $smallWidth;
        $margin = (int) ($smallWidth * 0.01);

        return array_map(static fn (array $range): array => [
            max(0, (int) (($range[0] - $margin) * $scale)),
            min($width - 1, (int) (($range[1] + $margin) * $scale)),
        ], $ranges);
    }
}
