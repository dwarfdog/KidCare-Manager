<?php

namespace App\Service\Course\Ai;

/**
 * Echec d'une lecture par Claude, avec un message a montrer tel quel a l'utilisateur.
 *
 * Une demande a plusieurs tours peut echouer apres des tours deja rendus, donc deja factures: ce qu'ils
 * ont consomme voyage avec l'exception (spent()), pour que le budget du compte le compte quand meme.
 */
class CourseAiException extends \RuntimeException
{
    /** @var array<string, mixed> */
    private array $spent = [];

    private bool $unanswered = false;

    /**
     * La demande est partie mais sa reponse n'est jamais arrivee: elle a pu etre facturee, son cout reel est inconnu.
     */
    public function withoutReply(): static
    {
        $this->unanswered = true;

        return $this;
    }

    public function isUnanswered(): bool
    {
        return $this->unanswered;
    }

    private bool $passing = false;

    /**
     * Refus passager (service sature, connexion jamais etablie): rien n'a ete traite, la meme demande peut repartir
     * plus tard.
     */
    public function passing(): static
    {
        $this->passing = true;

        return $this;
    }

    public function isPassing(): bool
    {
        return $this->passing;
    }

    /**
     * @param array<string, mixed> $spent modele et compteurs de l'appel (inputTokens, cachedTokens, cacheWriteTokens, outputTokens, webSearches)
     */
    public function withSpent(array $spent): static
    {
        $this->spent = $spent;

        return $this;
    }

    /** @return array<string, mixed> vide quand rien n'a ete consomme avant l'echec */
    public function spent(): array
    {
        return (int) ($this->spent['inputTokens'] ?? 0) + (int) ($this->spent['cachedTokens'] ?? 0) + (int) ($this->spent['cacheWriteTokens'] ?? 0) + (int) ($this->spent['outputTokens'] ?? 0) + (int) ($this->spent['webSearches'] ?? 0) > 0 ? $this->spent : [];
    }
}
