<?php

namespace App\Service\Course;

/**
 * Decoupe de la photo d'un ticket avant la lecture optique (bibliotheque GD): un ticket photographie a cote d'un autre,
 * ou imprime sur deux colonnes, est coupe en bandes lues l'une apres l'autre; une image peut aussi etre adoucie pour
 * une seconde lecture.
 *
 * Aucun appel a Tesseract ici: voir ImageTextExtractor.
 */
final class CourseReceiptColumnSplitter
{
    /** Largeur de l'image reduite qui sert a chercher les colonnes. */
    private const ANALYSIS_WIDTH = 600;

    /**
     * Decoupe l'image en colonnes quand elle montre plusieurs morceaux de ticket cote a cote, separes par une bande
     * blanche sur toute la hauteur.
     *
     * Renvoie les fichiers temporaires des colonnes, de gauche a droite, ou un tableau vide quand l'image ne se decoupe
     * pas.
     *
     * @return string[]
     */
    public static function columns(string $filePath): array
    {
        return array_column(self::columnParts($filePath), 'path');
    }

    /**
     * @return list<array{path: string, left: int}> les colonnes, avec leur bord gauche dans l'image
     */
    public static function columnParts(string $filePath): array
    {
        if (!function_exists('imagecreatefromstring')) {
            return [];
        }
        $content = @file_get_contents($filePath);
        $image = $content !== false && CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return [];
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 400 || $height < 400) {
                return [];
            }
            $ranges = self::columnRanges($image, $width, $height);
            if (count($ranges) < 2) {
                return [];
            }

            $files = [];
            foreach ($ranges as [$from, $to]) {
                // La colonne, puis autant de place: imagepng() tient toutes ses lignes en memoire.
                $crop = CourseReceiptFilePreparer::hasRoomFor($to - $from + 1, $height, copies: 2) ? imagecrop($image, ['x' => $from, 'y' => 0, 'width' => $to - $from + 1, 'height' => $height]) : false;
                $path = @tempnam(sys_get_temp_dir(), 'course_col_');
                if ($crop === false || $path === false) {
                    foreach ($files as $file) {
                        @unlink($file['path']);
                    }

                    return [];
                }
                @unlink($path);
                $path .= '.png';
                imagepng($crop, $path);
                imagedestroy($crop);
                $files[] = ['path' => $path, 'left' => (int) $from];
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
    public static function softened(string $filePath): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $content = @file_get_contents($filePath);
        $image = $content !== false && CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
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
     * Hauteur des grandes lettres: neuf traits verticaux sur dix sont plus courts.
     *
     * @param array<int, int> $strokes nombre de traits, par hauteur
     * @param int             $max     hauteur d'un trait qui n'est plus celui d'une lettre (cadre, code-barres)
     */
    private static function letterHeight(array $strokes, int $max): int
    {
        // Un ou deux points sont du bruit, ou l'epaisseur d'un trait couche.
        $strokes = array_filter($strokes, static fn (int $height): bool => $height > 2 && $height <= $max, \ARRAY_FILTER_USE_KEY);
        ksort($strokes);
        $left = array_sum($strokes) * 0.9;
        foreach ($strokes as $height => $count) {
            $left -= $count;
            if ($left <= 0) {
                return $height;
            }
        }

        return 0;
    }

    /**
     * @return array<int, array{0:int, 1:int}> bornes (en pixels de l'image d'origine) de chaque colonne
     */
    private static function columnRanges(\GdImage $image, int $width, int $height): array
    {
        $smallWidth = min(self::ANALYSIS_WIDTH, $width);
        $small = imagescale($image, $smallWidth);
        if ($small === false) {
            return [];
        }
        $smallHeight = imagesy($small);

        // Nombre de points d'encre par colonne de pixels, et hauteur des traits verticaux des lettres.
        $ink = array_fill(0, $smallWidth, 0);
        $run = array_fill(0, $smallWidth, 0);
        $strokes = [];
        for ($y = 0; $y < $smallHeight; ++$y) {
            for ($x = 0; $x < $smallWidth; ++$x) {
                $rgb = imagecolorat($small, $x, $y);
                $luminance = (int) (0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF));
                if ($luminance < 110) {
                    ++$ink[$x];
                    ++$run[$x];
                } elseif ($run[$x] > 0) {
                    $strokes[$run[$x]] = ($strokes[$run[$x]] ?? 0) + 1;
                    $run[$x] = 0;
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
        // Une bande plus etroite que deux lettres peut etre l'espace entre deux mots d'une seule ligne: la couper separerait
        // une annonce du nom qui la suit.
        $minGutter = max(4, (int) ($smallWidth * 0.012), 2 * self::letterHeight($strokes, (int) ($smallWidth * 0.05)));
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
