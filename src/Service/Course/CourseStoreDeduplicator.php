<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\CourseStoreAliasRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Magasins saisis ou lus deux fois sous des ecritures differentes.
 *
 * Les doubles surs (App\Service\Course\CourseChains::sameShop) et ceux qui se ressemblent seulement sont proposes; rien
 * n'est reuni sans confirmation. Un hypermarche et son Drive restent deux magasins.
 */
final class CourseStoreDeduplicator
{
    public function __construct(
        private readonly CourseStoreRepository $stores,
        private readonly CourseStoreAliasRepository $aliases,
        private readonly CourseStoreManager $storeManager,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseReceiptOperationLabel $operationLabels,
    ) {
    }

    /**
     * @return array{
     *     sure: list<array{keep: CourseStore, keepName: string, name: string, chain: ?string, drops: list<array{store: CourseStore, name: string, receipts: int}>, receipts: int}>,
     *     proposed: list<array{a: CourseStore, aName: string, b: CourseStore, bName: string}>
     * }
     */
    public function plan(User $user): array
    {
        $stores = $this->stores->findActiveForUser($user);
        usort($stores, static fn (CourseStore $a, CourseStore $b): int => $a->getId() <=> $b->getId());
        $names = [];
        foreach ($stores as $store) {
            $names[$store->getId()] = $this->storeManager->name($store);
        }
        $receipts = [];
        foreach ($this->entityManager->createQuery(sprintf('SELECT IDENTITY(r.store) AS store, COUNT(r.id) AS total FROM %s r WHERE r.user = :user AND r.archivedAt IS NULL AND r.store IS NOT NULL GROUP BY r.store', CourseReceipt::class))->setParameter('user', $user)->getArrayResult() as $row) {
            $receipts[(int) $row['store']] = (int) $row['total'];
        }

        // Regroupement des doubles surs (A = B et B = C donnent un seul groupe).
        $cluster = [];
        foreach ($stores as $store) {
            $cluster[$store->getId()] = $store->getId();
        }
        $root = static function (int $id) use (&$cluster): int {
            while ($cluster[$id] !== $id) {
                $id = $cluster[$id];
            }

            return $id;
        };
        $proposed = [];
        foreach ($stores as $index => $a) {
            foreach (array_slice($stores, $index + 1) as $b) {
                if (CourseChains::sameShop($names[$a->getId()], $names[$b->getId()])) {
                    $cluster[$root((int) $b->getId())] = $root((int) $a->getId());
                } elseif (CourseChains::lookAlike($names[$a->getId()], $a->getChain(), $names[$b->getId()], $b->getChain())) {
                    $proposed[] = ['a' => $a, 'aName' => $names[$a->getId()], 'b' => $b, 'bName' => $names[$b->getId()]];
                }
            }
        }
        $groups = [];
        foreach ($stores as $store) {
            $groups[$root((int) $store->getId())][] = $store;
        }

        $sure = [];
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            // Garde: le magasin qui porte le plus de tickets, le plus ancien en cas d'egalite.
            usort($members, static fn (CourseStore $a, CourseStore $b): int => [$receipts[$b->getId()] ?? 0, $a->getId()] <=> [$receipts[$a->getId()] ?? 0, $b->getId()]);
            $keep = array_shift($members);
            // Nom: l'ecriture la plus longue du groupe (« Super U Centre-Ville » plutot que « SuperU CentreVille »).
            $name = $names[$keep->getId()];
            $chain = $keep->getChain();
            foreach ($members as $member) {
                if (mb_strlen($names[$member->getId()]) > mb_strlen($name)) {
                    $name = $names[$member->getId()];
                }
                // Chaine: l'ecriture en plusieurs mots ("Auchan Drive" plutot que "AuchanDrive").
                if (substr_count(trim((string) $member->getChain()), ' ') > substr_count(trim((string) $chain), ' ')) {
                    $chain = $member->getChain();
                }
            }
            $sure[] = [
                'keep' => $keep,
                'keepName' => $names[$keep->getId()],
                'name' => $name,
                'chain' => $chain,
                'drops' => array_map(static fn (CourseStore $member): array => ['store' => $member, 'name' => $names[$member->getId()], 'receipts' => $receipts[$member->getId()] ?? 0], $members),
                'receipts' => $receipts[$keep->getId()] ?? 0,
            ];
        }
        // Une paire proposee dont les deux magasins finissent dans le meme groupe sur est retiree.
        $proposed = array_values(array_filter($proposed, static fn (array $pair): bool => $root((int) $pair['a']->getId()) !== $root((int) $pair['b']->getId())));

        return ['sure' => $sure, 'proposed' => $proposed];
    }

    /** @return list<array{id: int, name: string, chain: ?string, country: string, receipts: int, usual: bool}> */
    public function listing(User $user): array
    {
        $receipts = [];
        foreach ($this->entityManager->createQuery(sprintf('SELECT IDENTITY(r.store) AS store, COUNT(r.id) AS total FROM %s r WHERE r.user = :user AND r.archivedAt IS NULL AND r.store IS NOT NULL GROUP BY r.store', CourseReceipt::class))->setParameter('user', $user)->getArrayResult() as $row) {
            $receipts[(int) $row['store']] = (int) $row['total'];
        }
        $rows = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $rows[] = ['id' => (int) $store->getId(), 'name' => $this->storeManager->name($store), 'chain' => $store->getChain(), 'country' => $store->getCountry(), 'receipts' => $receipts[$store->getId()] ?? 0, 'usual' => $store->isUsual()];
        }
        usort($rows, static fn (array $a, array $b): int => CourseOrder::compare($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Reunit les doubles surs.
     *
     * Les tickets, offres, prix et libelles appris suivent le magasin garde.
     *
     * @param list<string>|null $only identifiants publics d'un seul groupe, le magasin garde en premier; un groupe qui n'est
     *                                plus exactement celui-la n'est pas reuni. Null: tous les groupes
     *
     * @return list<string> une phrase par magasin garde
     */
    public function apply(User $user, ?array $only = null): array
    {
        $done = [];
        foreach ($this->plan($user)['sure'] as $group) {
            if ($only !== null && $only !== [$group['keep']->getPublicId(), ...array_map(static fn (array $drop): string => $drop['store']->getPublicId(), $group['drops'])]) {
                continue;
            }
            $moved = 0;
            $merged = [];
            foreach ($group['drops'] as $drop) {
                $moved += $this->storeManager->merge($user, $drop['store'], $group['keep']);
                $merged[] = $drop['name'];
            }
            $this->rename($user, $group['keep'], $group['name']);
            $group['keep']->setChain($group['chain']);
            $this->entityManager->flush();
            $done[] = FrenchCount::format('%s : réuni avec %s (%d ticket(s) déplacé(s))', $group['name'], implode(', ', $merged), $moved);
        }

        return $done;
    }

    /** Renomme un magasin; son ancien nom reste un en-tete de ticket reconnu. */
    public function rename(User $user, CourseStore $store, string $name): void
    {
        $name = trim($name);
        $old = $this->storeManager->name($store);
        if ($name === '' || $name === $old) {
            return;
        }
        $label = CourseStoreAlias::normalize($old);
        if ($label !== '' && $this->aliases->findOneForUserByLabel($user, $label) === null) {
            $this->entityManager->persist((new CourseStoreAlias())->setUser($user)->setStore($store)->setNormalizedLabel($label));
        }
        $this->operationLabels->remember($store);
        $store->setEncryptedName($this->encryption->encrypt($name) ?? $store->getEncryptedName());
        $this->entityManager->flush();
    }
}
