<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Choix d'un glyphe lisible sur une couleur de categorie (affichage uniquement).
 */
final class BankColorExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('bank_contrast', $this->contrast(...))];
    }

    /** Renvoie un glyphe clair ou fonce selon la luminance relative de la couleur (#rgb ou #rrggbb). */
    public function contrast(?string $color): string
    {
        $hex = ltrim((string) $color, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
            return '#ffffff';
        }

        $channels = array_map(
            static function (string $part): float {
                $value = hexdec($part) / 255;

                return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            },
            str_split($hex, 2),
        );
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        // Seuil au point d'egal contraste entre blanc et un gris tres fonce.
        return $luminance > 0.4 ? '#0f172a' : '#ffffff';
    }
}
