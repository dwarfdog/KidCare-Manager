<?php

namespace App\Service;

use App\Entity\BankCategory;

/**
 * Lecture du nom d'une categorie bancaire par mots-cles: la famille proposee (besoins, envies, epargne) et la
 * categorie fourre-tout « À classer ». Un mot-cle compare le debut d'un
 * mot du nom, sans accents ni majuscules; une expression de plusieurs mots se compare telle quelle.
 * Rien n'est jamais applique sans geste: ce n'est qu'une proposition.
 */
final class BankCategoryKeywords
{
    /** Noms pour lesquels on ne propose rien: le contenu ne dit rien de la famille. */
    private const NEVER = ['a classer', 'distributeur', 'especes', 'dab'];

    /** Dans l'ordre: le premier qui correspond l'emporte (« assurance vie » avant « assurance »). */
    private const RULES = [
        BankCategory::FAMILY_SAVING => ['epargne', 'retraite', 'placement', 'investissement', 'livret', 'assurance vie'],
        BankCategory::FAMILY_NEED => [
            'aliment', 'courses', 'supermarche', 'logement', 'loyer', 'charges', 'electricite', 'energie', 'gaz', 'eau',
            'assurance', 'mutuelle', 'sante', 'pharmacie', 'medecin', 'transport', 'essence', 'carburant', 'peage',
            'parking', 'voiture', 'impot', 'taxe', 'enfant', 'nounou', 'garde', 'creche', 'ecole', 'cantine', 'telephone',
            'internet', 'frais bancaire', 'pret', 'credit', 'hygiene', 'entretien',
            'habillement', 'vetement', 'chaussure', 'animal', 'animaux', 'velo', 'papeterie', 'fourniture', 'bricolage', 'jardin',
        ],
        BankCategory::FAMILY_WANT => [
            'loisir', 'restaurant', 'sortie', 'vacances', 'voyage', 'sport', 'cadeau', 'decoration', 'soins de soi',
            'beaute', 'coiffeur', 'tabac', 'jeu', 'streaming', 'informatique', 'ia',
        ],
    ];

    public static function normalize(string $name): string
    {
        $ascii = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC')?->transliterate($name) ?? $name;

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($ascii)));
    }

    /** La categorie fourre-tout « À classer »: ni budget propose, ni famille. */
    public static function isCatchAll(string $name): bool
    {
        return self::normalize($name) === 'a classer';
    }

    /** Famille proposee d'apres le nom, ou null quand le nom ne permet pas de trancher. */
    public static function family(string $name): ?string
    {
        $normalized = ' ' . self::normalize($name) . ' ';
        foreach (self::NEVER as $keyword) {
            if (self::matches($normalized, $keyword)) {
                return null;
            }
        }
        foreach (self::RULES as $family => $keywords) {
            foreach ($keywords as $keyword) {
                if (self::matches($normalized, $keyword)) {
                    return $family;
                }
            }
        }

        return null;
    }

    private static function matches(string $normalized, string $keyword): bool
    {
        // Les mots-cles courts (ia, eau, gaz, jeu) ne valent que pour un mot entier, au pluriel pres.
        $pattern = strlen($keyword) <= 3 ? '/ ' . preg_quote($keyword, '/') . '[sx]? /' : '/ ' . preg_quote($keyword, '/') . '/';

        return preg_match($pattern, $normalized) === 1;
    }
}
