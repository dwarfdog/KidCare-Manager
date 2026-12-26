<?php

namespace App\Service\Course;

use Symfony\Component\Lock\LockInterface;

/**
 * Prise d'un verrou partagee dans un processus: deux services qui s'appellent l'un l'autre peuvent le prendre chacun de
 * leur cote. Le verrou n'est rendu aux autres processus qu'une fois toutes les prises rendues.
 *
 * Rendre une prise qui n'a pas ete obtenue est sans effet.
 */
final class CourseSharedLock implements LockInterface
{
    private bool $held = false;

    /** @param \ArrayObject<string, int> $counts nombre de prises en cours par nom de verrou, commun au processus */
    public function __construct(
        private readonly LockInterface $lock,
        private readonly \ArrayObject $counts,
        private readonly string $name,
    ) {
    }

    public function __destruct()
    {
        $this->release();
    }

    public function acquire(bool $blocking = false): bool
    {
        if ($this->held) {
            return true;
        }
        $count = $this->counts[$this->name] ?? 0;
        if ($count === 0 && !$this->lock->acquire($blocking)) {
            return false;
        }
        $this->counts[$this->name] = $count + 1;

        return $this->held = true;
    }

    public function refresh(?float $ttl = null): void
    {
        $this->lock->refresh($ttl);
    }

    public function isAcquired(): bool
    {
        return $this->held;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->held = false;
        $count = ($this->counts[$this->name] ?? 1) - 1;
        $this->counts[$this->name] = $count;
        if ($count === 0) {
            $this->lock->release();
        }
    }

    public function isExpired(): bool
    {
        return $this->lock->isExpired();
    }

    public function getRemainingLifetime(): ?float
    {
        return $this->lock->getRemainingLifetime();
    }
}
