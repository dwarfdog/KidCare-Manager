<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseOrder;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\CourseUnits;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rangement du catalogue par Claude, famille par famille et sans recherche sur le web. Le catalogue se lit
 * Famille > Sous-categorie > Type de produit > Article:
 *  - chaque article recoit son type de produit, large (« Mimolette », « Œufs », « Yaourts aux fruits »), et sa
 *    precision, ce qui le distingue dans ce type (« extra-vieille, en bloc », « plein air », « fraise »);
 *  - chaque type recoit sa sous-categorie et son unite de comparaison (kilo, litre, ou unite nommee);
 *  - le contenu d'un article (contenu total du paquet, nombre d'unites) est complete quand la reponse de Claude est
 *    sure; le reste est propose dans la page « Articles à compléter », jamais pose d'office.
 * Tout est applique tout de suite et note au journal de Claude, d'ou chaque changement s'annule.
 * Les saisies manuelles sont exclues du rangement: type d'un article range a la main, nom d'un type ecrit a la main,
 * precision ou contenu saisis, unite de comparaison reglee a la main, et tout ce qui a ete annule dans le journal.
 * Ce qui part chez Anthropic, par article: le nom, trois autres libelles de ticket au plus, le type et s'il est exclu du
 * rangement, la marque, la precision, le contenu, l'unite de vente, le dernier prix, l'enseigne et le pays; et, pour toute
 * la demande, la famille et ses sous-categories, celles des autres familles, et les types de produit deja en usage dans la
 * famille avec leur unite de comparaison. Rien d'autre.
 */
final class CourseCatalogueTidier
{
    private const SYSTEM = <<<'TEXT'
        You organise the product catalogue of a French family's self-hosted grocery budgeting application. The catalogue was built from shop receipts in France and Germany, so many articles only carry the short, abbreviated label a till printed ("KLC.Mandeln gemahl", "ST YORRE EAU GAZEU..", "AUC LAIT 1/2E BK 8X1L"). The catalogue has four levels: family > sub-category > product type > article. The family uses the product types to write shopping lists and to compare prices between shop chains.

        A PRODUCT TYPE is the broad, everyday kind of product: the word a shopper writes on a shopping list. Examples: "Œufs", "Mimolette", "Emmental", "Yaourts nature", "Yaourts sucrés", "Yaourts aux fruits", "Crème fraîche", "Lait", "Beurre", "Eau gazeuse", "Pâtes", "Jambon blanc", "Lessive", "Piles", "Chaussettes". All the articles of one type are compared with each other, across brands and shops, in ONE unit (per kilo, per litre, or per counted unit).
        An ARTICLE is one precise product: a brand, a variant, a pack size, as bought in a shop.

        You receive the articles of ONE family, with the sub-categories of that family. Return one entry per article, and one entry per product type you used.

        For each article:

        type: the product type it belongs to.
        - Broad on purpose. One type for a cheese whatever its form or age ("Emmental" for râpé, en bloc, en tranches; "Mimolette" for jeune, vieille, extra-vieille). One type "Œufs" whatever the farming method or the box size. One type "Crème fraîche" for épaisse, liquide, allégée. One type "Lait" for entier, demi-écrémé, écrémé. Brand, size, pack count, flavour, form, age, fat level and organic never make a new type: they go into "precision".
        - But a type is a kind of product, not an aisle: never as wide as a sub-category ("Fromages", "Boissons", "Biscuits" are too wide). Split when a shopper would not swap one for the other and their prices do not compare: "Yaourts nature" / "Yaourts sucrés" / "Yaourts aux fruits" / "Crèmes dessert"; "Beurre" / "Margarine"; "Jambon blanc" / "Jambon cru"; "Eau plate" / "Eau gazeuse"; "Chocolat en tablette" / "Bonbons de chocolat"; "Lait" / "Lait concentré".
        - In French, even for German articles ("Kinder-Hose" belongs to "Pantalons enfant"). Sentence case, correct accents. Plural when that is how it is said ("Œufs", "Pâtes", "Yaourts nature"), singular otherwise ("Mimolette", "Lait").
        - No brand and no shop-brand name, unless the product has no generic name at all. No size, weight, volume or count.
        - Articles of the same type must carry EXACTLY the same type name, letter for letter: that is how the application groups them. When the request lists existing types and one fits, use that exact name.
        - An article marked "fixed": true was placed in its type by the family: repeat its type unchanged.
        - When the label is too cryptic to tell what the product is, repeat the type the article already shows; when it shows none, return null.

        precision: what tells this article apart from the other articles of its type, in a few French words, lower case: variety, flavour, form, age, fat level, organic, who it is for ("extra-vieille, en bloc", "râpé", "demi-écrémé", "fraise", "plein air, calibre M", "bio", "enfant"). Translate German. Never the brand, never the size or the count, and never what the type name already says (no "orange" under "Soda à l'orange"). null when nothing distinguishes it or when you cannot tell.

        brand: the commercial brand, store brands included, when the label or what you reliably know of the chain's own brands makes it certain ("KLC" is K-Classic at Kaufland, "Milbona" is Lidl's dairy brand). When the article already shows a brand, repeat it. Write one brand the same way on every article ("Saint-Yorre" everywhere, not "St-Yorre" on one and "Saint-Yorre" on another). null when unknown or unbranded.

        The content of ONE sold pack, needed to convert its price:
        - content_quantity and content_unit (g, kg, ml or l): the TOTAL net content of everything the price pays for, never the content of one unit inside a pack. A label "6X1,5L" is 9 l with unit_count 6; "9/0,5l" is 4.5 l with unit_count 9; "6X50CL" is 3 l with unit_count 6; "4x125g" is 500 g with unit_count 4.
        - unit_count: the number of units in the pack: 6 for a pack of 6 bottles, 12 for a box of 12 eggs, 40 for a pack of 40 nappies, 1 for a thing sold alone. null when you cannot tell.
        - When the article already shows a content, it is the family's record of that total: repeat it unchanged and make unit_count consistent with it. An article showing "1,15 l" is ONE bottle of 1,15 l (unit_count 1), even when another article is the pack of 6 of the same water (that one shows "6 × 1,15 l" or 6,9 l). The same product sold alone and in a pack are two articles of the same type; the price tells which one you are looking at.
        - Rely on what the label states, on what you reliably know of this exact product and brand, and use the price as a plausibility check. An article with "sold_by": "kg" or "l" is weighed at the till and needs no content.
        - confidence, for these three values: "high" only when the label states them or the product exists in a single well-known format; "medium" when it is the usual format for this product, brand and price but others exist; "low" when you have no real basis. "high" values are saved as they are. "medium" values are only shown to the family as suggestions beside an empty field, so do give your best estimate whenever you have a reasonable basis: an honest "medium" saves them typing, while a wrong "high" silently distorts every price comparison. With "low", return null values.

        For each product type you used (types): its name exactly as written on the articles, then
        - subcategory: exactly one of the listed sub-categories; "Divers" when none fits.
        - compare_unit: "kg" for solids, whether sold by weight or in packs; "l" for liquids; "unit" for things that are counted: eggs, nappies, wipes, capsules, tablets, rolls, wash loads, tea bags, sachets, and also things bought one at a time with no meaningful weight or volume (a toy, a pan, a T-shirt, a lettuce, a baguette).
        - unit_label: when compare_unit is "unit", the singular French name of ONE counted thing ("œuf", "couche", "lingette", "capsule", "rouleau", "lavage", "sachet"), or null for a thing simply bought by the piece. null for "kg" and "l".
        - better_family: null, unless this type plainly belongs to another family of the list given in the request (coffee filed under drinks while the family that holds "Café, Thé & Cacao" is another one; a shampoo filed under cleaning products). Then give that family's name. Nothing is moved: the family will only be asked. Still choose the best sub-category of the current family.
        TEXT;

    private const TOOL = 'record_catalogue';
    private const TOOL_DESCRIPTION = 'Record the organised catalogue: one entry per article of the request, and one entry per product type used. Call it exactly once; nothing is saved otherwise.';
    /** Longueur maximale de la reponse pour une famille entiere. */
    private const MAX_TOKENS = 32000;
    /** Articles envoyes dans une meme demande, au plus. */
    private const CHUNK = 60;

    /** @var list<string> */
    private array $errors = [];

    /** Compteurs d'un rangement, a zero. */
    public const EMPTY = ['awaiting' => 0, 'families' => 0, 'groups' => 0, 'articles' => 0, 'filed' => 0, 'units' => 0, 'contents' => 0, 'named' => 0, 'moved' => 0, 'renamed' => 0, 'precisions' => 0, 'brands' => 0, 'calls' => 0, 'cached' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0, 'articlesMerged' => 0, 'proposed' => 0, 'proposals' => 0];

    public function __construct(
        private readonly CourseProductAiClientInterface $client,
        private readonly CourseCatalog $catalog,
        private readonly CourseSubcategorySeeder $seeder,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseArticles $articles,
        private readonly CourseSettingsRepository $settings,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAiBudget $budget,
        private readonly CourseAiJournal $journal,
        private readonly CourseReceiptRedactor $redactor,
        private readonly CourseWithheldLines $withheld,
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
     * @param bool $onlyPending ne ranger que ce qui ne l'est pas encore (nouveaux produits): les articles sans type,
     *                          et les types sans sous-categorie ou sans unite de comparaison. Aucun article qui a
     *                          deja un type n'en change.
     * @param bool $contentsOnly ne demander que les contenus qui manquent, sans toucher aux types, aux precisions,
     *                           aux sous-categories ni aux unites
     * @param bool $dryRun ne rien ecrire: seulement dire ce que Claude propose (la demande est payee quand meme,
     *                     sauf si sa reponse est deja dans $cacheDir)
     * @param bool $cachedOnly ne rien demander a Claude: seules les reponses deja gardees dans $cacheDir servent
     * @param string|null $cacheDir dossier ou garder la reponse de chaque demande: la meme demande, refaite, n'est
     *                              pas payee une seconde fois (essai a blanc puis application). Les fichiers
     *                              contiennent des libelles en clair: a effacer apres usage.
     *
     * @return array{awaiting: int, families: int, groups: int, articles: int, filed: int, units: int, contents: int, named: int, moved: int, renamed: int, precisions: int, brands: int, calls: int, cached: int, inputTokens: int, outputTokens: int, cost: float, articlesMerged: int, proposed: int, proposals: int}
     */
    public function tidy(User $user, ?array $onlyFamilies = null, ?string $model = null, ?callable $progress = null, bool $onlyPending = false, bool $contentsOnly = false, bool $dryRun = false, ?string $cacheDir = null, bool $cachedOnly = false): array
    {
        $this->errors = [];
        $this->journal->begin(CourseAiJournal::ORIGIN_TIDY);
        $summary = self::EMPTY;
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $say = static function (string $line) use ($progress): void {
            if ($progress !== null) {
                $progress($line);
            }
        };
        $full = !$onlyPending && !$contentsOnly;
        if (!$dryRun) {
            $this->seeder->seed($user);
            // Un rangement complet rend sans objet les anciennes propositions de renommage ou de reunion.
            if ($full && $this->journal->dropPending($user) > 0) {
                $this->entityManager->flush();
            }
        }
        $this->catalog->reset();
        $catalog = $this->catalog->build($user);
        $wanted = $onlyFamilies !== null ? array_map('mb_strtolower', $onlyFamilies) : null;

        $json = static fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($catalog['families'] as $family) {
            if (($wanted !== null && !in_array(mb_strtolower($family['name']), $wanted, true)) || $family['subs'] === []) {
                continue;
            }
            $entries = self::entriesOf($catalog, $family);
            $context = self::context($catalog, $family, $entries, $full, $onlyPending, $contentsOnly);
            if ($onlyPending) {
                $entries = array_values(array_filter($entries, fn (array $entry): bool => $this->pending($user, $entry)));
            }
            if ($contentsOnly) {
                $entries = array_values(array_filter($entries, static fn (array $entry): bool => $entry['missing'] > 0));
            }
            if ($entries === []) {
                continue;
            }
            $chunks = self::chunks($entries, $family);
            $prior = [];
            foreach ($chunks as $part => $entries) {
                ['ids' => $ids, 'stable' => $stable, 'instruction' => $instruction, 'schema' => $schema] = $this->question($user, $catalog, $family, $entries, $context, $prior, count($chunks) > 1, $full, $onlyPending, $contentsOnly);
                if ($ids === []) {
                    continue;
                }
                $cacheFile = $cacheDir !== null ? rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . sha1($model . '|' . self::SYSTEM . '|' . $json($schema) . '|' . $stable . $instruction) . '.json' : null;
                $result = $cacheFile !== null && is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
                if (is_array($result) && is_array($result['articles'] ?? null)) {
                    ++$summary['cached'];
                } elseif ($cachedOnly) {
                    $this->errors[] = sprintf('%s%s : pas de réponse gardée pour cette demande (le catalogue a changé depuis l\'essai), rien n\'a été fait pour elle.', $family['name'], count($chunks) > 1 ? sprintf(', demande %d/%d', $part + 1, count($chunks)) : '');
                    continue;
                } else {
                    // Le cout maximal de la demande est reserve sur le budget du compte: sans budget, le rangement
                    // s'arrete la.
                    $estimate = CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . $json($schema) . $stable . $instruction), self::MAX_TOKENS);
                    try {
                        $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_TIDY, CourseAiUsage::TRIGGER_MANUAL, $estimate, count($ids));
                    } catch (CourseAiBudgetException $exception) {
                        $this->errors[] = $exception->getMessage();
                        break 2;
                    }
                    ++$summary['calls'];
                    try {
                        $response = $this->client->ask($model, self::SYSTEM, $instruction, self::TOOL, self::TOOL_DESCRIPTION, $schema, 0, self::MAX_TOKENS, 0, $estimate, $stable);
                    } catch (CourseAiException $exception) {
                        $this->errors[] = $family['name'] . ' : ' . $exception->getMessage();
                        $this->budget->settleFailure($usage, $exception);
                        $summary['cost'] = round($summary['cost'] + $usage->getEstimatedCost(), 4);
                        $this->entityManager->flush();
                        continue;
                    }
                    $result = is_array($response['result'] ?? null) && is_array($response['result']['articles'] ?? null) ? $response['result'] : null;
                    // Consommation, cout reel et issue de la demande: regles en un seul endroit (CourseAiBudget).
                    $cost = $this->budget->settleResponse($usage, $response, $result !== null);
                    $summary['inputTokens'] += $response['inputTokens'] + $response['cachedTokens'] + $response['cacheWriteTokens'];
                    $summary['outputTokens'] += $response['outputTokens'];
                    $summary['cost'] = round($summary['cost'] + $cost, 4);
                    $this->entityManager->flush();
                    if ($result === null) {
                        $this->errors[] = $family['name'] . ' : ' . ($response['stopReason'] === 'refusal' ? 'Claude a décliné la demande.' : ($response['stopReason'] === 'max_tokens' ? 'la réponse de Claude a été coupée (famille trop grande).' : ($response['stopReason'] === 'budget' ? 'demande arrêtée, elle allait dépasser la somme réservée sur votre budget.' : 'Claude n\'a pas rendu de résultat.')));
                        continue;
                    }
                    if ($cacheFile !== null) {
                        if (!is_dir(dirname($cacheFile))) {
                            mkdir(dirname($cacheFile), 0700, true);
                        }
                        file_put_contents($cacheFile, $json($result));
                    }
                }
                $summary['families'] += $part === 0 ? 1 : 0;
                $say(sprintf('== %s%s (%d type(s) de produit avant, %d article(s))', $family['name'], count($chunks) > 1 ? sprintf(', demande %d/%d', $part + 1, count($chunks)) : '', count($entries), count($ids)));

                $this->apply($user, $family, $ids, $result, $context, $prior, $full, $contentsOnly, $dryRun, $summary, $say);
            }
        }
        if (!$dryRun) {
            $finish = $this->finish($user);
            $summary['articlesMerged'] = $finish['merged'];
            $summary['proposed'] = $finish['proposed'];
        }

        return $summary;
    }

    /**
     * Un rangement complet envoye par lot (CourseTidyBatch): les familles a ranger, chacune en un ou plusieurs
     * morceaux.
     *
     * @param list<string>|null $onlyFamilies noms des familles a ranger (toutes par defaut)
     * @param bool              $seed         faux: ne rien ecrire (estimation); une famille sans sous-categorie est alors laissee
     *
     * @return list<array{category: CourseCategory, parts: non-empty-list<list<int>>}> parts: identifiants des articles de chaque morceau
     */
    public function plan(User $user, ?array $onlyFamilies = null, bool $seed = true): array
    {
        if ($seed) {
            $this->seeder->seed($user);
        }
        $this->catalog->reset();
        $catalog = $this->catalog->build($user);
        $wanted = $onlyFamilies !== null ? array_map('mb_strtolower', $onlyFamilies) : null;
        $plan = [];
        foreach ($catalog['families'] as $family) {
            $entries = self::entriesOf($catalog, $family);
            if (($wanted !== null && !in_array(mb_strtolower($family['name']), $wanted, true)) || $family['subs'] === [] || $entries === []) {
                continue;
            }
            $plan[] = ['category' => $family['category'], 'parts' => array_map(static fn (array $chunk): array => array_merge(...array_map(
                static fn (array $entry): array => array_map(static fn (array $article): int => (int) $article['product']->getId(), $entry['articles']),
                $chunk
            )), self::chunks($entries, $family))];
        }

        return $plan;
    }

    /**
     * La demande d'un morceau de famille, d'apres le catalogue d'aujourd'hui: un article archive ou passe dans une
     * autre famille depuis que le rangement est prepare n'y est plus.
     *
     * @param list<int>                                        $products
     * @param array<string, array{name: string, unit: string}> $prior   types rendus par les morceaux precedents
     *
     * @return array{products: non-empty-list<int>, estimate: float, request: array{model: string, system: string, stable: string, instruction: string, tool: string, description: string, schema: array<string, mixed>, maxTokens: int}}|null null: plus rien a ranger
     */
    public function batchRequest(User $user, CourseCategory $category, array $products, array $prior, string $model): ?array
    {
        $catalog = $this->catalog->build($user);
        $family = $catalog['families'][$category->getPublicId()] ?? null;
        if ($family === null) {
            return null;
        }
        $entries = self::entriesOf($catalog, $family);
        $context = self::context($catalog, $family, $entries, true);
        $kept = [];
        foreach ($entries as $entry) {
            $entry['articles'] = array_values(array_filter($entry['articles'], static fn (array $article): bool => in_array((int) $article['product']->getId(), $products, true)));
            if ($entry['articles'] !== []) {
                $kept[] = $entry;
            }
        }
        if ($kept === []) {
            return null;
        }
        ['ids' => $ids, 'stable' => $stable, 'instruction' => $instruction, 'schema' => $schema] = $this->question($user, $catalog, $family, $kept, $context, $prior, false, true);
        if ($ids === []) {
            return null;
        }
        // Le debut commun aux morceaux d'une famille n'est pas mis en cache: le suivant part dans un lot plus tardif,
        // apres les 5 minutes du cache. Seules les consignes, communes a tout le lot, le sont.
        // Longueur permise selon le nombre d'articles: elle fixe la somme reservee, et toutes les familles partent
        // ensemble.
        $maxTokens = min(self::MAX_TOKENS, 8000 + 400 * count($ids));

        return [
            'products' => array_values(array_map(static fn (array $one): int => (int) $one['product']->getId(), $ids)),
            'estimate' => CourseAiPricing::batchCeiling($model, CourseAiPricing::tokens(self::SYSTEM . json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . $stable . $instruction), $maxTokens),
            'request' => ['model' => $model, 'system' => self::SYSTEM, 'stable' => $stable, 'instruction' => $instruction, 'tool' => self::TOOL, 'description' => self::TOOL_DESCRIPTION, 'schema' => $schema, 'maxTokens' => $maxTokens],
        ];
    }

    /** Ouvre l'application des reponses d'un lot: un seul ensemble de changements au journal pour ce passage. */
    public function openBatch(User $user, bool $first): void
    {
        $this->journal->begin(CourseAiJournal::ORIGIN_TIDY);
        // Un rangement complet rend sans objet les anciennes propositions de renommage ou de reunion.
        if ($first && $this->journal->dropPending($user) > 0) {
            $this->entityManager->flush();
        }
        $this->catalog->reset();
    }

    /**
     * Applique la reponse d'un morceau de famille au catalogue d'aujourd'hui, par le meme chemin qu'un rangement
     * immediat: une saisie manuelle faite entre l'envoi et la reponse est respectee comme les autres.
     *
     * @param list<int>                $products articles de la demande, dans l'ordre ou elle les a nommes (a1, a2...)
     * @param array<string, mixed>     $result
     * @param array<string, int|float> $summary
     *
     * @return array{types: array<string, array{name: string, unit: string}>, notes: list<string>}|null null: la famille n'existe plus
     */
    public function applyBatch(User $user, CourseCategory $category, array $products, array $result, array &$summary): ?array
    {
        $catalog = $this->catalog->build($user);
        $family = $catalog['families'][$category->getPublicId()] ?? null;
        if ($family === null) {
            return null;
        }
        $entries = self::entriesOf($catalog, $family);
        $places = [];
        foreach ($entries as $entry) {
            foreach ($entry['articles'] as $article) {
                $places[(int) $article['product']->getId()] = ['product' => $article['product'], 'entry' => $entry, 'article' => $article];
            }
        }
        $ids = [];
        foreach ($products as $index => $product) {
            if (isset($places[$product])) {
                $ids['a' . ($index + 1)] = $places[$product];
            }
        }
        $types = [];
        $notes = [];
        $this->apply($user, $family, $ids, $result, self::context($catalog, $family, $entries, true), $types, true, false, false, $summary, static function (string $line) use (&$notes): void {
            // Les changements sont au journal; ce qui est seulement signale n'est lisible nulle part ailleurs.
            $line = trim($line);
            if (str_starts_with($line, 'à voir') || str_starts_with($line, 'famille suggérée')) {
                $notes[] = $line;
            }
        });

        return ['types' => $types, 'notes' => $notes];
    }

    /**
     * Les types de produit d'une famille, avec leurs articles.
     *
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $family
     *
     * @return list<array<string, mixed>>
     */
    private static function entriesOf(array $catalog, array $family): array
    {
        return array_values(array_filter($catalog['entries'], static fn (array $entry): bool => $entry['family'] === $family['id']));
    }

    /**
     * Ce que toutes les demandes d'une famille ont en commun.
     *
     * @param array<string, mixed>       $catalog
     * @param array<string, mixed>       $family
     * @param list<array<string, mixed>> $entries
     *
     * @return array{subs: array<string, mixed>, others: array<string, list<string>>, known: list<array{name: string, unit: string}>}
     */
    private static function context(array $catalog, array $family, array $entries, bool $full, bool $onlyPending = false, bool $contentsOnly = false): array
    {
        // Les types qui ne bougent pas sont donnes a Claude: un article qui en releve reprend leur nom exact.
        $known = [];
        foreach ($entries as $entry) {
            $settled = $entry['named'] && $entry['sub'] !== null && $entry['unitChosen'];
            if ($entry['named'] && ($contentsOnly || ($onlyPending && $settled) || ($full && $entry['group'] instanceof CourseProductGroup && $entry['group']->isNameByUser()))) {
                $known[] = ['name' => $entry['name'], 'unit' => self::unitText($entry['unit'], $entry['unitLabel'])];
            }
        }
        $subs = [];
        foreach ($family['subs'] as $sub) {
            $subs[$sub['name']] = $sub['sub'];
        }
        $others = [];
        foreach ($catalog['families'] as $other) {
            if ($other['id'] !== $family['id'] && $other['subs'] !== []) {
                $others[$other['name']] = array_values(array_filter(array_column($other['subs'], 'name'), static fn (string $sub): bool => $sub !== 'Divers'));
            }
        }

        return ['subs' => $subs, 'others' => $others, 'known' => $known];
    }

    /**
     * Une grande famille part en plusieurs demandes (une reponse trop longue serait coupee): les types d'un meme rayon
     * restent ensemble, et chaque demande recoit les types deja rendus par les precedentes.
     *
     * @param non-empty-list<array<string, mixed>> $entries
     * @param array<string, mixed>                 $family
     *
     * @return non-empty-list<list<array<string, mixed>>>
     */
    private static function chunks(array $entries, array $family): array
    {
        $total = array_sum(array_map(static fn (array $entry): int => count($entry['articles']), $entries));
        if ($total <= self::CHUNK) {
            return [$entries];
        }
        $subNames = array_column($family['subs'], 'name', 'id');
        usort($entries, static fn (array $a, array $b): int => isset($subNames[$b['sub']]) <=> isset($subNames[$a['sub']])
            ?: CourseOrder::compare($subNames[$a['sub']] ?? '', $subNames[$b['sub']] ?? '') ?: CourseOrder::compare($a['name'], $b['name']));
        $target = (int) ceil($total / (int) ceil($total / self::CHUNK));
        $chunks = [[]];
        $size = 0;
        foreach ($entries as $entry) {
            if ($size > 0 && $size + count($entry['articles']) > $target) {
                $chunks[] = [];
                $size = 0;
            }
            $chunks[count($chunks) - 1][] = $entry;
            $size += count($entry['articles']);
        }

        return $chunks;
    }

    /**
     * Une demande: ses articles, son texte et la forme de son resultat.
     *
     * @param array<string, mixed>                              $catalog
     * @param array<string, mixed>                              $family
     * @param list<array<string, mixed>>                        $entries
     * @param array{subs: array<string, mixed>, others: array<string, list<string>>, known: list<array{name: string, unit: string}>} $context
     * @param array<string, array{name: string, unit: string}>  $prior   types rendus par les demandes precedentes de la famille
     * @param bool                                              $several la famille part en plusieurs demandes
     *
     * @return array{ids: array<string, array{product: CourseProduct, entry: array<string, mixed>, article: array<string, mixed>}>, stable: string, instruction: string, schema: array<string, mixed>}
     */
    private function question(User $user, array $catalog, array $family, array $entries, array $context, array $prior, bool $several, bool $full, bool $onlyPending = false, bool $contentsOnly = false): array
    {
        // Ce qui part: une ligne par article, avec le type qu'il porte aujourd'hui. Un article dont le nom porte quelque
        // chose de personnel (CourseReceiptRedactor), ou est celui d'une ligne retenue (CourseWithheldLines), n'y est pas;
        // un autre texte dans ce cas est laisse vide.
        $clean = fn (?string $text): ?string => $text !== null && !$this->redactor->hidesLabel($text) ? $text : null;
        $withheld = $this->withheld->labels($user);
        $context['known'] = array_values(array_filter($context['known'], static fn (array $type): bool => $clean($type['name']) !== null));
        /** @var array<string, array{product: CourseProduct, entry: array<string, mixed>, article: array<string, mixed>}> $ids */
        $ids = [];
        $payload = [];
        foreach ($entries as $entry) {
            foreach ($entry['articles'] as $article) {
                if ($clean($article['name']) === null || isset($withheld[CourseChains::fold($article['name'])])) {
                    continue;
                }
                $id = 'a' . (count($ids) + 1);
                /** @var CourseProduct $product */
                $product = $article['product'];
                $ids[$id] = ['product' => $product, 'entry' => $entry, 'article' => $article];
                $last = null;
                foreach ($article['prices'] as $price) {
                    if ($price['source'] === 'ticket' && ($last === null || $price['date'] > $last['date'])) {
                        $last = $price;
                    }
                }
                $labels = array_values(array_filter(array_unique(array_merge([], ...array_values($article['labels']))), static fn (string $label): bool => $label !== $article['name'] && $clean($label) !== null && !isset($withheld[CourseChains::fold($label)])));
                $payload[] = array_filter([
                    'id' => $id,
                    'label' => $article['name'],
                    'other_labels' => $labels !== [] ? array_slice($labels, 0, 3) : null,
                    'type' => $entry['named'] ? $clean($entry['name']) : null,
                    'fixed' => $full && $entry['named'] && !$this->movable($user, $product, $entry['group']) ? true : null,
                    'brand' => $clean($article['brand']),
                    'precision' => $clean($article['precision']),
                    'content' => $article['contentText'] !== '' ? $article['contentText'] : null,
                    'sold_by' => $last['unit'] ?? $product->getDefaultUnit(),
                    'price' => $last !== null ? round($last['unitPrice'], 2) : null,
                    // L'enseigne, jamais le nom du magasin.
                    'chain' => $last !== null ? $clean(CourseChains::canonical($catalog['stores'][$last['storeId']]['store']->getChain()) ?: null) : null,
                    'country' => $last !== null ? $catalog['stores'][$last['storeId']]['country'] : null,
                ], static fn (mixed $value): bool => $value !== null);
            }
        }
        $json = static fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Le debut, commun a toutes les demandes d'une meme famille, puis ce qui change de l'une a l'autre.
        $stable = 'Family: ' . $family['name']
            . "\n\nSub-categories:\n" . $json(array_keys($context['subs']))
            . ($full ? "\n\nThe other families of the catalogue, with their sub-categories (for better_family only):\n" . $json($context['others']) : '')
            . ($context['known'] !== [] && !$contentsOnly ? "\n\nExisting product types of this family, kept as they are, with their comparison unit. When an article below belongs to one of them, give it exactly that name:\n" . $json($context['known']) : '')
            . ($contentsOnly ? "\n\nThis request is only about the content of the articles (content_quantity, content_unit, unit_count). The product types are settled: repeat for each article the type it shows, leave precision and brand null, and list those types with their sub-category and with this comparison unit:\n" . $json($context['known']) : '')
            . ($onlyPending ? "\n\nThese are new articles: an article that already shows a type keeps it." : '');
        $instruction = ($prior !== [] && !$contentsOnly ? "\n\nThis family is sent in several requests. Product types already given to its other articles, with their comparison unit: when an article below belongs to one of them, give it exactly that name, and list that type again in types:\n" . $json(array_values($prior)) : '')
            . "\n\nArticles:\n" . $json($payload);

        // Une famille envoyee en une seule demande n'a pas de debut a relire: il ne serait qu'ecrit, plus cher.
        [$stable, $instruction] = $several ? [$stable, $instruction] : ['', $stable . $instruction];
        $schema = self::schema($catalog['families'], $full);

        return ['ids' => $ids, 'stable' => $stable, 'instruction' => $instruction, 'schema' => $schema];
    }

    /**
     * Applique une reponse de Claude. Les saisies manuelles et les changements annules dans le journal sont exclus.
     *
     * @param array<string, mixed>                             $family
     * @param array<string, array{product: CourseProduct, entry: array<string, mixed>, article: array<string, mixed>}> $ids
     * @param array<string, mixed>                             $result
     * @param array{subs: array<string, mixed>, others: array<string, list<string>>, known: list<array{name: string, unit: string}>} $context
     * @param array<string, array{name: string, unit: string}> $prior   recoit les types rendus
     * @param array<string, int|float>                         $summary
     * @param callable(string): void                           $say
     */
    private function apply(User $user, array $family, array $ids, array $result, array $context, array &$prior, bool $full, bool $contentsOnly, bool $dryRun, array &$summary, callable $say): void
    {
        ['subs' => $subs, 'others' => $others] = $context;
        // Les types rendus, par cle de nom.
        $types = [];
        foreach (is_array($result['types'] ?? null) ? $result['types'] : [] as $row) {
            $name = is_array($row) ? CourseProductOrganizer::cleanName((string) ($row['name'] ?? '')) : '';
            if ($name !== '') {
                $types[CourseProductOrganizer::key($name)] = ['name' => $name, 'sub' => (string) ($row['subcategory'] ?? ''), 'unit' => (string) ($row['compare_unit'] ?? ''), 'label' => is_string($row['unit_label'] ?? null) && trim($row['unit_label']) !== '' ? trim($row['unit_label']) : null];
                // Une autre famille conviendrait mieux: rien n'est deplace, c'est seulement signale.
                if (is_string($row['better_family'] ?? null) && isset($others[$row['better_family']])) {
                    $say(sprintf('   famille suggérée : %s -> %s', $name, $row['better_family']));
                }
            }
        }
        foreach ($types as $key => $type) {
            $prior[$key] ??= ['name' => $type['name'], 'unit' => self::unitText($type['unit'], $type['label'])];
        }
        $rows = [];
        foreach ($result['articles'] as $row) {
            if (is_array($row) && isset($ids[(string) ($row['id'] ?? '')])) {
                $rows[(string) $row['id']] = $row;
            }
        }
        $summary['groups'] += count($types);
        $summary['articles'] += count($rows);

        if ($dryRun) {
            $this->describe($ids, $rows, $types, $say);

            return;
        }

        $snapshots = [];
        $snap = function (CourseProduct $product) use (&$snapshots): void {
            $snapshots[spl_object_id($product)] ??= [$product, $this->journal->snapshot($product)];
        };

        // 1. Chaque article: precision, marque, contenu.
        foreach ($rows as $id => $row) {
            $product = $ids[$id]['product'];
            $entry = $ids[$id]['entry'];
            $snap($product);
            $target = CourseProductOrganizer::cleanName((string) ($row['type'] ?? ''));
            $type = $types[CourseProductOrganizer::key($target)] ?? null;
            if (!$contentsOnly) {
                $precision = is_string($row['precision'] ?? null) ? trim($row['precision']) : '';
                $current = $this->articles->precision($product);
                if ($precision !== '' && $precision !== (string) $current && !$product->isPrecisionByUser() && ($current === null || $full) && $this->journal->mayFill($user, $product, 'precision')) {
                    $this->articles->setPrecision($product, $precision, true);
                    ++$summary['precisions'];
                }
                $brand = is_string($row['brand'] ?? null) ? trim($row['brand']) : '';
                if ($brand !== '' && $this->articles->brand($product) === null && $this->journal->mayFill($user, $product, 'brand')) {
                    $product->setEncryptedBrand($this->encryption->encrypt(mb_substr($brand, 0, 80)));
                    ++$summary['brands'];
                }
            }
            // L'unite de comparaison qui vaudra pour cet article: celle de son type.
            $compareUnit = $contentsOnly || $type === null ? (string) $entry['unit'] : $type['unit'];
            $this->content($user, $product, $row, $compareUnit, $type['label'] ?? $entry['unitLabel'] ?? null, $summary, $say);
        }
        if ($contentsOnly) {
            foreach ($snapshots as [$product, $before]) {
                $this->journal->filled($user, $product, $before);
            }
            $this->entityManager->flush();
            $this->catalog->reset();

            return;
        }

        // 2. Le type de chaque article. Un article sans type recoit le sien; un article deja range n'en change
        // que dans un rangement complet, et jamais si son type a ete saisi manuellement.
        $moves = [];
        foreach ($rows as $id => $row) {
            $product = $ids[$id]['product'];
            $entry = $ids[$id]['entry'];
            $target = CourseProductOrganizer::cleanName((string) ($row['type'] ?? ''));
            if ($target === '' || ($entry['named'] && CourseProductOrganizer::key($target) === CourseProductOrganizer::key($entry['name']))) {
                continue;
            }
            $from = $entry['group'] instanceof CourseProductGroup ? $entry['group'] : null;
            if ($from !== null ? (!$full || !$this->movable($user, $product, $from)) : ($product->isGroupByUser() || !$this->journal->mayName($user, $product))) {
                continue;
            }
            $moves[CourseProductOrganizer::key($target)][] = ['product' => $product, 'from' => $from, 'name' => $target, 'label' => $ids[$id]['article']['label']];
        }
        foreach ($moves as $key => $bucket) {
            $name = $types[$key]['name'] ?? $bucket[0]['name'];
            $existing = $this->organizer->typeNamed($user, $name);
            if ($existing !== null) {
                // Le meme nom sert deja dans une autre famille: rien n'y est range d'office.
                [$elsewhere] = CourseProductOrganizer::majority($this->organizer->members($existing));
                if ($elsewhere !== null && $elsewhere !== $family['category']) {
                    $say(sprintf('   à voir : « %s » existe déjà dans la famille %s, %d article(s) de %s laissé(s) en place', $name, $elsewhere->getName(), count($bucket), $family['name']));
                    continue;
                }
            }
            // Une unite de comparaison reglee manuellement suit ses articles; deux reglages differents ne se melangent
            // pas.
            $userUnit = $existing !== null && $existing->isCompareByUser() && $existing->getCompareUnit() !== null ? [$existing->getCompareUnit(), $existing->getCompareLabel()] : null;
            $carried = false;
            $created = $existing === null;
            // Tous les articles d'un seul type passent ensemble sous un nom libre: ce type est simplement renomme
            // (il garde ses reglages, ses lignes de liste, ses prix).
            $sources = [];
            foreach ($bucket as $move) {
                if ($move['from'] !== null) {
                    $sources[spl_object_id($move['from'])] = $move['from'];
                }
            }
            $renamed = null;
            if ($existing === null && count($sources) === 1) {
                $source = reset($sources);
                $leaving = array_map(static fn (array $move): CourseProduct => $move['product'], array_values(array_filter($bucket, static fn (array $move): bool => $move['from'] === $source)));
                if (array_udiff($this->organizer->members($source), $leaving, static fn (CourseProduct $a, CourseProduct $b): int => spl_object_id($a) <=> spl_object_id($b)) === []) {
                    $nameBefore = $this->organizer->groupName($source);
                    $this->organizer->rename($source, $name, true);
                    $this->journal->renamed($user, $source, $nameBefore);
                    ++$summary['renamed'];
                    $say(sprintf('   type renommé : %s -> %s', $nameBefore, $name));
                    $renamed = $source;
                    $created = false;
                }
            }
            foreach ($bucket as $move) {
                if ($renamed !== null && $move['from'] === $renamed) {
                    continue;
                }
                /** @var CourseProduct $product */
                $product = $move['product'];
                /** @var CourseProductGroup|null $from */
                $from = $move['from'];
                if ($from !== null && $from->isCompareByUser() && $from->getCompareUnit() !== null) {
                    $own = [$from->getCompareUnit(), $from->getCompareLabel()];
                    if ($userUnit !== null && $userUnit !== $own) {
                        $say(sprintf('   à voir : %s reste sous « %s » (unité de comparaison réglée par vous, différente de celle de « %s »)', $move['label'], $this->organizer->groupName($from), $name));
                        continue;
                    }
                    if ($userUnit === null) {
                        $userUnit = $own;
                        $carried = true;
                    }
                }
                $moveState = $this->journal->beforeMove($product);
                $group = $this->organizer->assign($user, $product, $name, true);
                if ($group === null) {
                    continue;
                }
                if ($from === null) {
                    $this->journal->named($user, $product, $group, $created, $moveState);
                    ++$summary['named'];
                    $say(sprintf('   type : %s -> %s', $move['label'], $name));
                } else {
                    $this->journal->moved($user, $product, $from, $group, $created, $moveState);
                    ++$summary['moved'];
                    $say(sprintf('   type : %s : %s -> %s', $move['label'], $this->organizer->groupName($from), $name));
                }
                if ($carried && !$group->isCompareByUser()) {
                    $group->setCompare($userUnit[0], $userUnit[1])->setCompareByUser(true);
                }
            }
            $this->entityManager->flush();
        }
        $this->entityManager->flush();

        // 3. Chaque type: son unite de comparaison et sa sous-categorie, pour tous ses articles.
        foreach ($types as $type) {
            $group = $this->organizer->typeNamed($user, $type['name']);
            if ($group === null) {
                continue;
            }
            if (!$group->isCompareByUser() && $this->journal->mayUnit($user, $group) && in_array($type['unit'], CourseProductGroup::COMPARE_UNITS, true)
                && ($group->getCompareUnit() !== $type['unit'] || ($type['unit'] === CourseProductGroup::COMPARE_UNIT && $group->getCompareLabel() !== $type['label']))) {
                [$unitBefore, $labelBefore] = [$group->getCompareUnit(), $group->getCompareLabel()];
                $group->setCompare($type['unit'], $type['label']);
                $this->journal->unit($user, $group, $unitBefore, $labelBefore);
                ++$summary['units'];
            }
            // La liste de l'outil porte les sous-categories de toutes les familles: celle d'une autre vaut « Divers ».
            $sub = $subs[$type['sub']] ?? $subs['Divers'] ?? null;
            $members = array_values(array_filter($this->organizer->members($group), static fn (CourseProduct $member): bool => $member->getCategory() === $family['category']));
            // Une sous-categorie saisie manuellement pour ce type est conservee.
            if ($sub === null || array_filter($members, static fn (CourseProduct $member): bool => $member->isCategoryByUser() && $member->getSubcategory() !== null) !== []) {
                continue;
            }
            foreach ($members as $member) {
                if ($member->getSubcategory() !== $sub && $this->journal->mayFill($user, $member, 'subcategory')) {
                    $snap($member);
                    $member->setSubcategory($sub);
                    ++$summary['filed'];
                }
            }
        }
        foreach ($snapshots as [$product, $before]) {
            $this->journal->filled($user, $product, $before);
        }
        $this->entityManager->flush();
        $this->catalog->reset();
    }

    /**
     * Fin du rangement: les fiches d'articles devenues identiques de facon certaine (meme type, meme marque, meme
     * contenu) sont reunies, les autres rapprochements proposes, les types de produit vides archives.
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
     * Vrai si Claude peut ranger cet article sous un autre type: ni son type ni le nom de ce type n'ont ete saisis
     * manuellement, et aucun deplacement n'a ete annule.
     */
    private function movable(User $user, CourseProduct $product, mixed $group): bool
    {
        return !$product->isGroupByUser() && !($group instanceof CourseProductGroup && ($group->isNameByUser() || !$this->journal->mayRename($user, $group))) && $this->journal->mayMove($user, $product);
    }

    /**
     * Contenu d'un article: enregistre quand la reponse de Claude est sure, propose (jamais pose) quand ce n'est qu'une
     * estimation.
     *
     * @param array<string, mixed> $row
     * @param array<string, int|float> $summary
     * @param callable(string): void $say
     */
    private function content(User $user, CourseProduct $product, array $row, string $compareUnit, ?string $unitLabel, array &$summary, callable $say): void
    {
        $quantity = is_numeric($row['content_quantity'] ?? null) ? (float) $row['content_quantity'] : 0.0;
        $unit = (string) ($row['content_unit'] ?? '');
        $count = is_numeric($row['unit_count'] ?? null) ? (float) $row['unit_count'] : 0.0;
        $measured = in_array($unit, [CourseProduct::UNIT_G, CourseProduct::UNIT_KG, CourseProduct::UNIT_ML, CourseProduct::UNIT_L], true);
        $byUnit = $compareUnit === CourseProductGroup::COMPARE_UNIT;
        // Ce qui a ete annule sur cette fiche n'est ni repose ni propose a nouveau.
        $mayContent = $this->journal->mayFill($user, $product, 'quantity') && $product->getPackageQuantity() === null && $quantity > 0 && $measured;
        $mayCount = $this->journal->mayFill($user, $product, 'unitCount') && $product->getUnitCount() === null && $count > 0;
        $confidence = (string) ($row['confidence'] ?? '');
        if ($confidence === 'medium') {
            // Une estimation est gardee comme proposition, sans etre appliquee.
            $proposed = false;
            if ($mayContent && !$byUnit) {
                $product->proposeContent($quantity, $unit);
                $proposed = $product->getProposedContent() !== null;
            }
            if ($mayCount && $byUnit) {
                $product->proposeCount($count);
                $proposed = true;
            }
            $summary['proposals'] += $proposed ? 1 : 0;

            return;
        }
        if ($confidence !== 'high') {
            return;
        }
        $filled = [];
        if ($mayContent) {
            $product->setPackageQuantity($quantity)->setContentUnit($unit)->setContentSource('claude');
            $filled[] = CourseUnits::content($quantity, $unit);
        }
        // Le nombre d'unites sert a comparer « à l'unité »; au kilo ou au litre il ne sert qu'a dire « 6 × 1,5 l ».
        if ($mayCount && ($byUnit || $count > 1)) {
            // Un contenu saisi manuellement est conserve: seul le nombre d'unites y est ajoute.
            $product->setUnitCount($count);
            if ($mayContent || $product->getPackageQuantity() === null) {
                $product->setContentSource('claude');
            }
            $filled[] = rtrim(rtrim(number_format($count, 2, ',', ''), '0'), ',') . ' ' . ($unitLabel !== null && $unitLabel !== '' ? $unitLabel : 'unité') . '(s)';
        }
        if ($filled !== []) {
            ++$summary['contents'];
            $say(sprintf('   contenu : %s -> %s', $this->encryption->decrypt($product->getEncryptedName()), implode(', ', $filled)));
        }
    }

    /**
     * Essai a blanc: ce que Claude propose, type par type, sans rien ecrire.
     *
     * @param array<string, array{product: CourseProduct, entry: array<string, mixed>, article: array<string, mixed>}> $ids
     * @param array<string, array<string, mixed>> $rows
     * @param array<string, array{name: string, sub: string, unit: string, label: ?string}> $types
     * @param callable(string): void $say
     */
    private function describe(array $ids, array $rows, array $types, callable $say): void
    {
        $byType = [];
        foreach ($rows as $id => $row) {
            $target = CourseProductOrganizer::cleanName((string) ($row['type'] ?? ''));
            $byType[$target !== '' ? CourseProductOrganizer::key($target) : ''][] = [$ids[$id], $row, $target];
        }
        ksort($byType);
        foreach ($byType as $key => $bucket) {
            $type = $types[$key] ?? null;
            $say(sprintf('  %s  [%s · %s]', $key === '' ? '(sans type)' : ($type['name'] ?? $bucket[0][2]), $type !== null ? self::unitText($type['unit'], $type['label']) : '?', $type['sub'] ?? '?'));
            foreach ($bucket as [$known, $row]) {
                $content = is_numeric($row['content_quantity'] ?? null) && is_string($row['content_unit'] ?? null) ? CourseUnits::content((float) $row['content_quantity'], $row['content_unit']) : '';
                $say(sprintf('      - %s | marque : %s | précision : %s | contenu : %s%s (%s) | avant : %s',
                    $known['article']['name'],
                    is_string($row['brand'] ?? null) && $row['brand'] !== '' ? $row['brand'] : '—',
                    is_string($row['precision'] ?? null) && $row['precision'] !== '' ? $row['precision'] : '—',
                    $content !== '' ? $content : '—',
                    is_numeric($row['unit_count'] ?? null) ? ', ' . rtrim(rtrim(number_format((float) $row['unit_count'], 2, ',', ''), '0'), ',') . ' unité(s)' : '',
                    (string) ($row['confidence'] ?? '?'),
                    $known['entry']['named'] ? $known['entry']['name'] : '(sans type)'
                ));
            }
        }
    }

    /**
     * Vrai s'il reste a ce type quelque chose que Claude peut encore poser: un type pour ses articles, une
     * sous-categorie, une unite de comparaison. Ce qui a ete annule dans le journal ne compte pas: la fiche n'est pas
     * renvoyee inutilement a Claude a chaque rangement.
     *
     * @param array<string, mixed> $entry
     */
    private function pending(User $user, array $entry): bool
    {
        $products = array_map(static fn (array $article): CourseProduct => $article['product'], $entry['articles']);
        $any = static fn (callable $test): bool => array_filter($products, $test) !== [];
        $nameable = !$entry['named'] && $any(fn (CourseProduct $product): bool => !$product->isGroupByUser() && $this->journal->mayName($user, $product));
        $group = $entry['group'] ?? null;

        return $nameable
            || ($entry['sub'] === null && $any(fn (CourseProduct $product): bool => $this->journal->mayFill($user, $product, 'subcategory')))
            || (!$entry['unitChosen'] && ($group instanceof CourseProductGroup ? $this->journal->mayUnit($user, $group) : $nameable));
    }

    private static function unitText(?string $unit, ?string $label): string
    {
        return $unit === CourseProductGroup::COMPARE_UNIT ? 'unit (' . ($label !== null && $label !== '' ? $label : 'pièce') . ')' : (string) $unit;
    }

    /**
     * La forme du resultat, la meme pour toutes les familles d'un rangement: les outils ouvrent la demande, et un outil
     * different d'une famille a l'autre empecherait de relire les consignes dans le cache. Les sous-categories permises
     * pour la famille demandee sont dans la demande elle-meme.
     *
     * @param array<array{name: string, subs: array<array<string, mixed>>}> $families
     * @return array<string, mixed>
     */
    private static function schema(array $families, bool $full): array
    {
        $families = array_filter($families, static fn (array $family): bool => $family['subs'] !== []);
        $subcategories = array_values(array_unique(array_merge([], ...array_values(array_map(static fn (array $family): array => array_column($family['subs'], 'name'), $families)))));
        $otherFamilies = $full ? array_column($families, 'name') : [];
        $nullable = static fn (array $type): array => ['anyOf' => [$type, ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['types', 'articles'],
            'properties' => [
                'types' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => $otherFamilies !== [] ? ['name', 'subcategory', 'compare_unit', 'unit_label', 'better_family'] : ['name', 'subcategory', 'compare_unit', 'unit_label'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'subcategory' => ['type' => 'string', 'enum' => $subcategories],
                            'compare_unit' => ['type' => 'string', 'enum' => CourseProductGroup::COMPARE_UNITS],
                            'unit_label' => $nullable(['type' => 'string']),
                        ] + ($otherFamilies !== [] ? ['better_family' => $nullable(['type' => 'string', 'enum' => $otherFamilies])] : []),
                    ],
                ],
                'articles' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'type', 'precision', 'brand', 'content_quantity', 'content_unit', 'unit_count', 'confidence'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'type' => $nullable(['type' => 'string']),
                            'precision' => $nullable(['type' => 'string']),
                            'brand' => $nullable(['type' => 'string']),
                            'content_quantity' => $nullable(['type' => 'number']),
                            'content_unit' => $nullable(['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'l']]),
                            'unit_count' => $nullable(['type' => 'number']),
                            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        ],
                    ],
                ],
            ],
        ];
    }
}
