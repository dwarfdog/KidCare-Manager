<?php

namespace App\Service\Course;

/**
 * Empreinte d'un texte chiffre des Courses: le meme texte, chez le meme compte et dans la meme colonne, donne toujours
 * la meme empreinte.
 *
 * Elle sert a retrouver ou a comparer sans dechiffrer toute la table; sans la cle, elle ne permet pas de verifier un
 * texte devine (a la difference d'un SHA-256 simple).
 *
 * Sa cle est derivee de BANK_ENCRYPTION_KEY: perdre ou changer celle-ci rend les textes et les empreintes
 * inutilisables.
 */
final class CourseTextKey
{
    public const STORE_ALIAS = 'course_store_alias.label';
    public const PRODUCT_ALIAS = 'course_product_alias.label';
    public const CHAIN = 'course_chain.name';
    public const LINE_HINT = 'course_line_hint.hint';
    /** Article ou ligne de ticket: la meme empreinte des deux cotes, pour les rapprocher. */
    public const BARCODE = 'course.barcode';

    private readonly string $key;

    public function __construct(#[\SensitiveParameter] string $bankEncryptionKey)
    {
        // Meme lecture de la cle que BankEncryptionService, qui en controle la longueur.
        $decoded = base64_decode($bankEncryptionKey, true);
        $this->key = hash_hkdf('sha256', $decoded !== false ? $decoded : $bankEncryptionKey, 32, 'maisonnee-courses-empreintes-v1');
    }

    /** @param string $text le texte deja normalise */
    public function of(int $userId, string $column, string $text): string
    {
        return hash_hmac('sha256', $userId . "\0" . $column . "\0" . $text, $this->key);
    }

    /** Empreinte d'un code-barres, la meme avec ou sans ses zeros de tete; null quand il ne designe rien. */
    public function ofBarcode(int $userId, ?string $code): ?string
    {
        $code = ltrim((string) $code, '0');

        return $code !== '' ? $this->of($userId, self::BARCODE, $code) : null;
    }

    /**
     * Empreinte d'un indice de ligne: l'enseigne et le SHA-256 du libelle (App\Entity\CourseLineHint::hash()) ensemble.
     */
    public function ofHint(int $userId, string $chainKey, string $labelHash): string
    {
        return $this->of($userId, self::LINE_HINT, mb_substr($chainKey, 0, 80) . "\0" . $labelHash);
    }
}
