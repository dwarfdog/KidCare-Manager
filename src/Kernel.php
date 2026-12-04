<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Les dates de l'application (« aujourd'hui », periodes de salaire, mois du budget Claude, dates des
     * tickets) suivent l'heure de Paris, quel que soit le reglage de PHP sur la machine qui l'heberge
     * (decision du 04/12/2026). Pose ici pour valoir autant pour les pages que pour les commandes.
     */
    public function boot(): void
    {
        date_default_timezone_set('Europe/Paris');
        parent::boot();
    }
}
