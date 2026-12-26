<?php

namespace App\Service\Course\Ai;

/**
 * Ecriture unique d'une ligne de ticket avant toute recherche de mots.
 *
 * Un accent ecrit a part de sa lettre, un signe invisible au milieu d'un mot ou un deux-points large se voient comme les
 * autres a l'ecran, mais aucun motif ne les reconnait. Le nombre de mots de la ligne ne change pas: les places des mots
 * restent celles de l'appelant.
 */
final class CourseReceiptText
{
    /** Signes sans largeur (cesure conditionnelle, espace nulle, sens d'ecriture…) colles a un autre signe. */
    /** Nombre de caracteres au plus d'une ligne examinee: une ligne plus longue est retiree en entier. */
    private const MAX_LENGTH = 1000;
    private const INVISIBLE = '/(?<=\S)\p{Cf}+|\p{Cf}+(?=\S)/u';

    public static function plain(string $line): string
    {
        if (!mb_check_encoding($line, 'UTF-8')) {
            $line = mb_convert_encoding($line, 'UTF-8', 'Windows-1252');
        }
        if (preg_match('/[^\x00-\x7F]/', $line) !== 1) {
            return $line;
        }
        $line = (string) preg_replace(self::INVISIBLE, '', $line);
        // Lettres liees et signes larges (« ﬁ », « ： »): leur forme courante.
        $line = (string) preg_replace_callback('/[\x{FB00}-\x{FB06}\x{FF01}-\x{FF5E}]/u', static fn (array $sign): string => (string) \Normalizer::normalize($sign[0], \Normalizer::FORM_KC), $line);

        return \Normalizer::normalize($line, \Normalizer::FORM_C) ?: $line;
    }

    /**
     * Une ligne trop longue est rendue vide: aucun motif ne la parcourt.
     *
     * @param array<string> $lines
     *
     * @return list<string>
     */
    public static function lines(array $lines): array
    {
        return array_map(static fn (string $line): string => self::isTooLong($line) ? '' : self::plain($line), array_values($lines));
    }

    /** Vrai pour une ligne que rien ne juge: elle est personnelle par defaut. */
    public static function isTooLong(string $line): bool
    {
        return strlen($line) > self::MAX_LENGTH && (strlen($line) > 4 * self::MAX_LENGTH || mb_strlen($line) > self::MAX_LENGTH);
    }

    /**
     * Un mot sans accent, en minuscules, les lettres que la lecture optique confond ramenees a une seule (« 0 » et « o »,
     * « 1 », « | », « i » et « l »). Un nombre reste un nombre.
     */
    public static function key(string $word): string
    {
        $word = mb_strtolower($word);
        if (preg_match('/[^\x00-\x7F]/', $word) === 1) {
            $word = strtr((string) \Normalizer::normalize($word, \Normalizer::FORM_D), ['ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae']);
            $word = (string) preg_replace('/\p{M}+/u', '', $word);
        }

        return preg_match('/\p{L}/u', $word) === 1 ? strtr($word, ['0' => 'o', '1' => 'l', '|' => 'l', 'i' => 'l']) : $word;
    }
}
