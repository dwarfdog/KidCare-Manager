<?php

namespace App\Twig;

use App\Entity\User;
use App\Service\Course\Ai\CourseAiJournal;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Nombre de propositions de Claude qui attendent l'accord de l'utilisateur connecte (bandeau du journal de Claude en
 * haut des pages des Courses).
 */
final class CourseJournalExtension extends AbstractExtension
{
    public function __construct(
        private readonly CourseAiJournal $journal,
        private readonly Security $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('course_journal_pending', $this->pending(...))];
    }

    public function pending(): int
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->journal->pendingCount($user) : 0;
    }
}
