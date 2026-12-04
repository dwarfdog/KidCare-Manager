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
 * Sans l'extension GD, ou pour un PDF qui porte deja son texte, aucune image n'est produite: seul le
 * texte nettoye part.
 */
final class CourseReceiptImageMasker
{
    private const MAX_WIDTH = 1200;
    private const STRIP_HEIGHT = 1500;
    private const STRIP_OVERLAP = 80;
    private const MAX_STRIPS = 8;
    private const PADDING = 6;

    public function __construct(
        private readonly ImageTextExtractor $imageExtractor,
        private readonly PdfTextExtractor $pdfExtractor,
        private readonly CourseReceiptRedactor $redactor,
    ) {
    }

    /**
     * @return list<array{mediaType:string, data:string}> bandes de l'image masquee, de haut en bas, en base64
     */
    public function maskedImages(string $filePath, string $mimeType, string $extension): array
    {
        if (!function_exists('imagecreatefromstring')) {
            return [];
        }
        if ($this->pdfExtractor->supports($mimeType, $extension)) {
            if ($this->pdfExtractor->hasNativeText($filePath)) {
                return [];
            }

            return $this->pdfExtractor->withPageImages($filePath, function (array $pages): array {
                $strips = [];
                foreach ($pages as $page) {
                    $strips = [...$strips, ...$this->maskPage($page)];
                }

                return array_slice($strips, 0, self::MAX_STRIPS);
            });
        }
        if (!$this->imageExtractor->supports($mimeType, $extension)) {
            return [];
        }

        return array_slice($this->maskPage($filePath), 0, self::MAX_STRIPS);
    }

    /**
     * Une page: quand elle montre un long ticket coupe en deux morceaux poses cote a cote, chaque
     * morceau est prepare a part et donne dans l'ordre de lecture (gauche, puis droite), pour que le
     * ticket se lise de haut en bas comme s'il n'avait pas ete coupe.
     *
     * @return list<array{mediaType:string, data:string}>
     */
    private function maskPage(string $imagePath): array
    {
        $pieces = $this->imageExtractor->pieces($imagePath);
        if ($pieces === []) {
            return $this->maskPiece($imagePath);
        }
        try {
            $strips = [];
            foreach ($pieces as $piece) {
                $strips = [...$strips, ...$this->maskPiece($piece)];
            }

            return $strips;
        } finally {
            foreach ($pieces as $piece) {
                @unlink($piece);
            }
        }
    }

    /**
     * @return list<array{mediaType:string, data:string}>
     */
    private function maskPiece(string $imagePath): array
    {
        $content = @file_get_contents($imagePath);
        $image = $content !== false && CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return [];
        }

        try {
            $boxes = $this->imageExtractor->lineBoxes($imagePath);
            if ($boxes === []) {
                // La lecture optique n'a reconnu aucune ligne (photo sombre, floue, penchee): rien ne dit ou
                // sont le nom, l'adresse ou le bloc de la carte. Une image dont le masquage n'a pas pu etre
                // fait ne part pas: meme regle que lorsque Tesseract est absent.
                return [];
            }
            $flags = $this->redactor->personalFlags(array_column($boxes, 'text'));
            $white = imagecolorallocate($image, 255, 255, 255);
            foreach ($boxes as $index => $box) {
                if ($flags[$index] && $white !== false) {
                    imagefilledrectangle($image, max(0, $box['left'] - self::PADDING), max(0, $box['top'] - self::PADDING), $box['right'] + self::PADDING, $box['bottom'] + self::PADDING, $white);
                }
            }

            $width = imagesx($image);
            if ($width > self::MAX_WIDTH) {
                $scaled = imagescale($image, self::MAX_WIDTH);
                if ($scaled !== false) {
                    imagedestroy($image);
                    $image = $scaled;
                }
            }

            $width = imagesx($image);
            $height = imagesy($image);
            $strips = [];
            for ($top = 0; $top < $height; $top += self::STRIP_HEIGHT - self::STRIP_OVERLAP) {
                $stripHeight = min(self::STRIP_HEIGHT, $height - $top);
                $strip = $stripHeight === $height ? $image : imagecrop($image, ['x' => 0, 'y' => $top, 'width' => $width, 'height' => $stripHeight]);
                if ($strip === false) {
                    break;
                }
                ob_start();
                imagejpeg($strip, null, 85);
                $strips[] = ['mediaType' => 'image/jpeg', 'data' => base64_encode((string) ob_get_clean())];
                if ($strip !== $image) {
                    imagedestroy($strip);
                }
                if ($top + $stripHeight >= $height) {
                    break;
                }
            }

            return $strips;
        } finally {
            imagedestroy($image);
        }
    }
}
