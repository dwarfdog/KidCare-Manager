<?php

namespace App\Service\Course\Label;

use App\Service\Course\CourseReceiptFilePreparer;
use App\Service\Course\ImageTextExtractor;

/**
 * Lit la photo d'une etiquette de rayon avec le Tesseract du serveur, en allemand pour un magasin allemand, en francais
 * sinon.
 *
 * La photo n'est ni gardee ni modifiee: l'appelant la supprime.
 *
 * @phpstan-import-type Word from CourseLabelParser
 * @phpstan-import-type Reading from CourseLabelParser
 */
class CourseLabelReader
{
    public function __construct(private readonly ImageTextExtractor $extractor)
    {
    }

    public static function language(?string $country): string
    {
        return $country === 'DE' ? 'deu' : 'fra';
    }

    /**
     * @return Reading
     *
     * @throws \RuntimeException avec une phrase a montrer telle quelle (langue absente, Tesseract en panne)
     */
    public function read(string $path, ?string $country): array
    {
        $upright = CourseReceiptFilePreparer::uprightCopy($path);
        try {
            return $this->readUpright($upright ?? $path, self::language($country));
        } finally {
            if ($upright !== null) {
                @unlink($upright);
            }
        }
    }

    /** @return Reading */
    private function readUpright(string $path, string $language): array
    {
        $reading = CourseLabelParser::parse($this->withCents($path, $language, $this->extractor->words($path, $language)));
        if ($reading['prices'] !== [] && $reading['content'] !== null) {
            return $reading;
        }
        // Il manque le prix ou le contenu: seconde lecture, mots epars (« 12x 1259 » s'y lit « 12x125g »).
        $second = CourseLabelParser::parse($this->withCents($path, $language, $this->extractor->words($path, $language, 11)));
        if ($reading['prices'] === []) {
            $reading['prices'] = $second['prices'];
        }
        foreach (['content', 'base', 'deposit'] as $field) {
            $reading[$field] ??= $second[$field];
        }
        $reading['promo'] = $reading['promo'] || $second['promo'];

        return $reading;
    }

    /**
     * Des centimes ecrits en petit et en haut echappent parfois a la lecture (« 1. » seul, en tres grand): la zone
     * juste a droite du chiffre est relue a part, agrandie, chiffres seulement.
     *
     * @param list<Word> $words
     *
     * @return list<Word>
     */
    private function withCents(string $path, string $language, array $words): array
    {
        $heights = array_column($words, 'height');
        sort($heights);
        $usual = $heights === [] ? 0 : $heights[intdiv(count($heights) - 1, 2)];
        $done = [];
        $reread = 0;
        foreach ($words as $index => $word) {
            $done[] = $word;
            if ($reread >= 2 || $word['height'] < 2 * $usual || preg_match('/^\d{1,2}[.,]?$/', $word['text']) !== 1) {
                continue;
            }
            $next = $words[$index + 1] ?? null;
            if ($next !== null && preg_match('/\d{2}/', $next['text']) === 1 && abs($next['left'] - $word['left'] - $word['width']) <= $word['height']) {
                continue;
            }
            ++$reread;
            $cents = $this->centsBeside($path, $language, $word);
            if ($cents !== null) {
                $done[] = $cents;
            }
        }

        return $done;
    }

    /**
     * @param Word $word
     *
     * @return Word|null
     */
    private function centsBeside(string $path, string $language, array $word): ?array
    {
        $content = @file_get_contents($path);
        $image = $content !== false && function_exists('imagecreatefromstring') && CourseReceiptFilePreparer::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return null;
        }
        $left = $word['left'] + $word['width'];
        $top = max(0, (int) ($word['top'] - 0.12 * $word['height']));
        $width = min(imagesx($image) - $left, (int) (1.7 * $word['height']));
        // Au-dessus du point ou de la virgule, pose au pied du chiffre.
        $height = min(imagesy($image) - $top, (int) (0.78 * $word['height']));
        $part = $width > 10 && $height > 10 ? imagecrop($image, ['x' => $left, 'y' => $top, 'width' => $width, 'height' => $height]) : false;
        $file = $part !== false ? @tempnam(sys_get_temp_dir(), 'course_label_') : false;
        if ($part === false || $file === false) {
            return null;
        }
        try {
            $large = imagescale($part, $width * 2, $height * 2);
            imagepng($large !== false ? $large : $part, $file);
            foreach ($this->extractor->words($file, $language, 7, ['-c', 'tessedit_char_whitelist=0123456789'], 20) as $found) {
                if (preg_match('/^\d{2}$/', $found['text']) === 1) {
                    return ['text' => $found['text'], 'left' => $left, 'top' => $top, 'width' => $width, 'height' => (int) min($found['height'] / 2, 0.7 * $word['height']), 'line' => $word['line']];
                }
            }
        } catch (\RuntimeException) {
            // La relecture n'a rien donne: le chiffre reste seul, aucun prix n'en est tire.
        } finally {
            @unlink($file);
        }

        return null;
    }
}
