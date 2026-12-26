<?php

namespace App\Service\Course\Recognition;

use App\Entity\CourseProduct;
use App\Entity\User;
use App\Service\Course\CourseProductMatcher;

/**
 * Source locale, sans IA: les articles du catalogue auxquels le libelle d'une ligne correspond (code-barres, libelles
 * deja vus dans ce magasin, dans l'enseigne, ailleurs, nom et nom allemand de l'article).
 *
 * Les niveaux de confiance sont definis dans App\Service\Course\CourseProductMatcher.
 */
final class CourseCatalogueLineRecognizer implements CourseLineRecognizerInterface
{
    public function __construct(private readonly CourseProductMatcher $matcher)
    {
    }

    public function recognize(User $user, CourseRecognitionRequest $request): array
    {
        $catalog = $this->matcher->buildCatalog($user);
        // Un ticket entier: le catalogue est indexe une fois, chaque ligne n'est comparee qu'aux articles proches.
        $ranks = count($request->lines) > 1 ? CourseProductMatcher::index($catalog) : null;
        $found = [];
        foreach ($request->lines as $index => $line) {
            $found[$index] = $this->matcher->candidates($user, $line['label'], $catalog, $request->store, $line['barcode'], $request->chain, $ranks, $line['unitPrice'], $line['unit'] ?? CourseProduct::UNIT_PIECE);
        }

        return $found;
    }

    public static function getDefaultPriority(): int
    {
        return 100;
    }
}
