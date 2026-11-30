<?php

namespace App\Service;

final class ApplicationSettings
{
    public function __construct(
        private readonly string $currency,
        private readonly string $defaultCareStart,
        private readonly string $defaultCareEnd,
        private readonly int $defaultCareMeals,
    ) {
    }

    /** Devise telle qu'elle s'affiche: le code EUR du reglage devient le symbole, comme dans la banque. */
    public function currency(): string
    {
        return strtoupper(trim($this->currency)) === 'EUR' ? '€' : $this->currency;
    }

    public function defaultCareStart(): string
    {
        return $this->defaultCareStart;
    }

    public function defaultCareEnd(): string
    {
        return $this->defaultCareEnd;
    }

    public function defaultCareMeals(): int
    {
        return max(0, $this->defaultCareMeals);
    }
}
