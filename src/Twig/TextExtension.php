<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/** Petites mises en forme de texte communes. */
final class TextExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('fr_amounts', [self::class, 'frenchAmounts']),
        ];
    }

    /**
     * Ecrit a la francaise les montants d'un texte deja enregistre: « -34.36 € » devient « -34,36 € »
     * (messages de notification enregistres avec un point decimal).
     */
    public static function frenchAmounts(?string $text): string
    {
        return (string) preg_replace('/(-?\d+)\.(\d{2})(\s?€)/u', '$1,$2$3', (string) $text);
    }
}
