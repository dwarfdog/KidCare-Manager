<?php

namespace App\Service\Course;

use Symfony\Component\Process\Process;

/**
 * Prepare le fichier d'un ticket: une photo HEIC (iPhone) est convertie en JPEG pour pouvoir etre
 * lue, et une image est ramenee a une version legere (gris, 2000 points au plus sur le grand cote)
 * pour etre gardee sans faire grossir le dossier des fichiers des tickets (voir CourseAttachmentStorage).
 */
final class CourseReceiptFilePreparer
{
    private const HEIC_EXTENSIONS = ['heic', 'heif'];
    private const HEIC_MIME_TYPES = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];
    private const HEIC_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'hevm', 'hevs', 'mif1', 'msf1'];
    private const LIGHT_MAX_SIDE = 2000;
    private const LIGHT_QUALITY = 80;
    private const LIGHT_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    /**
     * Vrai si l'image peut etre ouverte sans depasser la memoire permise a PHP. Une photo de telephone de
     * plusieurs dizaines de millions de points arreterait sinon net la lecture (erreur fatale), et le ticket
     * resterait « Lecture en cours ». Quand elle ne tient pas, les traitements de confort (version legere,
     * decoupe en colonnes, masquage) sont sautes; la lecture optique, elle, se fait hors de PHP.
     */
    public static function fitsInMemory(string $content): bool
    {
        $size = @getimagesizefromstring($content);
        $limit = self::memoryLimit();
        if ($size === false || $limit <= 0) {
            // Format que PHP ne mesure pas, ou memoire sans plafond: rien a prevoir ici.
            return true;
        }

        // Cinq octets par point une fois l'image ouverte, autant pour sa copie de travail, et une marge fixe.
        return memory_get_usage(true) + $size[0] * $size[1] * 10 + 16 * 1024 * 1024 <= $limit;
    }

    /** Plafond de memoire de PHP en octets, ou 0 quand il n'y en a pas. */
    private static function memoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $value = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    public function isHeic(string $mimeType, string $extension): bool
    {
        return in_array(strtolower($extension), self::HEIC_EXTENSIONS, true) || in_array($mimeType, self::HEIC_MIME_TYPES, true);
    }

    /**
     * Convertit une photo HEIC en JPEG avec l'outil present sur la machine (ImageMagick ou
     * heif-convert). Renvoie le chemin du JPEG, a supprimer par l'appelant.
     */
    public function heicToJpeg(string $path): string
    {
        // Le format est verifie sur le contenu, pas sur le nom du fichier: seul un vrai HEIC part vers l'outil de conversion.
        $head = (string) @file_get_contents($path, false, null, 0, 12);
        if (strlen($head) < 12 || substr($head, 4, 4) !== 'ftyp' || !in_array(substr($head, 8, 4), self::HEIC_BRANDS, true)) {
            throw new \RuntimeException('Ce fichier porte l\'extension d\'une photo HEIC mais n\'en est pas une : il n\'a pas été lu.');
        }
        $target = @tempnam(sys_get_temp_dir(), 'course_heic_');
        if ($target === false) {
            throw new \RuntimeException('Impossible de créer un fichier temporaire pour convertir la photo.');
        }
        @unlink($target);
        $target .= '.jpg';

        // PHP nomme le fichier envoye sans extension: les outils reconnaissent le format a l'extension.
        $source = $path;
        $copied = false;
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::HEIC_EXTENSIONS, true)) {
            $source = $target . '.heic';
            $copied = @copy($path, $source);
            if (!$copied) {
                throw new \RuntimeException('Impossible de préparer la photo HEIC pour sa conversion.');
            }
        }

        try {
            foreach ([['magick', $source, $target], ['convert', $source, $target], ['heif-convert', $source, $target]] as $command) {
                try {
                    $process = new Process($command);
                    $process->setTimeout(60);
                    $process->run();
                    if ($process->isSuccessful() && is_file($target) && filesize($target) > 0) {
                        return $target;
                    }
                } catch (\Throwable) {
                    // Outil absent: on essaie le suivant.
                }
            }
        } finally {
            if ($copied) {
                @unlink($source);
            }
        }
        @unlink($target);

        throw new \RuntimeException("Cette photo est au format HEIC (iPhone) et aucun outil de conversion n'est installé sur le serveur (ImageMagick avec libheif, ou heif-convert). Installez-en un, ou réglez l'appareil photo sur « Le plus compatible » pour obtenir des JPEG.");
    }

    /**
     * Version legere d'une image, a garder a la place de l'original. Null quand le fichier n'est pas une
     * image qui se reduit (PDF, texte, tableur), ou sans l'extension GD: il est alors garde tel quel.
     *
     * @return array{content:string, mimeType:string}|null
     */
    public function light(string $path, string $mimeType): ?array
    {
        if (!in_array($mimeType, self::LIGHT_MIME_TYPES, true) || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $content = @file_get_contents($path);
        $image = $content !== false && self::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return null;
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $ratio = self::LIGHT_MAX_SIDE / max($width, $height);
            if ($ratio < 1) {
                $scaled = imagescale($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
                if ($scaled !== false) {
                    imagedestroy($image);
                    $image = $scaled;
                }
            }
            // Fond blanc sous une image a transparence, puis passage en gris.
            $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
            if ($flat === false) {
                return null;
            }
            imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imagefilter($flat, IMG_FILTER_GRAYSCALE);
            ob_start();
            imagejpeg($flat, null, self::LIGHT_QUALITY);
            $light = (string) ob_get_clean();
            imagedestroy($flat);

            // Une image deja petite et bien compressee n'est pas remplacee par une version plus lourde.
            return $light !== '' && strlen($light) < strlen((string) $content) ? ['content' => $light, 'mimeType' => 'image/jpeg'] : null;
        } finally {
            imagedestroy($image);
        }
    }
}
