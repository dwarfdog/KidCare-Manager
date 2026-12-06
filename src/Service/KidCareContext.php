<?php

namespace App\Service;

use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\NannyRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Nounou "courante" de la partie Nounou: la derniere dont un ecran a ete ouvert, sinon la premiere.
 * Elle sert aux liens du menu (indisponibilites, documents, calendrier), qui portent sur une nounou.
 */
final class KidCareContext
{
    private const SESSION_KEY = 'kidcare.current_nanny';

    public function __construct(
        private readonly NannyRepository $nannies,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** @return Nanny[] nounous rattachees, par ordre alphabetique */
    public function nannies(User $user): array
    {
        return $this->nannies->findAssignedToUser($user);
    }

    public function current(User $user): ?Nanny
    {
        $nannies = $this->nannies($user);
        $remembered = $this->requestStack->getMainRequest()?->hasSession() ? $this->requestStack->getSession()->get(self::SESSION_KEY) : null;
        foreach ($nannies as $nanny) {
            if ($nanny->getPublicId() === $remembered) {
                return $nanny;
            }
        }

        return $nannies[0] ?? null;
    }

    public function remember(Nanny $nanny): void
    {
        if ($this->requestStack->getMainRequest()?->hasSession()) {
            $this->requestStack->getSession()->set(self::SESSION_KEY, $nanny->getPublicId());
        }
    }
}
