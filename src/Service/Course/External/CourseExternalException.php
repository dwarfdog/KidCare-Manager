<?php

namespace App\Service\Course\External;

/**
 * Echec d'un appel a un service exterieur (OpenStreetMap, Open Prices, Open Food Facts), avec un
 * message a montrer tel quel a l'utilisateur.
 */
final class CourseExternalException extends \RuntimeException
{
}
