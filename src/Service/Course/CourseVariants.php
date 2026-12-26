<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\User;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;

/**
 * Les declinaisons d'un meme produit: le meme article en plusieurs gouts, parfums ou tailles (« P'tit Déli · fraise ·
 * 150 g » et « P'tit Déli · framboise-cassis · 150 g »).
 *
 * Chaque declinaison reste un article a part, avec ses prix et ses promotions: ce service dit seulement lesquels vont
 * ensemble, pour les montrer cote a cote.
 *
 * Dans un type de produit, sont declinaisons l'un de l'autre:
 *  - deux articles en service de la meme marque et du meme contenu de paquet connu, dont les precisions sont
 *    donnees et differentes;
 *  - deux articles de la meme marque qui ont recu la reponse « Déclinaison différente » sur la page « Rapprochements
 *    proposés », meme quand le contenu manque d'un cote.
 * Jamais deux articles de la meme precision (ou tous deux sans precision), jamais un article sans marque.
 */
final class CourseVariants
{
    public function __construct(
        private readonly CourseProductRepository $products,
        private readonly CourseProductMergeSuggestionRepository $suggestions,
        private readonly CourseArticles $articles,
    ) {
    }

    /**
     * Les groupes de declinaisons d'un type de produit.
     *
     * @return list<list<CourseProduct>> chaque groupe compte au moins deux articles, du plus ancien au plus recent
     */
    public function groups(User $user, CourseProductGroup $type): array
    {
        if ($type->getUser() !== $user || $type->getId() === null) {
            return [];
        }

        return $this->build($user, array_values($this->products->findBy(['user' => $user, 'group' => $type, 'archivedAt' => null], ['id' => 'ASC'])));
    }

    /**
     * Les groupes de declinaisons de tous les types de produit d'un compte, en une fois (catalogue).
     *
     * @return array<int, list<list<CourseProduct>>> par identifiant de type de produit; un type sans declinaison n'y est pas
     */
    public function byType(User $user): array
    {
        $byType = [];
        foreach ($this->products->findActiveForUser($user) as $product) {
            $type = $product->getGroup();
            if ($type !== null && !$type->isArchived() && $type->getId() !== null) {
                $byType[(int) $type->getId()][] = $product;
            }
        }
        $answered = $this->suggestions->pairsAnswered($user, [CourseProductMergeSuggestion::STATUS_VARIANT]);
        $groups = [];
        foreach ($byType as $typeId => $members) {
            $found = count($members) > 1 ? $this->build($user, $members, $answered) : [];
            if ($found !== []) {
                $groups[$typeId] = $found;
            }
        }

        return $groups;
    }

    /**
     * Les groupes prets a montrer: « P'tit Déli · 150 g » et « 2 déclinaisons : fraise, framboise-cassis ».
     *
     * Le contenu n'est dit que s'il est le meme pour toutes. Les declinaisons sont dans l'ordre alphabetique de leur
     * precision.
     *
     * @return array<string, list<array{id: string, title: string, count: string, text: string, ids: list<string>}>> par identifiant
     *                                                                                                             public de type; id et ids: identifiants publics d'articles
     */
    public function shown(User $user, ?CourseProductGroup $type = null): array
    {
        $shown = [];
        foreach ($type !== null ? [$this->groups($user, $type)] : $this->byType($user) as $groups) {
            foreach ($groups as $products) {
                $names = [];
                foreach ($products as $product) {
                    $names[$product->getPublicId()] = (string) ($this->articles->precision($product) ?? 'sans précision');
                }
                uasort($names, CourseOrder::compare(...));
                $packs = array_values(array_unique(array_map(fn (CourseProduct $product): string => $this->articles->pack($product), $products)));
                $count = count($products) . ' déclinaisons';
                $shown[(string) $products[0]->getGroup()?->getPublicId()][] = [
                    'id' => (string) $products[0]->getPublicId(),
                    'title' => implode(' · ', array_filter([(string) $this->articles->brand($products[0]), count($packs) === 1 ? $packs[0] : ''], static fn (string $part): bool => $part !== '')),
                    'count' => $count,
                    'text' => $count . ' : ' . implode(', ', $names),
                    'ids' => array_map(strval(...), array_keys($names)),
                ];
            }
        }

        return $shown;
    }

    /**
     * Met les declinaisons d'un groupe cote a cote, a la place de la premiere rencontree, dans l'ordre du groupe; le reste ne bouge pas.
     *
     * @template T of array<string, mixed>
     *
     * @param list<T>                          $rows   chaque ligne porte l'identifiant public de son article dans « id »
     * @param list<array{ids: list<string>}> $groups
     *
     * @return list<T>
     */
    public static function together(array $rows, array $groups): array
    {
        $groupOf = [];
        foreach ($groups as $index => $group) {
            $groupOf += array_fill_keys($group['ids'], $index);
        }
        $byId = array_column($rows, null, 'id');
        $placed = [];
        $sorted = [];
        foreach ($rows as $row) {
            $index = $groupOf[$row['id']] ?? null;
            if ($index === null) {
                $sorted[] = $row;
            } elseif (!isset($placed[$index])) {
                $placed[$index] = true;
                foreach ($groups[$index]['ids'] as $id) {
                    if (isset($byId[$id])) {
                        $sorted[] = $byId[$id];
                    }
                }
            }
        }

        return $sorted;
    }

    /**
     * @param list<CourseProduct>                $members  articles en service d'un meme type
     * @param list<array{0: int, 1: int}>|null $answered paires « Déclinaison différente » (null: lues ici)
     *
     * @return list<list<CourseProduct>>
     */
    private function build(User $user, array $members, ?array $answered = null): array
    {
        if (count($members) < 2) {
            return [];
        }
        $byId = [];
        $facts = [];
        foreach ($members as $product) {
            $id = (int) $product->getId();
            $byId[$id] = $product;
            $facts[$id] = [
                'brand' => CourseProductOrganizer::key((string) $this->articles->brand($product)),
                'precision' => CourseProductOrganizer::key((string) $this->articles->precision($product)),
                'content' => CourseSuggestionRules::contentKey(CourseSuggestionRules::content($product)),
            ];
        }
        $answered ??= $this->suggestions->pairsAnswered($user, [CourseProductMergeSuggestion::STATUS_VARIANT]);

        return array_map(static fn (array $ids): array => array_map(static fn (int $id): CourseProduct => $byId[$id], $ids), self::group($facts, $answered));
    }

    /**
     * La regle, sans base: rend les groupes de declinaisons d'un type.
     *
     * @param array<int, array{brand: string, precision: string, content: ?string}> $articles par identifiant: marque et precision
     *                                                                                        en cle de comparaison (vide: absente), cle du contenu connu ou null
     * @param list<array{0: int, 1: int}>                                           $answered paires « Déclinaison différente »
     *
     * @return list<list<int>> groupes d'au moins deux identifiants, en ordre croissant
     */
    public static function group(array $articles, array $answered = []): array
    {
        ksort($articles);
        $ids = array_keys($articles);
        $pairs = [];
        // Meme marque, meme contenu connu, deux precisions donnees et differentes.
        foreach ($ids as $index => $a) {
            foreach (array_slice($ids, $index + 1) as $b) {
                [$one, $two] = [$articles[$a], $articles[$b]];
                if ($one['brand'] !== '' && $one['brand'] === $two['brand'] && $one['content'] !== null && $one['content'] === $two['content']
                    && $one['precision'] !== '' && $two['precision'] !== '' && $one['precision'] !== $two['precision']) {
                    $pairs[] = [$a, $b];
                }
            }
        }
        // Reponse saisie manuellement: le contenu peut manquer, pas la marque, et les precisions ne sont pas les memes.
        foreach ($answered as [$a, $b]) {
            if (isset($articles[$a], $articles[$b]) && $a !== $b && $articles[$a]['brand'] !== '' && $articles[$a]['brand'] === $articles[$b]['brand'] && $articles[$a]['precision'] !== $articles[$b]['precision']) {
                $pairs[] = [$a, $b];
            }
        }
        // Un groupe ne reunit jamais deux articles de la meme precision: une paire qui le ferait est laissee de cote.
        $groupOf = array_combine($ids, $ids) ?: [];
        $members = array_map(static fn (int $id): array => [$id], $groupOf);
        foreach ($pairs as [$a, $b]) {
            [$first, $second] = [$groupOf[$a], $groupOf[$b]];
            if ($first === $second) {
                continue;
            }
            $precisions = array_map(static fn (int $id): string => $articles[$id]['precision'], [...$members[$first], ...$members[$second]]);
            if (count(array_unique($precisions)) !== count($precisions)) {
                continue;
            }
            foreach ($members[$second] as $id) {
                $groupOf[$id] = $first;
                $members[$first][] = $id;
            }
            unset($members[$second]);
        }
        $groups = [];
        foreach ($members as $group) {
            if (count($group) > 1) {
                sort($group);
                $groups[] = $group;
            }
        }
        usort($groups, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $groups;
    }
}
