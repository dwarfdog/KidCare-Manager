<?php

namespace App\Service\Course\Ai;

/** La demande n'a pas ete lancee: pas de palier paye, ou budget du mois insuffisant. Le message se montre tel quel. */
final class CourseAiBudgetException extends CourseAiException
{
}
