<?php

/**
 * Dessine les etiquettes de rayon inventees de tests/Fixtures/labels (aucune vraie photo): francaises et allemandes,
 * centimes en petit et en haut, prix barre, prix avec et sans la carte, prix de base, consigne.
 *
 * A relancer seulement pour changer le jeu d'essai: php tests/Fixtures/generate_label_images.php [dossier des polices].
 */
$fonts = rtrim($argv[1] ?? 'C:/Windows/Fonts', '/');
$bold = $fonts . '/arialbd.ttf';
$plain = $fonts . '/arial.ttf';
$target = __DIR__ . '/labels';
@mkdir($target, 0777, true);

/** Une etiquette: [texte, x, y (ligne de base), corps, gras, options: strike, color]. */
$labels = [
    'fr-simple' => [['COQUILLETTES', 40, 80, 40, true], ['Pâtes de blé dur - 500 g', 40, 130, 26, false], ['1,89 €', 480, 330, 90, true], ['Prix au kg : 3,78 €', 40, 420, 26, false], ['3 256 540 001 234', 560, 420, 18, false]],
    'fr-exposant' => [['HUILE D\'OLIVE VIERGE', 40, 80, 40, true], ['Bouteille 75 cl', 40, 130, 26, false], ['6', 500, 340, 130, true], ['€90', 610, 270, 56, true], ['Le litre : 9,20 €', 40, 420, 26, false]],
    'fr-barre' => [['CAFÉ MOULU ARABICA', 40, 80, 40, true], ['Paquet de 250 g', 40, 130, 26, false], ['PROMO -25%', 40, 220, 40, true, 'color' => [200, 20, 20]], ['3,99 €', 60, 320, 44, false, 'strike' => true], ['2,99 €', 480, 340, 90, true], ['Prix au kg : 11,96 €', 40, 420, 26, false]],
    'fr-carte' => [['YAOURTS NATURE', 40, 80, 40, true], ['12 x 125 g', 40, 130, 26, false], ['Sans la carte 2,40 €', 40, 230, 34, false], ['Avec la carte 1,92 €', 40, 320, 48, true], ['Prix au kg sans la carte : 1,60 €', 40, 420, 26, false]],
    'de-simple' => [['Haferflocken zart', 40, 80, 40, true], ['500 g Packung', 40, 130, 26, false], ['0,99', 520, 330, 100, true], ['1 kg = 1,98 €', 40, 420, 26, false]],
    'de-exposant' => [['Frischkäse Kräuter', 40, 80, 40, true], ['200 g Becher', 40, 130, 26, false], ['1.', 500, 340, 130, true], ['49', 640, 275, 60, true], ['Grundpreis je 100 g 0,75 €', 40, 420, 26, false]],
    'de-pfand' => [['Mineralwasser Classic', 40, 80, 40, true], ['6 x 1,5 l Flasche', 40, 130, 26, false], ['2,94', 520, 320, 95, true], ['zzgl. Pfand 1,50 €', 40, 370, 26, false], ['1 l = 0,33 €', 40, 425, 26, false]],
    'de-karte' => [['Vollkornbrot', 40, 80, 40, true], ['750 g', 40, 130, 26, false], ['ohne Karte 2,29 €', 40, 230, 34, false], ['mit Karte 1,79 €', 40, 320, 48, true], ['1 kg = 3,05 €', 40, 420, 26, false]],
];

foreach ($labels as $name => $texts) {
    $image = imagecreatetruecolor(900, 460);
    imagefill($image, 0, 0, imagecolorallocate($image, 252, 250, 240));
    foreach ($texts as $text) {
        $color = imagecolorallocate($image, ...($text['color'] ?? [20, 20, 20]));
        $box = imagettftext($image, $text[3], 0, $text[1], $text[2], $color, $text[4] ? $bold : $plain, $text[0]);
        if ($text['strike'] ?? false) {
            imagesetthickness($image, 4);
            imageline($image, $box[0] - 8, $box[1] - 6, $box[2] + 8, $box[5] + 8, $color);
        }
    }
    // Une photo tenue a la main: penchee d'un degre, un peu de flou et de grain, une lumiere inegale.
    mt_srand(crc32($name));
    $photo = imagerotate($image, 1.0, imagecolorallocate($image, 120, 120, 118));
    imagefilter($photo, IMG_FILTER_GAUSSIAN_BLUR);
    for ($y = 0; $y < imagesy($photo); ++$y) {
        for ($x = 0; $x < imagesx($photo); ++$x) {
            $rgb = imagecolorat($photo, $x, $y);
            $shift = mt_rand(-10, 10) - (int) (30 * $x / imagesx($photo));
            $part = static fn (int $bits): int => max(0, min(255, (($rgb >> $bits) & 255) + $shift));
            imagesetpixel($photo, $x, $y, ($part(16) << 16) | ($part(8) << 8) | $part(0));
        }
    }
    imagejpeg($photo, $target . '/' . $name . '.jpg', 78);
    echo $name, "\n";
}
