<?php

namespace App\Service\Course\Ai;

use App\Entity\User;
use App\Service\Course\CourseBackgroundReader;

/**
 * Lance a part la recherche des produits qui viennent d'entrer au catalogue, quand la recherche
 * automatique est active et que le plafond du mois n'est pas atteint. La page n'attend pas.
 */
final class CourseProductResearchLauncher
{
    public function __construct(
        private readonly CourseProductResearcher $researcher,
        private readonly CourseBackgroundReader $background,
    ) {
    }

    /** @return bool vrai quand une recherche a ete lancee */
    public function launchIfDue(User $user): bool
    {
        if ($this->researcher->automaticAllowance($user) === 0 || $this->researcher->pending($user, 1) === []) {
            return false;
        }

        return $this->background->launchCommand(['app:courses:research-products', '--auto', '--user=' . $user->getId()]);
    }

    /** Lance a part la recherche de tous les produits jamais recherches, a la demande de l'utilisateur. */
    public function launchAll(User $user): bool
    {
        return $this->background->launchCommand(['app:courses:research-products', '--user=' . $user->getId()]);
    }
}
