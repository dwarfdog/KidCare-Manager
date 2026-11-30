<?php

namespace App\Exception;

/**
 * La modification d'une garde est possible mais demande l'accord explicite de l'utilisateur:
 * elle chevauche une autre garde ("overlap") ou touche un mois deja solde ("settled").
 */
final class CareConfirmationRequired extends \DomainException
{
    public const OVERLAP = 'overlap';
    public const SETTLED = 'settled';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
