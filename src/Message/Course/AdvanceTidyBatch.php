<?php

namespace App\Message\Course;

/**
 * Verifier aupres d'Anthropic si les rangements complets envoyes par lot sont termines (aucun appel payant, sauf
 * l'envoi de la suite d'une grande famille).
 */
final class AdvanceTidyBatch implements CourseTask
{
}
