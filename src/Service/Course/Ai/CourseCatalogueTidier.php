<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\CourseUnits;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rangement du catalogue par Claude, famille par famille et sans recherche sur le web:
 *  - chaque nom usuel recoit sa sous-categorie et son unite de comparaison (kilo, litre, unite comptee, piece);
 *  - les noms usuels sont harmonises: sans marque ni contenance, le meme produit portant le meme nom
 *    (deux noms qui deviennent identiques ne font plus qu'une fiche);
 *  - la contenance ou le nombre d'unites d'un article est complete quand Claude en est sûr; le reste
 *    attend l'utilisateur dans la page "Articles a completer".
 * Ce qui part chez Anthropic: le nom usuel, le libelle, la marque, la contenance, le dernier prix et
 * l'enseigne de chaque article, avec la liste des sous-categories. Rien d'autre.
 * Un choix fait par l'utilisateur (unite de comparaison, contenance saisie) n'est jamais remplace.
 */
final class CourseCatalogueTidier
{
    private const SYSTEM = <<<'TEXT'
        You tidy the product catalogue of a French family's self-hosted grocery budgeting application. The catalogue was built from shop receipts in France and Germany. Each "group" is a usual name (the everyday French name someone would write on a shopping list) and holds one or more "articles": a specific product of a brand, in a given size, as bought in one shop chain. The family uses the usual names to build shopping lists and to compare prices between shop chains, so two things matter most: the same product must carry exactly the same usual name everywhere, and every price must be convertible to one comparison unit.

        You receive all the groups of ONE product family, with the sub-categories available in that family. Return one entry per group, with these fields.

        usual_name: the harmonised everyday French name.
        - No brand and no shop-brand name: the brand is stored on each article. Keep a brand only when the product has no generic name at all and is only ever called by that name.
        - No size, weight, volume or pack count: they are stored on each article. Write "Coquillettes", not "Coquillettes 500 g"; "Eau minérale gazeuse", not "Eau gazeuse 6 x 1,5 L".
        - Keep what makes it a different product for the shopper: variety, flavour, fat level, organic, form (râpé, en tranches, entier), fresh, frozen or canned, who it is for (bébé, chat).
        - Singular or plural as a shopper would naturally write it, sentence case, correct French accents.
        - Groups that are the same product for a shopper must get the SAME usual_name, letter for letter: that is how the application merges them. Do not merge products a shopper would not swap for one another (lait entier and lait demi-écrémé, yaourt nature and yaourt aux fruits stay apart).
        - A group marked "unnamed": true could not be named before. Return null for it unless its label is clear to you.

        subcategory: exactly one of the listed sub-categories; "Divers" when none fits.

        compare_unit: the unit in which the prices of this product are compared.
        - "kg" for solids, whether sold by weight or in packs; "l" for liquids.
        - "unit" for things that are counted and sold in packs of varying count: eggs, nappies, wipes, capsules, tablets, rolls, wash loads, tea bags, sachets. Then unit_label is the singular French name of ONE counted thing ("œuf", "couche", "lingette", "capsule", "rouleau", "lavage", "sachet").
        - "piece" for things bought one at a time, with no meaningful weight, volume or count: a toy, a pan, a T-shirt, a lettuce, a baguette.
        unit_label is null unless compare_unit is "unit".

        articles: one entry for every article of the group, completing what is needed to convert its price.
        - content_quantity and content_unit (g, kg, ml or l): the net content of ONE sold piece. Needed when compare_unit is "kg" or "l". When the article already shows a content, repeat it unchanged.
        - unit_count: the number of counted things in ONE sold piece. Needed when compare_unit is "unit".
        - Rely on what the label states, on what you reliably know of this exact product and brand, and use the price as a plausibility check. An article with "sold_by": "kg" or "l" is weighed at the till and needs nothing.
        - confidence: "high" only when the label states the value or the product exists in a single well-known format; "medium" when it is the usual format for this product, brand and price but others exist; "low" when you have no real basis.
        - "high" values are saved as they are. "medium" values are shown to the family as suggestions they confirm or correct with one click, so do give your best estimate whenever you have a reasonable basis: an honest "medium" saves them typing, while a wrong "high" silently distorts every price comparison. With "low", return null values.
        TEXT;

    /** Longueur maximale de la reponse pour une famille entiere. */
    private const MAX_TOKENS = 32000;

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly CourseProductAiClientInterface $client,
        private readonly CourseCatalog $catalog,
        private readonly CourseSubcategorySeeder $seeder,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseSettingsRepository $settings,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAiBudget $budget,
        private readonly CourseAiJournal $journal,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @param list<string>|null $onlyFamilies noms des familles a ranger (toutes par defaut)
     * @param callable(string): void|null $progress recoit une ligne par changement
     * @param bool $onlyPending ne ranger que ce qui ne l'est pas encore (nouveaux produits): les noms usuels sans
     *                          sous-categorie ou sans unite de comparaison, et les articles sans nom usuel
     * @param bool $contentsOnly ne demander que les contenances qui manquent, sans toucher aux noms, aux
     *                           sous-categories ni aux unites
     *
     * @return array{awaiting: int, families: int, groups: int, articles: int, filed: int, units: int, contents: int, named: int, calls: int, inputTokens: int, outputTokens: int, cost: float, articlesMerged: int, proposed: int, proposals: int}
     */
    public function tidy(User $user, ?array $onlyFamilies = null, ?string $model = null, ?callable $progress = null, bool $onlyPending = false, bool $contentsOnly = false): array
    {
        $this->errors = [];
        $this->journal->begin(CourseAiJournal::ORIGIN_TIDY);
        $summary = ['awaiting' => 0, 'families' => 0, 'groups' => 0, 'articles' => 0, 'filed' => 0, 'units' => 0, 'contents' => 0, 'named' => 0, 'calls' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0, 'articlesMerged' => 0, 'proposed' => 0, 'proposals' => 0];
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $say = static function (string $line) use ($progress): void {
            if ($progress !== null) {
                $progress($line);
            }
        };
        $this->seeder->seed($user);
        $this->catalog->reset();
        $catalog = $this->catalog->build($user);
        $wanted = $onlyFamilies !== null ? array_map('mb_strtolower', $onlyFamilies) : null;

        foreach ($catalog['families'] as $family) {
            if (($wanted !== null && !in_array(mb_strtolower($family['name']), $wanted, true)) || $family['subs'] === []) {
                continue;
            }
            $entries = array_values(array_filter($catalog['entries'], static fn (array $entry): bool => $entry['family'] === $family['id']));
            $known = [];
            if ($onlyPending) {
                // Les noms deja ranges de la famille sont donnes a Claude: un nouveau produit qui en est un reprend son nom.
                foreach ($entries as $entry) {
                    if ($entry['named'] && $entry['sub'] !== null && $entry['unitChosen']) {
                        $known[] = $entry['name'];
                    }
                }
                $entries = array_values(array_filter($entries, fn (array $entry): bool => $this->pending($user, $entry)));
            }
            if ($contentsOnly) {
                $entries = array_values(array_filter($entries, static fn (array $entry): bool => $entry['missing'] > 0));
            }
            if ($entries === []) {
                continue;
            }
            $subs = [];
            foreach ($family['subs'] as $sub) {
                $subs[$sub['name']] = $sub['sub'];
            }

            // Ce qui part: une fiche par nom usuel, ses articles en dessous.
            $ids = [];
            $articleIds = [];
            $payload = [];
            $articleCount = 0;
            foreach ($entries as $index => $entry) {
                $id = 'g' . ($index + 1);
                $ids[$id] = $entry;
                $row = ['id' => $id, 'name' => $entry['name']];
                if (!$entry['named']) {
                    $row['unnamed'] = true;
                }
                if ($contentsOnly) {
                    $row['unit'] = $entry['unit'] === CourseProductGroup::COMPARE_UNIT ? 'unit (' . $entry['unitLabel'] . ')' : $entry['unit'];
                }
                $row['articles'] = [];
                foreach ($entry['articles'] as $position => $article) {
                    $articleId = $id . 'a' . ($position + 1);
                    $articleIds[$articleId] = $article['product'];
                    ++$articleCount;
                    $last = null;
                    foreach ($article['prices'] as $price) {
                        if ($price['source'] === 'ticket' && ($last === null || $price['date'] > $last['date'])) {
                            $last = $price;
                        }
                    }
                    $row['articles'][] = array_filter([
                        'id' => $articleId,
                        'label' => $article['name'],
                        'brand' => $article['brand'],
                        'content' => $article['contentText'] !== '' ? $article['contentText'] : null,
                        'count' => $article['count'],
                        'sold_by' => $last['unit'] ?? $article['product']->getDefaultUnit(),
                        'price' => $last !== null ? round($last['unitPrice'], 2) : null,
                        'chain' => $last !== null ? $catalog['stores'][$last['storeId']]['chain'] : null,
                        'country' => $last !== null ? $catalog['stores'][$last['storeId']]['country'] : null,
                    ], static fn (mixed $value): bool => $value !== null) + ['content' => $article['contentText'] !== '' ? $article['contentText'] : null];
                }
                $payload[] = $row;
            }
            $instruction = 'Family: ' . $family['name']
                . "\n\nSub-categories:\n" . json_encode(array_keys($subs), JSON_UNESCAPED_UNICODE)
                . ($contentsOnly ? "\n\nThis request is only about the contents of the articles (content_quantity, content_unit, unit_count): the names, sub-categories and comparison units are settled, repeat them unchanged. Each group shows the comparison unit to serve as \"unit\"." : '')
                . ($known !== [] ? "\n\nUsual names already in this family (when a group below is the same product as one of them, give it exactly that name):\n" . json_encode($known, JSON_UNESCAPED_UNICODE) : '')
                . "\n\nGroups:\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            // Le cout maximal de la demande est reserve sur le budget du compte: sans budget, le rangement s'arrete la.
            $estimate = CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema(array_keys($subs))) . $instruction), self::MAX_TOKENS);
            try {
                $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_TIDY, CourseAiUsage::TRIGGER_MANUAL, $estimate, $articleCount);
            } catch (CourseAiBudgetException $exception) {
                $this->errors[] = $exception->getMessage();
                break;
            }
            ++$summary['calls'];
            try {
                $response = $this->client->ask($model, self::SYSTEM, $instruction, 'record_groups', 'Record the tidied catalogue: one entry per group of the request, each with one entry per article. Call it exactly once; nothing is saved otherwise.', self::schema(array_keys($subs)), 0, self::MAX_TOKENS, 0, $estimate);
            } catch (CourseAiException $exception) {
                $this->errors[] = $family['name'] . ' : ' . $exception->getMessage();
                $this->budget->settleFailure($usage, $exception);
                $summary['cost'] = round($summary['cost'] + $usage->getEstimatedCost(), 4);
                $this->entityManager->flush();
                continue;
            }
            $rows = is_array($response['result']['groups'] ?? null) ? $response['result']['groups'] : null;
            // Consommation, cout reel et issue de la demande: regles en un seul endroit (CourseAiBudget).
            $cost = $this->budget->settleResponse($usage, $response, $rows !== null);
            $summary['inputTokens'] += $response['inputTokens'] + $response['cachedTokens'] + $response['cacheWriteTokens'];
            $summary['outputTokens'] += $response['outputTokens'];
            $summary['cost'] = round($summary['cost'] + $cost, 4);
            if ($rows === null) {
                $this->errors[] = $family['name'] . ' : ' . ($response['stopReason'] === 'refusal' ? 'Claude a décliné la demande.' : ($response['stopReason'] === 'max_tokens' ? 'la réponse de Claude a été coupée (famille trop grande).' : ($response['stopReason'] === 'budget' ? 'demande arrêtée, elle allait dépasser la somme réservée sur votre budget.' : 'Claude n\'a pas rendu de résultat.')));
                $this->entityManager->flush();
                continue;
            }
            ++$summary['families'];
            $say(sprintf('== %s (%d noms usuels, %d articles)', $family['name'], count($entries), $articleCount));

            // 1. Contenances, sous-categorie et unite de comparaison: faits tout de suite, notes au journal (annulables).
            $snapshots = [];
            foreach ($entries as $entry) {
                foreach ($entry['articles'] as $article) {
                    $snapshots[] = [$article['product'], $this->journal->snapshot($article['product'])];
                }
            }
            $names = [];
            foreach ($rows as $row) {
                $entry = is_array($row) ? ($ids[(string) ($row['id'] ?? '')] ?? null) : null;
                if ($entry === null) {
                    continue;
                }
                ++$summary['groups'];
                $sub = $contentsOnly ? null : ($subs[(string) ($row['subcategory'] ?? '')] ?? null);
                foreach ($entry['articles'] as $article) {
                    if ($sub !== null && $article['product']->getSubcategory() !== $sub && $article['product']->getCategory() === $family['category'] && $this->journal->mayFill($user, $article['product'], 'subcategory')) {
                        $article['product']->setSubcategory($sub);
                        ++$summary['filed'];
                    }
                }
                foreach (is_array($row['articles'] ?? null) ? $row['articles'] : [] as $articleRow) {
                    $product = is_array($articleRow) ? ($articleIds[(string) ($articleRow['id'] ?? '')] ?? null) : null;
                    if ($product === null) {
                        continue;
                    }
                    ++$summary['articles'];
                    $quantity = is_numeric($articleRow['content_quantity'] ?? null) ? (float) $articleRow['content_quantity'] : 0.0;
                    $unit = (string) ($articleRow['content_unit'] ?? '');
                    $count = is_numeric($articleRow['unit_count'] ?? null) ? (float) $articleRow['unit_count'] : 0.0;
                    // L'unite de comparaison qui vaut: celle deja posee en mode "contenances", celle que Claude rend sinon.
                    $compareUnit = $contentsOnly ? $entry['unit'] : (string) ($row['compare_unit'] ?? '');
                    $lot = $product->getContentUnit() === CourseProduct::UNIT_PIECE && $product->getPackageQuantity() !== null;
                    // Ce que l'utilisateur a annule sur cette fiche n'est ni repose ni propose a nouveau.
                    $mayContent = $this->journal->mayFill($user, $product, 'quantity');
                    $mayCount = $this->journal->mayFill($user, $product, 'unitCount');
                    if (($articleRow['confidence'] ?? '') === 'medium') {
                        // Une estimation: gardee comme proposition, a confirmer par l'utilisateur.
                        $proposed = false;
                        if ($mayContent && $product->getPackageQuantity() === null && $quantity > 0 && in_array($compareUnit, [CourseProductGroup::COMPARE_KG, CourseProductGroup::COMPARE_L], true)) {
                            $product->proposeContent($quantity, $unit);
                            $proposed = $product->getProposedContent() !== null;
                        }
                        if ($mayCount && $product->getUnitCount() === null && !$lot && $count > 0 && $compareUnit === CourseProductGroup::COMPARE_UNIT) {
                            $product->proposeCount($count);
                            $proposed = true;
                        }
                        $summary['proposals'] += $proposed ? 1 : 0;
                        continue;
                    }
                    if (($articleRow['confidence'] ?? '') !== 'high') {
                        continue;
                    }
                    $filled = [];
                    if ($mayContent && $product->getPackageQuantity() === null && $quantity > 0 && in_array($unit, [CourseProduct::UNIT_G, CourseProduct::UNIT_KG, CourseProduct::UNIT_ML, CourseProduct::UNIT_L], true)) {
                        $product->setPackageQuantity($quantity)->setContentUnit($unit)->setContentSource('claude');
                        $filled[] = CourseUnits::content($quantity, $unit);
                    }
                    // "Lot de 40" dit deja le nombre d'unites: rien a ajouter.
                    if ($mayCount && $product->getUnitCount() === null && !$lot && $count > 0 && $compareUnit === CourseProductGroup::COMPARE_UNIT) {
                        $product->setUnitCount($count)->setContentSource('claude');
                        $filled[] = rtrim(rtrim(number_format($count, 2, ',', ''), '0'), ',') . ' ' . (string) ($row['unit_label'] ?? 'unité') . '(s)';
                    }
                    if ($filled !== []) {
                        ++$summary['contents'];
                        $say(sprintf('   contenance : %s -> %s', $this->encryption->decrypt($product->getEncryptedName()), implode(', ', $filled)));
                    }
                }
                if ($contentsOnly) {
                    continue;
                }
                $name = CourseProductOrganizer::cleanName((string) ($row['usual_name'] ?? ''));
                $names[] = ['entry' => $entry, 'name' => $name !== '' ? $name : ($entry['named'] ? $entry['name'] : ''), 'unit' => (string) ($row['compare_unit'] ?? ''), 'label' => is_string($row['unit_label'] ?? null) ? $row['unit_label'] : null];
            }

            foreach ($snapshots as [$product, $before]) {
                $this->journal->filled($user, $product, $before);
            }

            // 2. Noms usuels: un nom garde par nom final. Un article sans nom le recoit tout de suite; renommer ou
            // reunir des noms usuels existants est seulement propose (journal de Claude, a accepter ou refuser).
            $existing = [];
            foreach ($this->groups->findActiveForUser($user) as $group) {
                $existing[CourseProductOrganizer::key($this->encryption->decrypt($group->getEncryptedName()))] ??= $group;
            }
            $buckets = [];
            // Un groupe qui change de nom libere le sien: il ne doit pas accueillir ceux qui le prennent.
            $leaving = [];
            foreach ($names as $row) {
                if ($row['name'] === '') {
                    continue;
                }
                $buckets[CourseProductOrganizer::key($row['name'])][] = $row;
                // (Sauf si l'utilisateur a deja refuse ce changement: ce nom usuel garde alors le sien.)
                if ($row['entry']['group'] !== null && CourseProductOrganizer::key($row['name']) !== CourseProductOrganizer::key($row['entry']['name'])
                    && !$this->journal->refusedName($user, $row['entry']['group'], $row['name'])) {
                    $leaving[spl_object_id($row['entry']['group'])] = true;
                }
            }
            foreach ($buckets as $key => $bucket) {
                if (isset($existing[$key]) && isset($leaving[spl_object_id($existing[$key])])) {
                    // Ce nom est encore celui d'un nom usuel que Claude propose de changer: tant que l'utilisateur
                    // n'a pas decide, personne d'autre ne le prend (il y aurait deux fois le meme nom).
                    $say(sprintf('   plus tard : %s (ce nom sera libre ou gardé une fois votre décision prise)', $bucket[0]['name']));
                    continue;
                }
                // Le groupe garde: celui qui porte deja ce nom, sinon le plus achete de ceux qui le prennent.
                usort($bucket, static fn (array $a, array $b): int => $b['entry']['purchases'] <=> $a['entry']['purchases']);
                $survivor = $existing[$key] ?? null;
                foreach ($bucket as $row) {
                    $survivor ??= $row['entry']['group'];
                }
                $finalName = $bucket[0]['name'];
                $created = false;
                if ($survivor === null) {
                    // Que des articles jusque-la sans nom usuel: le nom est cree.
                    $survivor = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt($finalName) ?? '');
                    $this->entityManager->persist($survivor);
                    $created = true;
                }
                $survivorName = $this->encryption->decrypt($survivor->getEncryptedName());
                if ($survivorName !== $finalName && !in_array($survivor, array_map(static fn (array $row): ?CourseProductGroup => $row['entry']['group'], $bucket), true)) {
                    // Le nom existe deja dans une autre famille: on garde son ecriture.
                    $finalName = $survivorName;
                } elseif ($survivorName !== $finalName && $this->journal->proposeRename($user, $survivor, $finalName)) {
                    // Renommer un nom usuel existant attend l'accord de l'utilisateur (journal de Claude).
                    ++$summary['awaiting'];
                    $say(sprintf('   à valider : renommer %s -> %s', $survivorName, $finalName));
                }
                $existing[$key] = $survivor;
                if (!$survivor->isCompareByUser() && $this->journal->mayUnit($user, $survivor) && in_array($bucket[0]['unit'], CourseProductGroup::COMPARE_UNITS, true)
                    && ($survivor->getCompareUnit() !== $bucket[0]['unit'] || ($bucket[0]['unit'] === CourseProductGroup::COMPARE_UNIT && $survivor->getCompareLabel() !== $bucket[0]['label']))) {
                    [$unitBefore, $labelBefore] = [$survivor->getCompareUnit(), $survivor->getCompareLabel()];
                    $survivor->setCompare($bucket[0]['unit'], $bucket[0]['label']);
                    $this->journal->unit($user, $survivor, $unitBefore, $labelBefore);
                    ++$summary['units'];
                }
                foreach ($bucket as $row) {
                    $group = $row['entry']['group'];
                    if ($group === $survivor) {
                        continue;
                    }
                    if ($group === null) {
                        // Premier nom usuel d'un article: fait tout de suite, et annulable depuis le journal.
                        $given = 0;
                        foreach ($row['entry']['articles'] as $article) {
                            // Un nom donne par Claude puis annule par l'utilisateur n'est pas redonne.
                            if (!$this->journal->mayName($user, $article['product'])) {
                                continue;
                            }
                            $article['product']->setGroup($survivor);
                            $this->journal->named($user, $article['product'], $survivor, $created);
                            ++$given;
                        }
                        if ($given > 0) {
                            ++$summary['named'];
                            $say(sprintf('   nommé : %s -> %s', $row['entry']['name'], $this->encryption->decrypt($survivor->getEncryptedName())));
                        }
                        continue;
                    }
                    // Reunir deux noms usuels existants attend l'accord de l'utilisateur (journal de Claude).
                    if ($this->journal->proposeJoin($user, $group, $survivor, $finalName)) {
                        ++$summary['awaiting'];
                        $say(sprintf('   à valider : réunir %s -> %s', $row['entry']['name'], $finalName));
                    }
                }
            }
            $this->entityManager->flush();
            $this->catalog->reset();
        }
        $finish = $this->finish($user);
        $summary['articlesMerged'] = $finish['merged'];
        $summary['proposed'] = $finish['proposed'];

        return $summary;
    }

    /**
     * Vrai s'il reste a ce nom usuel quelque chose que Claude peut encore poser: un nom, une sous-categorie, une
     * unite de comparaison. Ce que l'utilisateur a annule dans le journal ne compte plus (la fiche ne repart pas
     * chez Claude a chaque rangement pour rien).
     *
     * @param array<string, mixed> $entry
     */
    private function pending(User $user, array $entry): bool
    {
        $products = array_map(static fn (array $article): CourseProduct => $article['product'], $entry['articles']);
        $any = static fn (callable $test): bool => array_filter($products, $test) !== [];
        $nameable = !$entry['named'] && $any(fn (CourseProduct $product): bool => $this->journal->mayName($user, $product));
        $group = $entry['group'] ?? null;

        return $nameable
            || ($entry['sub'] === null && $any(fn (CourseProduct $product): bool => $this->journal->mayFill($user, $product, 'subcategory')))
            || (!$entry['unitChosen'] && ($group instanceof CourseProductGroup ? $this->journal->mayUnit($user, $group) : $nameable));
    }

    /**
     * Fin du rangement: les fiches d'articles devenues surement identiques (meme nom usuel, meme marque,
     * meme contenance) sont reunies, les autres rapprochements proposes, les noms usuels vides archives.
     *
     * @return array{merged: int, proposed: int}
     */
    public function finish(User $user): array
    {
        $result = $this->organizer->organize($user);
        $this->catalog->reset();

        return $result;
    }

    /**
     * @param list<string> $subcategories
     * @return array<string, mixed>
     */
    private static function schema(array $subcategories): array
    {
        $nullable = static fn (array $type): array => ['anyOf' => [$type, ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['groups'],
            'properties' => [
                'groups' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'usual_name', 'subcategory', 'compare_unit', 'unit_label', 'articles'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'usual_name' => $nullable(['type' => 'string']),
                            'subcategory' => ['type' => 'string', 'enum' => array_values($subcategories)],
                            'compare_unit' => ['type' => 'string', 'enum' => CourseProductGroup::COMPARE_UNITS],
                            'unit_label' => $nullable(['type' => 'string']),
                            'articles' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['id', 'content_quantity', 'content_unit', 'unit_count', 'confidence'],
                                    'properties' => [
                                        'id' => ['type' => 'string'],
                                        'content_quantity' => $nullable(['type' => 'number']),
                                        'content_unit' => $nullable(['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'l']]),
                                        'unit_count' => $nullable(['type' => 'number']),
                                        'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
