<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseReceiptColumnSplitter;
use PHPUnit\Framework\TestCase;

/** Deux tickets cote a cote se separent; les libelles et les prix d'un seul ticket restent ensemble. */
final class CourseReceiptColumnSplitterTest extends TestCase
{
    private const FONT = __DIR__ . '/../../../vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono.ttf';

    /** Une ligne qui traverse l'espace entre libelles et prix (« Client : … ») n'est pas coupee entre deux de ses mots. */
    public function testALineThatCrossesTheGapIsNotCut(): void
    {
        foreach (['02/12/2026 14:32 Client : Jean EXEMPLE', '14:32 Livraison Ludivine EXEMPLE 02/12/2026'] as $line) {
            foreach (['LAIT DEMI ECREME 1L     1,15 A', 'LAIT DEMI ECREME 1L ........... 1,15 A'] as $item) {
                self::assertSame(1, $this->parts([[40, 26, ['SUPER U', '12 RUE DU COMMERCE', '67500 HAGUENAU', $line, $item, $item, $item, $item, 'TOTAL A PAYER           4,60 EUR', 'CARTE BANCAIRE          4,60 EUR', 'Montant TVA             0,57 EUR']]]), $line);
            }
        }
    }

    public function testTwoReceiptsSideBySideAreSeparated(): void
    {
        $receipt = ['SUPER U', '12 RUE DU COMMERCE', ...array_fill(0, 25, 'LAIT DEMI ECREME 1L  1,15 A'), 'TOTAL A PAYER       28,75 A'];
        self::assertSame(2, $this->parts([[20, 20, $receipt], [520, 20, $receipt]]));
    }

    /** @param list<array{int, int, list<string>}> $blocks bord gauche, taille des lettres et lignes de chaque ticket */
    private function parts(array $blocks): int
    {
        $image = imagecreatetruecolor(1000, 1300);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        $height = 0;
        foreach ($blocks as [$left, $size, $lines]) {
            foreach ($lines as $index => $line) {
                imagettftext($image, $size, 0, $left, $size * 2 * ($index + 1), (int) imagecolorallocate($image, 30, 30, 30), self::FONT, $line);
            }
            $height = max($height, $size * 2 * (count($lines) + 1));
        }
        $image = imagecrop($image, ['x' => 0, 'y' => 0, 'width' => 1000, 'height' => $height]);
        self::assertNotFalse($image);
        $path = (string) tempnam(sys_get_temp_dir(), 'course_split_');
        imagepng($image, $path);
        $files = CourseReceiptColumnSplitter::columns($path);
        array_map(unlink(...), [$path, ...$files]);

        return max(1, count($files));
    }
}
