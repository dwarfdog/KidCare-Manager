<?php

namespace App\Service;

/**
 * Details d'une action notee dans un journal, debarrasses de ce qui nomme quelqu'un ou quelque chose: restent les
 * identifiants, les nombres, les dates et les codes de l'application (type, etat, unite). Sert aux fichiers du serveur,
 * qui ne s'effacent pas avec un compte, et aux lignes gardees apres la suppression d'un compte.
 */
final class JournalContext
{
    /** Cles dont le texte est un nom, meme quand il ressemble a un code (un prenom sans majuscule). */
    private const NAME_KEYS = ['nanny', 'template', 'copy', 'name', 'label', 'title', 'bank', 'brand', 'store', 'username', 'email'];
    private const IDENTIFIER = '/^[0-9A-Z]{26}$/';
    private const DATE_OR_NUMBER = '/^[\d\-+.:T]+Z?$/';
    private const CODE = '~^[a-z][a-z0-9_./+\-]*$~';

    /**
     * @param array<int|string, mixed> $context
     *
     * @return array<int|string, mixed>
     */
    public static function withoutNames(array $context): array
    {
        $kept = [];
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $kept[$key] = self::withoutNames($value);
            } elseif (!is_string($value)) {
                $kept[$key] = $value;
            } elseif (preg_match(self::IDENTIFIER, $value) === 1 || preg_match(self::DATE_OR_NUMBER, $value) === 1 || (!in_array($key, self::NAME_KEYS, true) && preg_match(self::CODE, $value) === 1)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }
}
