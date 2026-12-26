<?php

namespace App\Service;

/** Phrases qui portent un nombre: singulier jusqu'a un, pluriel a partir de deux. */
final class FrenchCount
{
    /**
     * sprintf() (%s, %d et %% seulement) ou « (s) », « (x) » et « {a|ont} » s'accordent avec le dernier %d ecrit avant
     * eux dans la phrase. Le texte des valeurs n'est jamais lu: un nom qui contient « (s) » reste tel quel.
     */
    public static function format(string $format, int|float|string ...$values): string
    {
        $values = array_values($values);
        $count = 0;
        $next = 0;

        return (string) preg_replace_callback('/%[sd%]|\((s|x)\)|\{([^{}|]*)\|([^{}|]*)\}/u', static function (array $found) use ($values, &$next, &$count): string {
            if ($found[0] === '%%') {
                return '%';
            }
            if ($found[0] === '%s') {
                return (string) $values[$next++];
            }
            if ($found[0] === '%d') {
                $count = (int) $values[$next++];

                return (string) $count;
            }
            $several = abs($count) >= 2;
            if (isset($found[2])) {
                return $several ? $found[3] : $found[2];
            }

            return $several ? $found[1] : '';
        }, $format);
    }
}
