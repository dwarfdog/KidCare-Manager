<?php

namespace App\Message\Course;

/**
 * Travail de fond de la partie Courses, traite par la file (Symfony Messenger, transport « async »):
 * lecture d'un ticket, recherche des produits, prix du jour, preparation de l'image d'un ticket.
 * Un message ne porte que des identifiants: jamais de contenu de ticket ni de donnee personnelle.
 */
interface CourseTask
{
}
