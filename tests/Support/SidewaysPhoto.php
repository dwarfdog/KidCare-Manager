<?php

namespace App\Tests\Support;

/** Photo JPEG enregistree couchee, avec son sens indique a part (orientation EXIF), comme par un telephone. */
final class SidewaysPhoto
{
    /**
     * @param int $orientation 6: a tourner d'un quart de tour vers la droite; 8: vers la gauche; 3: a l'envers
     *
     * @return string contenu d'un JPEG de $width sur $height points, dont la moitie gauche est noire et la droite blanche
     */
    public static function jpeg(int $width, int $height, int $orientation): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height, (int) imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        // Segment APP1: un en-tete TIFF et une seule entree, le sens de l'image (0x0112).
        $exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }

    /** Clarte (0 a 255) du point situe a ces fractions de la largeur et de la hauteur. */
    public static function brightness(string $content, float $x, float $y): int
    {
        $image = imagecreatefromstring($content);
        if ($image === false) {
            throw new \LogicException('Image illisible.');
        }

        return (imagecolorat($image, (int) ($x * imagesx($image)), (int) ($y * imagesy($image))) >> 8) & 0xFF;
    }
}
