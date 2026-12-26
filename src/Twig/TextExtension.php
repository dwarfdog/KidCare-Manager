<?php

namespace App\Twig;

use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** Petites mises en forme de texte communes. */
final class TextExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('accord', FrenchCount::format(...))];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('fr_amounts', [self::class, 'frenchAmounts']),
            new TwigFilter('decimal', FrenchNumber::decimal(...)),
            new TwigFilter('money', FrenchNumber::money(...)),
            new TwigFilter('number_field', FrenchNumber::field(...)),
        ];
    }

    /**
     * Ecrit a la francaise les montants d'un texte deja enregistre: « -34.36 € » devient « -34,36 € »
     * (messages de notification enregistres avec un point decimal), le symbole precede d'une espace fine insecable.
     */
    public static function frenchAmounts(?string $text): string
    {
        return (string) preg_replace(['/(-?\d+)\.(\d{2})(?=\s?€)/u', '/(?<=\d)\s€/u'], ['$1,$2', FrenchNumber::withSymbol('')], (string) $text);
    }
}
