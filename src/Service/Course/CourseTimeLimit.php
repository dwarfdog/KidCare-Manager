<?php

namespace App\Service\Course;

/**
 * Donne plus de temps a une demande longue (lecture d'un ticket, demande a Claude), sans jamais en retirer: en ligne de
 * commande PHP n'a pas de limite, et en poser une arreterait tout le processus (tests, ouvrier) pendant le travail
 * suivant.
 */
final class CourseTimeLimit
{
    public static function allow(int $seconds): void
    {
        if ((int) ini_get('max_execution_time') > 0) {
            @set_time_limit($seconds);
        }
    }
}
