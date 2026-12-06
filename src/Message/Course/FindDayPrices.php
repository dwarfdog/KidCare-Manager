<?php

namespace App\Message\Course;

/** Chercher avec Claude les prix du jour d'une liste dans des magasins (appel payant). */
final class FindDayPrices implements CourseTask
{
    /** @param list<string> $storePublicIds */
    public function __construct(public readonly string $listPublicId, public readonly array $storePublicIds)
    {
    }
}
