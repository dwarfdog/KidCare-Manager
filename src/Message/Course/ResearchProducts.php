<?php

namespace App\Message\Course;

/** Rechercher avec Claude les produits jamais recherches d'un compte (appel payant). */
final class ResearchProducts implements CourseTask
{
    /** @param bool $auto recherche automatique: seulement si elle est active dans les reglages */
    public function __construct(public readonly int $userId, public readonly bool $auto)
    {
    }
}
