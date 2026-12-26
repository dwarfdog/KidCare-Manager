<?php

namespace App\Service\Course\Ai;

/**
 * La demande n'a pas ete lancee: pas de palier paye, ou budget du mois insuffisant. Le message est affichable tel quel.
 */
final class CourseAiBudgetException extends CourseAiException
{
}
