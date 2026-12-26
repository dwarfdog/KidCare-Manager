<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\User;

/**
 * Cherche, sans IA, les articles du catalogue qui sont sans doute le meme, crees deux fois parce que le
 * libelle du ticket a ete lu ou ecrit autrement (« GT YORRE EAU GAZEU.. » et « ST YORRE EAU GAZEU.. »).
 * Ce ne sont que des propositions (page « Rapprochements proposés »): rien n'est jamais reuni d'office sur
 * une ressemblance.
 *
 * Une paire est proposee quand:
 *  1. dans une meme enseigne, les deux articles portent des libelles presque identiques (note d'au moins
 *     SAME_CHAIN, App\Service\Course\CourseLabelSimilarity); ou
 *  2. ils sont du meme type de produit et leurs libelles (ou leurs noms) sont proches (note d'au moins SAME_TYPE),
 *     dans n'importe quelle enseigne.
 * Jamais quand une information connue des deux les distingue: deux contenus connus et differents (la bouteille et
 * le pack), deux nombres d'unites differents, deux marques differentes, deux precisions differentes.
 */
final class CourseDuplicateFinder
{
    public const SAME_CHAIN = 0.90;
    public const SAME_TYPE = 0.80;

    public function __construct(
        private readonly CourseProductMatcher $matcher,
        private readonly CourseArticles $articles,
    ) {
    }

    /**
     * @return list<array{0: CourseProduct, 1: CourseProduct, 2: string}> paires et leur raison, les plus ressemblantes d'abord
     */
    public function pairs(User $user): array
    {
        $catalog = $this->matcher->buildCatalog($user);
        // Index: cle de tri rapide -> rangs des articles qui la portent.
        $byKey = [];
        foreach ($catalog as $index => $entry) {
            foreach ($entry['texts'] ?? [] as $text) {
                if ($text['kind'] === 'display') {
                    continue;
                }
                foreach (array_keys($text['parsed']['keys']) as $key) {
                    $byKey[$key][$index] = true;
                }
            }
        }
        $pairs = [];
        foreach ($catalog as $index => $entry) {
            $near = [];
            foreach ($entry['texts'] ?? [] as $text) {
                foreach (array_keys($text['parsed']['keys']) as $key) {
                    $near += $byKey[$key] ?? [];
                }
            }
            foreach (array_keys($near) as $other) {
                if ($other <= $index || !$this->compatible($entry['product'], $catalog[$other]['product'])) {
                    continue;
                }
                $found = $this->resemblance($entry, $catalog[$other]);
                if ($found !== null) {
                    $pairs[] = [$entry['product'], $catalog[$other]['product'], $found['reason'], $found['score']];
                }
            }
        }
        usort($pairs, static fn (array $a, array $b): int => $b[3] <=> $a[3]);

        return array_map(static fn (array $pair): array => [$pair[0], $pair[1], $pair[2]], $pairs);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     *
     * @return array{reason: string, score: float}|null
     */
    private function resemblance(array $a, array $b): ?array
    {
        $sameType = $a['product']->getGroup() !== null && !$a['product']->getGroup()->isArchived() && $a['product']->getGroup() === $b['product']->getGroup();
        $best = null;
        foreach ($a['texts'] as $one) {
            foreach ($b['texts'] as $two) {
                if ($one['kind'] === 'display' || $two['kind'] === 'display' || $one['kind'] === 'german' || $two['kind'] === 'german') {
                    continue;
                }
                $sameChain = $one['kind'] === 'label' && $two['kind'] === 'label' && $one['chain'] !== null && $one['chain'] !== '' && $one['chain'] === $two['chain'];
                if (!$sameChain && !$sameType) {
                    continue;
                }
                if ($one['normalized'] !== $two['normalized'] && !CourseLabelSimilarity::near($one['parsed'], $two['parsed'])) {
                    continue;
                }
                $score = CourseLabelSimilarity::compare($one['parsed'], $two['parsed'])['score'];
                if ($score < ($sameChain ? self::SAME_CHAIN : self::SAME_TYPE)) {
                    continue;
                }
                // A note egale, la raison la plus parlante: la meme enseigne.
                if ($best === null || [$score, $sameChain] > [$best['score'], $best['sameChain']]) {
                    $best = ['score' => $score, 'sameChain' => $sameChain, 'one' => $one, 'two' => $two];
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $labels = $best['one']['normalized'] === $best['two']['normalized']
            ? sprintf('le même libellé (« %s »)', $best['one']['shown'])
            : sprintf('des libellés presque identiques (« %s » et « %s »)', $best['one']['shown'], $best['two']['shown']);
        if ($best['sameChain']) {
            $stores = array_values(array_unique(array_filter([$best['one']['storeName'], $best['two']['storeName']])));
            $reason = sprintf('Dans la même enseigne (tickets de %s), ces deux articles portent %s.', implode(' et de ', $stores), $labels);
        } else {
            $reason = sprintf('Même type de produit (« %s »), contenus compatibles, et %s.', $this->articles->typeName($a['product']) ?? '', $labels);
        }

        return ['reason' => $reason, 'score' => $best['score']];
    }

    /**
     * Faux quand une information connue des deux articles les distingue: contenu, nombre d'unites, marque ou precision.
     */
    private function compatible(CourseProduct $a, CourseProduct $b): bool
    {
        if ($a->getPackageQuantity() !== null && $b->getPackageQuantity() !== null && $a->getContentUnit() !== null && $b->getContentUnit() !== null) {
            $converted = CourseUnits::convert((float) $b->getPackageQuantity(), $b->getContentUnit(), $a->getContentUnit());
            if ($converted === null || abs($converted - (float) $a->getPackageQuantity()) >= 0.0005) {
                return false;
            }
        }
        if ($a->getUnitCount() !== null && $b->getUnitCount() !== null && abs($a->getUnitCount() - $b->getUnitCount()) >= 0.0005) {
            return false;
        }
        foreach ([[$this->articles->brand($a), $this->articles->brand($b)], [$this->articles->precision($a), $this->articles->precision($b)]] as [$one, $two]) {
            [$one, $two] = [CourseProductOrganizer::key((string) $one), CourseProductOrganizer::key((string) $two)];
            if ($one !== '' && $two !== '' && $one !== $two) {
                return false;
            }
        }

        return true;
    }
}
