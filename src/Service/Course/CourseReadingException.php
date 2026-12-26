<?php

namespace App\Service\Course;

/**
 * Un fichier de ticket ne peut pas etre pris ou lu, et le message le dit a l'utilisateur: phrase francaise, sans chemin
 * du serveur, nom de reglage ni erreur technique (celle-ci va au journal, par getPrevious()).
 *
 * Toute autre exception est une panne: son message ne se montre jamais.
 */
final class CourseReadingException extends \RuntimeException
{
    /** Ce que l'ecran dit d'un echec: le message prevu pour lui, ou $otherwise pour une panne. */
    public static function shown(\Throwable $exception, string $otherwise): string
    {
        return $exception instanceof self ? $exception->getMessage() : $otherwise;
    }
}
