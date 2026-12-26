<?php

namespace App\Service\Course;

/**
 * Action qui ecrit dans une liste de courses: lecture et ecriture se font dans une seule transaction, ouverte avant de
 * charger quoi que ce soit (voir App\EventSubscriber\CourseListWriteSubscriber).
 *
 * Sans effet sur une requete GET.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class CourseListWrite
{
    /** @param string $back route d'une page, montree avec un message quand la base reste prise; un appel d'ecran recoit du JSON */
    public function __construct(
        public readonly string $back = 'app_courses_shopping_lists',
    ) {
    }
}
