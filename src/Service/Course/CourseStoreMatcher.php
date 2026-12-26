<?php

namespace App\Service\Course;

use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\CourseStoreAliasRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Auto-suggestion du magasin a partir de l'en-tete detecte sur un ticket, via les alias appris
 * (App\Entity\CourseStoreAlias) puis une correspondance floue "contient" sur le nom des magasins actifs.
 *
 * Meme principe que App\Service\Course\CourseProductMatcher.
 */
final class CourseStoreMatcher implements ResetInterface
{
    public function __construct(
        private readonly CourseStoreAliasRepository $aliases,
        private readonly CourseStoreRepository $stores,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->pending = [];
    }

    /**
     * Correspondance sure seulement: en-tete deja associe a un magasin, ou nom de magasin identique.
     *
     * C'est la seule admise quand un ticket est confirme sans relecture ("Auchan" n'est pas "Auchan Drive").
     */
    public function matchExact(User $user, ?string $storeNameGuess): ?CourseStore
    {
        if ($storeNameGuess === null || trim($storeNameGuess) === '') {
            return null;
        }
        $normalized = CourseStoreAlias::normalize($storeNameGuess);
        $alias = $this->aliases->findOneForUserByLabel($user, $normalized);
        if ($alias !== null && $alias->getStore() !== null && !$alias->getStore()->isArchived()) {
            return $alias->getStore();
        }
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if (CourseStoreAlias::normalize($this->encryption->decrypt($store->getEncryptedName())) === $normalized) {
                return $store;
            }
        }
        // Meme nom ecrit autrement: accents, majuscules, tirets, espaces.
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if (CourseChains::sameShop($storeNameGuess, $this->encryption->decrypt($store->getEncryptedName()))) {
                return $store;
            }
        }

        return null;
    }

    /**
     * Correspondance sure ou, a defaut, approchee (un nom prolonge ou contient l'autre): une proposition pour la
     * relecture.
     */
    public function match(User $user, ?string $storeNameGuess): ?CourseStore
    {
        if ($storeNameGuess === null || trim($storeNameGuess) === '') {
            return null;
        }
        $exact = $this->matchExact($user, $storeNameGuess);
        if ($exact !== null) {
            return $exact;
        }
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if (CourseChains::extends($storeNameGuess, null, $this->encryption->decrypt($store->getEncryptedName()), $store->getChain())) {
                return $store;
            }
        }

        $normalized = CourseStoreAlias::normalize($storeNameGuess);
        $best = null;
        $bestLength = 0;
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $name = CourseStoreAlias::normalize($this->encryption->decrypt($store->getEncryptedName()));
            if ($name === '' || mb_strlen($name) < 3) {
                continue;
            }
            if ((CourseProductMatcher::containsWords($normalized, $name) || CourseProductMatcher::containsWords($name, $normalized)) && mb_strlen($name) > $bestLength) {
                $best = $store;
                $bestLength = mb_strlen($name);
            }
        }

        return $best;
    }

    /** @var array<string, CourseStoreAlias> alias appris pendant la requete en cours, pas encore enregistres */
    private array $pending = [];

    public function learn(User $user, string $storeNameGuess, CourseStore $store): void
    {
        $normalized = CourseStoreAlias::normalize($storeNameGuess);
        if ($normalized === '') {
            return;
        }

        $existing = $this->aliases->findOneForUserByLabel($user, $normalized) ?? (isset($this->pending[$normalized]) && $this->entityManager->contains($this->pending[$normalized]) ? $this->pending[$normalized] : null);
        if ($existing !== null) {
            if ($existing->getStore() !== $store) {
                $existing->setStore($store);
            }

            return;
        }

        $alias = (new CourseStoreAlias())
            ->setUser($user)
            ->setStore($store)
            ->setNormalizedLabel($normalized);

        $this->entityManager->persist($alias);
        $this->pending[$normalized] = $alias;
    }
}
