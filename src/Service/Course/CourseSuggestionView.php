<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\User;
use App\Repository\CourseReceiptLineRepository;

/**
 * Ce que la page « Rapprochements proposés » dit d'une paire au-dela des deux fiches: ce que valent leurs contenus l'un
 * par rapport a l'autre (les memes, un seul connu, deux formats, deux choses qui ne se comparent pas), et, pour chaque
 * fiche, son dernier prix ramene a l'unite de comparaison de son type (un contenu faux s'y repere: un prix au kilo
 * absurde, ou pas de prix du tout).
 *
 * La page montre une paire a la fois et, d'abord, ce qui differe entre les deux fiches: rows() rend chaque
 * renseignement des deux fiches cote a cote, avec « same » quand il est le meme des deux cotes (replie a l'ecran).
 */
final class CourseSuggestionView
{
    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CourseArticles $articles,
        private readonly CourseArticlePicker $picker,
        private readonly CourseProductManager $productManager,
        private readonly CourseReceiptLineRepository $lines,
    ) {
    }

    /**
     * @param iterable<CourseProductMergeSuggestion> $suggestions
     *
     * @return array<string, array{contents: array<string, mixed>, product: array<string, mixed>, target: array<string, mixed>, rows: list<array<string, mixed>>, gained: list<string>}> par identifiant public de proposition
     */
    public function pairs(User $user, iterable $suggestions): array
    {
        // Chaque article du catalogue, avec la fiche de son type: une seule passe pour toute la page.
        $index = [];
        foreach ($this->catalog->build($user)['entries'] as $entry) {
            foreach ($entry['articles'] as $article) {
                $index[$article['id']] = [$entry, $article];
            }
        }
        $purchases = $this->lines->countConfirmedByProduct($user);
        $views = [];
        foreach ($suggestions as $suggestion) {
            [$source, $target] = [$suggestion->getProduct(), $suggestion->getTarget()];
            if ($source === null || $target === null) {
                continue;
            }
            $sides = ['product' => $this->side($source, $index[$source->getPublicId()] ?? null), 'target' => $this->side($target, $index[$target->getPublicId()] ?? null)];
            $profiles = ['product' => $this->picker->profile($user, $source), 'target' => $this->picker->profile($user, $target)];
            foreach (['product' => $source, 'target' => $target] as $key => $product) {
                $profile = $profiles[$key];
                $sides[$key] += [
                    'type' => $profile['type'] ?? $this->articles->typeName($product),
                    'name' => $profile['name'] ?? $this->articles->label($product),
                    'image' => $profile['image'] ?? null,
                    'pack' => $profile['pack'] ?? $this->articles->pack($product),
                    'bought' => $purchases[(int) $product->getId()] ?? 0,
                ];
            }
            $views[$suggestion->getPublicId()] = [
                'contents' => $this->contents($source, $target),
                'product' => $sides['product'],
                'target' => $sides['target'],
                'rows' => $this->rows(['product' => $source, 'target' => $target], $sides, $profiles),
                'gained' => $this->gained($profiles['product'], $profiles['target']),
            ];
        }

        return $views;
    }

    /**
     * Les contenus des deux fiches, compares.
     *
     * @return array{state: string, source: string, target: string, alert: ?string, formats: ?string, confirm: bool, kept: string}
     *               alert: a dire en tete de la paire quand les contenus ne vont pas ensemble; formats: deux contenus
     *               connus et differents; confirm: reunir demande une confirmation explicite; kept: ce que deviennent les
     *               prix des achats repris (CourseProductManager::merge())
     */
    public function contents(CourseProduct $source, CourseProduct $target): array
    {
        $state = CourseSuggestionRules::contents(CourseSuggestionRules::content($source), CourseSuggestionRules::content($target));
        [$one, $two] = [$this->packText($source), $this->packText($target)];
        $alert = match ($state) {
            CourseSuggestionRules::CONTENT_INCOHERENT => sprintf('Les contenus diffèrent : %s d\'un côté, %s de l\'autre.', $one, $two),
            CourseSuggestionRules::CONTENT_MISSING => $one === ''
                ? sprintf('Le contenu manque sur la fiche qui serait reprise ; l\'autre indique %s.', $two)
                : sprintf('Le contenu manque sur la fiche qui serait gardée ; l\'autre indique %s.', $one),
            default => null,
        };
        $own = CoursePriceBook::productContent($source);
        $kept = $own !== null && !CourseUnits::sameContent($own, CoursePriceBook::productContent($target))
            ? sprintf('Les achats repris gardent « %s » : leur prix %s ne change pas.', CourseUnits::content($own['quantity'], $own['unit']), CourseUnits::family($own['unit']) === 'mass' ? 'au kilo' : 'au litre')
            : '';
        $count = $source->getUnitCount();
        if ($count !== null && !CourseUnits::sameCount($count, $target->getUnitCount())) {
            $kept = sprintf('%s leur nombre d\'unités (%s) : leur prix à l\'unité ne change pas.', $kept !== '' ? $kept . ' Ils gardent aussi' : 'Les achats repris gardent', CourseUnits::quantity($count, CourseProduct::UNIT_PIECE));
        }

        // Un achat dont le paquet n'a pas de nombre d'unites connu garde « 1 unité ». Compare « à l'unité » sans nom
        // d'unite, son prix vaut deja pour 1 piece; avec un nom, il se calcule avec ce nombre.
        $byPiece = CourseProductManager::countsByPiece($source, $target);
        if (CourseProductManager::keepsOneUnit($source, $target)) {
            $kept = trim($kept . ' Les achats repris, au nombre d\'unités inconnu, gardent « 1 unité » : ' . match (true) {
                !CourseProductManager::comparesByUnit($source, $target) => 'leur prix au kilo ou au litre ne dépend pas de ce nombre.',
                $byPiece => 'leur prix à l\'unité ne change pas.',
                default => 'leur prix à l\'unité est calculé avec ce nombre.',
            });
        } elseif ($byPiece && CourseProductManager::takesCount($source, $target) && !CourseUnits::sameCount($count, 1.0)) {
            $kept = trim($kept . ' Les achats déjà faits de la fiche gardée, au nombre d\'unités inconnu, gardent « 1 unité » : leur prix à l\'unité ne change pas.');
        }

        return [
            'state' => $state,
            'source' => $one,
            'target' => $two,
            'alert' => $alert,
            'formats' => $state === CourseSuggestionRules::CONTENT_DIFFERENT ? sprintf('Formats différents : %s et %s.', $one, $two) : null,
            'confirm' => in_array($state, [CourseSuggestionRules::CONTENT_INCOHERENT, CourseSuggestionRules::CONTENT_DIFFERENT], true),
            'kept' => $kept,
        ];
    }

    /**
     * Chaque renseignement des deux fiches, cote a cote.
     *
     * « same »: le meme des deux cotes (a une majuscule ou un accent pres); la page ne montre d'abord que les autres.
     *
     * @param array{product: CourseProduct, target: CourseProduct}                           $products
     * @param array{product: array<string, mixed>, target: array<string, mixed>}             $sides
     * @param array{product: array<string, mixed>|null, target: array<string, mixed>|null}   $profiles
     *
     * @return list<array{key: string, title: string, missing: string, product: list<array{text: string, tone: string}>, target: list<array{text: string, tone: string}>, same: bool}>
     */
    private function rows(array $products, array $sides, array $profiles): array
    {
        $line = static fn (?string $text, string $tone = ''): array => trim((string) $text) !== '' ? [['text' => trim((string) $text), 'tone' => $tone]] : [];
        $cells = [];
        foreach ($products as $key => $product) {
            $profile = $profiles[$key] ?? [];
            $side = $sides[$key];
            $price = [];
            if ($side['last'] !== null) {
                // Le prix dans l'unite de comparaison du type, puis le prix releve dont il vient.
                $price[] = $side['compare'] !== null ? ['text' => $side['compare'], 'tone' => 'strong'] : ['text' => 'non calculable avec le contenu de cette fiche', 'tone' => 'warn'];
                $price[] = ['text' => sprintf('Prix relevé : %s chez %s, le %s', CourseUnits::unitPrice($side['last']['unitPrice'], $side['last']['unit']), $side['last']['storeName'], $side['last']['date']->format('d/m/Y')), 'tone' => 'muted'];
            }
            $cells[$key] = [
                'type' => $line($side['type']),
                'brand' => $line($profile['brand'] ?? $this->articles->brand($product)),
                'precision' => $line($profile['precision'] ?? $this->articles->precision($product)),
                'pack' => $line($side['pack']),
                'price' => $price,
                'ticket' => $line($this->productManager->name($product)),
                'labels' => array_map(static fn (array $label): array => ['text' => '« ' . $label['l'] . ' »' . (($label['c'] ?? '') !== '' ? ' chez ' . $label['c'] : ''), 'tone' => ''], $profile['labels'] ?? []),
                'bought' => $line($side['bought'] . ' achat' . ($side['bought'] > 1 ? 's' : '')),
                'chains' => array_map(static fn (array $chain): array => ['text' => sprintf('%s chez %s, le %s', $chain['p'], ($chain['s'] ?? '') !== '' ? $chain['s'] : $chain['n'], $chain['d']), 'tone' => ''], $profile['chains'] ?? []),
            ];
        }
        // Deux types peuvent se comparer dans deux unites: l'intitule ne nomme l'unite que si elle est la meme.
        $wanted = $sides['product']['wanted'] === $sides['target']['wanted'] ? $sides['product']['wanted'] : null;
        $rows = [];
        foreach ([
            'type' => ['Type de produit', 'aucun'],
            'brand' => ['Marque', 'non renseignée'],
            'precision' => ['Précision', 'non renseignée'],
            'pack' => ['Contenu du paquet', 'non renseigné'],
            'price' => ['Dernier prix ' . ($wanted ?? 'dans l\'unité de comparaison'), 'aucun prix connu'],
            'ticket' => ['Nom sur les tickets', 'non renseigné'],
            'labels' => ['Libellés lus sur les tickets', 'aucun achat confirmé'],
            'bought' => ['Achats confirmés', 'aucun'],
            'chains' => ['Dernier prix payé, par enseigne', 'aucun prix connu'],
        ] as $key => [$title, $missing]) {
            $text = static fn (array $lines): string => CourseProductOrganizer::key(implode(' | ', array_column($lines, 'text')));
            $rows[] = ['key' => $key, 'title' => $title, 'missing' => $missing, 'product' => $cells['product'][$key], 'target' => $cells['target'][$key], 'same' => $text($cells['product'][$key]) === $text($cells['target'][$key])];
        }

        return $rows;
    }

    /**
     * Ce que la fiche gardee ne sait pas encore et que l'autre lui apporterait si elles etaient reunies.
     *
     * @param array<string, mixed>|null $source
     * @param array<string, mixed>|null $target
     *
     * @return list<string>
     */
    private function gained(?array $source, ?array $target): array
    {
        $gained = [];
        foreach ($source !== null && $target !== null ? ['brand' => 'la marque', 'precision' => 'la précision', 'pack' => 'le contenu du paquet', 'image' => 'la photo', 'german' => 'le nom allemand'] : [] as $key => $title) {
            if (($source[$key] ?? '') !== '' && ($target[$key] ?? '') === '') {
                $gained[] = $key === 'image' ? $title : $title . ' « ' . $source[$key] . ' »';
            }
        }

        return $gained;
    }

    /** « 2 × 100 g », « 9 culottes », « 1 pièce »; chaine vide quand la fiche ne sait rien de son contenu. */
    private function packText(CourseProduct $product): string
    {
        $pack = $this->articles->pack($product);
        $count = CourseSuggestionRules::content($product)['count'];
        if ($pack !== '' || $count === null) {
            return $pack;
        }

        return CourseUnits::quantity($count, CourseProduct::UNIT_PIECE) . ' ' . CourseUnits::plural(CourseUnits::countLabel($this->articles->unitLabel($product)), $count);
    }

    /**
     * @param array{0: array<string, mixed>, 1: array<string, mixed>}|null $found fiche du type et article, tels que le catalogue les rend
     *
     * @return array{wanted: ?string, unitName: ?string, prefer: string, compareUnit: ?string, count: ?float, last: ?array<string, mixed>, compare: ?string}
     */
    private function side(CourseProduct $product, ?array $found): array
    {
        $group = $product->getGroup() !== null && !$product->getGroup()->isArchived() ? $product->getGroup() : null;
        $compareUnit = $found !== null ? $found[0]['compareUnit'] : ($group !== null ? $group->getCompareUnit() : $product->getCompareUnit());
        $last = null;
        foreach ($found !== null ? $found[1]['prices'] : [] as $price) {
            if ($last === null || $price['date'] > $last['date']) {
                $last = $price;
            }
        }
        $unitName = $this->articles->unitLabel($product);

        return [
            // Dans quelle unite le type compare ses articles, dit en clair; null: pas d'unite choisie (au kilo ou au litre si le contenu le permet).
            'wanted' => match ($compareUnit) {
                CourseProduct::UNIT_KG => 'au kilo',
                CourseProduct::UNIT_L => 'au litre',
                'unit', CourseProduct::UNIT_PIECE => 'par ' . CourseUnits::countLabel($unitName),
                default => null,
            },
            'unitName' => CourseUnits::isNamedUnit($unitName) ? $unitName : null,
            'prefer' => $compareUnit === CourseProduct::UNIT_L ? CourseProduct::UNIT_ML : CourseProduct::UNIT_G,
            'compareUnit' => $compareUnit,
            'count' => $product->getUnitCount(),
            'last' => $last,
            'compare' => $last !== null && ($last['compare'] ?? null) !== null ? CourseUnits::price($last['compare']['price'], $last['compare']['label']) : null,
        ];
    }
}
