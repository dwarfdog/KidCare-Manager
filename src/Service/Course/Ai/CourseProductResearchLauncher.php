<?php

namespace App\Service\Course\Ai;

use App\Entity\User;
use App\Service\Course\CourseQueue;

/**
 * Lance a part la recherche des produits qui viennent d'entrer au catalogue, quand la recherche
 * automatique est active et que le budget Claude du compte est ouvert. La page n'attend pas: le travail
 * passe par la file (App\Service\Course\CourseQueue).
 */
final class CourseProductResearchLauncher
{
    public function __construct(
        private readonly CourseProductResearcher $researcher,
        private readonly CourseQueue $queue,
    ) {
    }

    /** @return bool vrai quand une recherche a ete lancee */
    public function launchIfDue(User $user): bool
    {
        if ($this->researcher->automaticAllowance($user) === 0 || $this->researcher->pending($user, 1) === []) {
            return false;
        }

        return $this->queue->research($user, true);
    }

    /** Lance a part la recherche de tous les produits jamais recherches, a la demande de l'utilisateur. */
    public function launchAll(User $user): bool
    {
        return $this->queue->research($user, false);
    }
}
