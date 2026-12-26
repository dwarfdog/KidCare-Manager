<?php

namespace App\Service;

/**
 * Valeurs d'une demande attendues en texte simple. Un tableau envoye a la place d'un texte vaut un champ vide: il n'est
 * jamais converti.
 */
final class RequestText
{
    public static function of(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    /** Un nombre entier ecrit en chiffres; null quand le champ est vide ou porte autre chose. */
    public static function whole(mixed $value): ?int
    {
        $text = trim(self::of($value));

        return preg_match('/^\d{1,9}$/D', $text) === 1 ? (int) $text : null;
    }

    /**
     * Les textes d'une liste, avec leurs cles; ce qui n'est pas un texte simple n'y est pas.
     *
     * @return array<string>
     */
    public static function all(mixed $values): array
    {
        return is_array($values) ? array_map('strval', array_filter($values, 'is_scalar')) : [];
    }
}
