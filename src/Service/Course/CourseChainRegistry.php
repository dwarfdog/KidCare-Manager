<?php

namespace App\Service\Course;

use App\Entity\CourseChain;
use App\Entity\User;
use App\Repository\CourseChainRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Les enseignes de l'utilisateur, deduites de ses magasins: une fiche par enseigne, qui porte son logo.
 */
final class CourseChainRegistry implements ResetInterface
{
    /** @var array<int, array<string, CourseChain>> */
    private array $maps = [];

    public function __construct(
        private readonly CourseChainRepository $chains,
        private readonly CourseStoreRepository $stores,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu avant ne sert
     * apres.
     */
    public function reset(): void
    {
        $this->maps = [];
    }

    /**
     * Cree la fiche des enseignes qui n'en ont pas encore.
     *
     * @return array<string, CourseChain> enseignes par cle
     */
    public function sync(User $user): array
    {
        $map = $this->chains->mapForUser($user);
        $created = false;
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $name = CourseChains::of($store, $this->encryption->decrypt($store->getEncryptedName()));
            $key = CourseChain::keyOf($name);
            if ($key === '' || isset($map[$key])) {
                continue;
            }
            $map[$key] = (new CourseChain())->setUser($user)->setName($name);
            $this->entityManager->persist($map[$key]);
            $created = true;
        }
        if ($created) {
            $this->entityManager->flush();
        }
        ksort($map);

        return $this->maps[(int) $user->getId()] = $map;
    }

    /** @return array<string, ?string> identifiant du logo par cle d'enseigne (lecture seule) */
    public function logos(User $user): array
    {
        $this->maps[(int) $user->getId()] ??= $this->chains->mapForUser($user);

        return array_map(static fn (CourseChain $chain): ?string => $chain->getPictureRef(), $this->maps[(int) $user->getId()]);
    }
}
