<?php

namespace App\Repository;

use App\Entity\CourseLineHint;
use App\Entity\User;
use App\Service\Course\CourseTextKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseLineHint> */
class CourseLineHintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly CourseTextKey $keys)
    {
        parent::__construct($registry, CourseLineHint::class);
    }

    /**
     * Les indices gardes pour des libelles d'une enseigne, en une requete.
     *
     * @param list<string> $hashes empreintes des libelles (CourseLineHint::hash())
     *
     * @return array<string, CourseLineHint> par empreinte
     */
    public function findForLabels(User $user, string $chainKey, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }
        $wanted = [];
        foreach (array_unique($hashes) as $hash) {
            $wanted[$this->keys->ofHint((int) $user->getId(), $chainKey, $hash)] = $hash;
        }
        $found = [];
        foreach ($this->findBy(['user' => $user, 'hintKey' => array_keys($wanted)]) as $hint) {
            $found[$wanted[$hint->getHintKey()]] = $hint;
        }

        return $found;
    }
}
