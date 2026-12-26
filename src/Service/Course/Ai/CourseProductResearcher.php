<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseContentParser;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\External\CourseOpenFoodFactsClient;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Recherche des produits du catalogue par Claude: a partir des libelles de ticket, trouver ce qu'est le
 * produit, son nom usuel (francais, sans marque), sa marque, sa contenance, sa categorie, et sa fiche
 * dans Open Food Facts quand elle existe (source du code-barres et de la photo).
 *
 * Ce qui part chez Anthropic, par produit: son nom, ses libelles de ticket avec l'enseigne et le pays, son
 * code-barres et la fiche Open Food Facts de ce code, sa contenance et son nombre d'unites quand ils sont connus, son dernier prix paye, sa categorie actuelle; et,
 * pour toute la demande, la liste des categories et des types de produit deja en usage. Rien d'autre: ni le
 * nom de l'utilisateur, ni ses comptes, ni ses tickets.
 *
 * Ce qui est applique: le type de produit (l'article rejoint ce type) et sa precision, la marque, la contenance
 * si elle manquait, la categorie sauf si elle a ete saisie manuellement (les tickets confirmes et la
 * repartition de leurs operations dans la Banque suivent), le code-barres quand la fiche ouverte est de facon certaine
 * celle de l'article, la photo de cette fiche. Une recherche peu assuree ne change rien.
 */
final class CourseProductResearcher
{
    /** Produits envoyes dans une meme demande. */
    public const BATCH = 8;
    /** Aucun plafond en nombre: seul le budget du compte limite la recherche automatique. */
    public const AUTO_UNLIMITED = 100000;
    private const WITHHELD_REASON = '{son|leur} nom porte un nom de personne ou un numéro personnel, ou vient d\'un document qui ne ressemble pas à un ticket de caisse.';

    private const SYSTEM = <<<'TEXT'
        You identify grocery and household products from the labels printed on shop receipts in France and Germany. Your results organise a family's product catalogue in a self-hosted budgeting application: they decide under which product type each product is shown, in which spending category it counts, and which products are compared with each other across shops. Receipt labels are short, upper-cased and abbreviated by each chain in its own way ("AUC LAIT 1/2E BK 8X1L", "KLC.Kinderquark", "Pamp.BDP Gr.8 Maxi"); the people reading the catalogue want to see it under the product type "Lait", as the article "demi-écrémé", with the brand and the content (8 x 1 L) recorded beside it.

        For each product you receive its receipt labels with the chain and country that printed them, and when known its barcode, the matching Open Food Facts record, its content, the last price paid and its current category.

        How to research:
        - Start from what the label and the chain already tell you. Store brands are a strong clue (Milbona, Pouce, K-Classic, Balea, Denkmit...). Fresh produce and other obvious generic items need no search at all.
        - Use search_open_food_facts to find the product's open record when it is a packaged product. Write the query the way a product page is written: brand, product, type or flavour, size. You can send several queries at once, for several products.
        - Use web_search only for a product you cannot identify with confidence from the label and Open Food Facts. It is billed per search and limited for the whole request, so keep it for the labels that are truly unclear.

        What to record for each product:
        - product_type: the broad, everyday kind of product, in French: the word a shopper writes on a shopping list ("Œufs", "Mimolette", "Emmental", "Yaourts nature", "Yaourts aux fruits", "Crème fraîche", "Lait", "Eau gazeuse", "Pâtes", "Jambon blanc", "Lessive", "Chaussettes"). All the articles of one type are compared with each other across brands and shops, each price being converted to the kilo, the litre or the unit. Broad on purpose: one type for a cheese whatever its form or age, one type "Œufs" whatever the farming method, one type "Lait" for entier and demi-écrémé; brand, size, pack count, flavour, form, age, fat level and organic never make a new type (they go into precision). But a type is a kind of product, not an aisle ("Fromages" or "Boissons" are too wide), and products a shopper would not swap are different types ("Beurre" / "Margarine", "Jambon blanc" / "Jambon cru", "Eau plate" / "Eau gazeuse"). Translate German products into French ("Kinder-Hose" belongs to "Pantalons enfant"). No brand, no size, no count. When the list of existing product types already holds the right one, reuse it exactly as written; only create a new type when none fits.
        - precision: what tells this article apart from the other articles of its type, in a few French words, lower case: variety, flavour, form, age, fat level, organic, who it is for ("extra-vieille, en bloc", "râpé", "demi-écrémé", "fraise", "plein air, calibre M", "bio"). Never the brand, never the size or the count, never what the type name already says. null when nothing distinguishes it.
        - brand: the commercial brand, store brands included; null for unbranded goods or when you do not know it.
        - content_quantity and content_unit ("g", "kg", "ml" or "l"): the TOTAL net content of everything the price pays for, never the content of one unit inside a pack. A label "6X1,5L" is 9 l with unit_count 6; "9/0,5l" is 4.5 l with unit_count 9; "4x125g" is 500 g with unit_count 4. Both null when unknown.
        - unit_count: the number of units in the pack: 6 for a pack of 6 bottles, 12 for a box of 12 eggs, 40 for a pack of 40 nappies, 1 for a thing sold alone. null when you cannot tell.
        - When the product already shows a content, it is the family's record of that total: repeat it unchanged and make unit_count consistent with it. A product showing 1,15 l is ONE bottle of 1,15 l (unit_count 1), even when another product is the pack of 6 of the same water. The last price tells which one you are looking at.
        - category: the one category of the list that fits. Use "Autres" only when none does.
        - barcode: the barcode of the Open Food Facts record only when that record is the very same article (same brand, same product, same size). Otherwise null. Never write a barcode from memory.
        - photo_barcode: the barcode of the Open Food Facts record whose picture best shows this product: the same article when you found it, otherwise the same brand and product in another size or flavour. It is only used to display a picture next to the product, so a close relative is fine; null when no record resembles it.
        - source: "open_food_facts" when a record identified the product, "web" when a web page did, "knowledge" when the label was enough. source_url: the page that settled it, or null.
        - confidence: "high" when you know exactly which article it is; "medium" when you are sure what kind of product it is but not of the exact brand or size; "low" when the label is too cryptic to tell what the product is. With "low", do not guess: nothing will be changed for that product.
        - same_article_as: the id of another product of this request that is the very same article under a different label (same brand, same size), else null.
        - note: one short sentence in French when something deserves the reader's attention (a doubt, two possible sizes), else an empty string.

        Finish by calling record_products once, with one entry per product, in the order received.
        TEXT;

    /** @var list<string> messages des demandes qui ont echoue pendant la derniere recherche */
    private array $errors = [];

    public function __construct(
        private readonly CourseProductAiClientInterface $client,
        private readonly CourseOpenFoodFactsClient $openFoodFacts,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseArticles $articles,
        private readonly CourseProductCategoryFollower $follower,
        private readonly CourseProductRepository $products,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseReceiptLineRepository $lines,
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

    /**
     * Nombre de produits qui peuvent etre recherches automatiquement (0: aucun). Pas de plafond en
     * nombre: la recherche automatique s'arrete quand le budget du compte ne suffit plus (CourseAiBudget).
     */
    public function automaticAllowance(User $user): int
    {
        if (!$this->isConfigured() || !$this->settings->forUser($user)->isProductResearchAuto() || !$this->budget->isOpen($user)) {
            return 0;
        }

        return self::AUTO_UNLIMITED;
    }

    /**
     * Vrai quand un article ne part pas: son nom porte quelque chose de personnel (CourseReceiptRedactor), ou est celui
     * d'une ligne retenue (CourseWithheldLines).
     *
     * @param array<string, true> $withheld
     */
    private function isWithheld(CourseProduct $product, array $withheld): bool
    {
        $name = $this->encryption->decrypt($product->getEncryptedName());

        return isset($withheld[CourseChains::fold($name)]) || $this->redactor->hidesLabel($name);
    }

    /** Nombre et raison des articles jamais recherches que pending() laisse de cote; null quand il n'y en a aucun. */
    public function setAside(User $user): ?string
    {
        $withheld = $this->withheld->labels($user);
        $count = count(array_filter($this->products->findActiveForUser($user), fn (CourseProduct $product): bool => $product->getResearchedAt() === null && $this->isWithheld($product, $withheld)));

        return $count > 0 ? FrenchCount::format('%d article(s) jamais recherché(s) {n\'est|ne sont} pas envoyé(s) à Claude : ' . self::WITHHELD_REASON, $count) : null;
    }

    /**
     * Produits jamais recherches, les plus achetes d'abord. Un article dont le nom porte quelque chose de personnel n'y
     * figure pas.
     *
     * @return list<CourseProduct>
     */
    public function pending(User $user, ?int $limit = null, bool $spread = false): array
    {
        $purchases = $this->lines->countConfirmedByProduct($user);
        $withheld = $this->withheld->labels($user);
        $pending = array_values(array_filter($this->products->findActiveForUser($user), fn (CourseProduct $product): bool => $product->getResearchedAt() === null && !$this->isWithheld($product, $withheld)));
        usort($pending, static fn (CourseProduct $a, CourseProduct $b): int => [$purchases[$b->getId()] ?? 0, $a->getId()] <=> [$purchases[$a->getId()] ?? 0, $b->getId()]);
        if ($spread && $limit !== null) {
            // Un echantillon qui parcourt les enseignes a tour de role, pour un essai representatif.
            $byChain = [];
            foreach ($pending as $product) {
                $byChain[$this->context([$product])[$product->getId()]['labels'][0]['chain'] ?? '?'][] = $product;
            }
            $pending = [];
            while (count($pending) < $limit && array_filter($byChain) !== []) {
                foreach ($byChain as $chain => $list) {
                    if ($list !== [] && count($pending) < $limit) {
                        $pending[] = array_shift($byChain[$chain]);
                    }
                }
            }
        }

        return $limit !== null ? array_slice($pending, 0, $limit) : $pending;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Recherche ces articles et applique ce qui est trouve.
     *
     * @param list<CourseProduct>        $products
     * @param (callable(string): void)|null $progress recoit une ligne par produit, pour une commande
     *
     * @return array{products: int, named: int, unsure: int, recategorized: int, verified: int, kept: int, failed: int, reason: ?string, merged: int, proposed: int, calls: int, webSearches: int, openSearches: int, inputTokens: int, cachedTokens: int, outputTokens: int, cost: float} verified: operations verifiees de la Banque dont la repartition est gardee malgre une famille changee
     */
    public function research(User $user, array $products, string $trigger = CourseAiUsage::TRIGGER_MANUAL, ?string $model = null, ?callable $progress = null): array
    {
        $this->errors = [];
        $this->journal->begin(CourseAiJournal::ORIGIN_RESEARCH);
        $summary = ['products' => 0, 'named' => 0, 'unsure' => 0, 'recategorized' => 0, 'verified' => 0, 'kept' => 0, 'failed' => 0, 'reason' => null, 'merged' => 0, 'proposed' => 0, 'calls' => 0, 'webSearches' => 0, 'openSearches' => 0, 'inputTokens' => 0, 'cachedTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0];
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $categories = [];
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $categories[$category->getName()] = $category;
        }
        $withheld = $this->withheld->labels($user);
        $sendable = array_values(array_filter($products, fn (CourseProduct $product): bool => !$this->isWithheld($product, $withheld)));
        if (count($sendable) < count($products)) {
            $this->errors[] = FrenchCount::format('%d article(s) {n\'a|n\'ont} pas été envoyé(s) à Claude : ' . self::WITHHELD_REASON, count($products) - count($sendable));
        }
        $products = $sendable;
        if ($products === [] || $categories === []) {
            return $summary;
        }

        $hints = [];
        foreach (array_chunk($products, self::BATCH) as $batch) {
            $changes = [];
            $context = $this->context($batch);
            $ids = [];
            $payload = [];
            foreach ($batch as $index => $product) {
                $ids['p' . ($index + 1)] = $product;
                $payload[] = ['id' => 'p' . ($index + 1)] + $context[$product->getId()];
            }
            // Le debut, le meme d'un lot a l'autre tant qu'aucun type de produit n'est cree, se relit dans le cache.
            $stable = "Categories:\n" . json_encode(array_keys($categories), JSON_UNESCAPED_UNICODE)
                . "\n\nProduct types already in use (reuse one exactly when it fits):\n" . json_encode(array_values(array_filter($this->organizer->usualNames($user), fn (string $name): bool => !$this->redactor->hidesLabel($name))), JSON_UNESCAPED_UNICODE);
            $instruction = "\n\nProducts to research:\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

            // Le cout maximal du lot est reserve sur le budget du compte: sans budget, la recherche s'arrete la.
            $estimate = CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema(array_keys($categories))) . $stable . $instruction), AnthropicProductClient::MAX_TOKENS, count($batch));
            try {
                $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_PRODUCTS, $trigger, $estimate, count($batch));
            } catch (CourseAiBudgetException $exception) {
                $this->errors[] = $exception->getMessage();
                break;
            }
            ++$summary['calls'];
            try {
                $response = $this->client->research($model, self::SYSTEM, $instruction, self::schema(array_keys($categories)), $this->openSearch(...), count($batch), $estimate, $stable);
            } catch (CourseAiException $exception) {
                $this->errors[] = $exception->getMessage();
                $this->budget->settleFailure($usage, $exception);
                $summary['cost'] = round($summary['cost'] + $usage->getEstimatedCost(), 4);
                $this->entityManager->flush();
                continue;
            }
            $rows = is_array($response['result']['products'] ?? null) ? $response['result']['products'] : null;
            // Consommation, cout reel et issue de la demande: regles en un seul endroit (CourseAiBudget).
            $cost = $this->budget->settleResponse($usage, $response, $rows !== null);
            $summary['webSearches'] += $response['webSearches'];
            $summary['openSearches'] += $response['openSearches'];
            $summary['inputTokens'] += $response['inputTokens'] + $response['cacheWriteTokens'];
            $summary['cachedTokens'] += $response['cachedTokens'];
            $summary['outputTokens'] += $response['outputTokens'];
            $summary['cost'] = round($summary['cost'] + $cost, 4);

            if ($rows === null) {
                $this->errors[] = $response['stopReason'] === 'refusal' ? 'Claude a décliné la recherche de ces articles.' : ($response['stopReason'] === 'budget' ? 'La recherche de ces articles a été arrêtée : elle allait dépasser la somme réservée sur votre budget.' : 'Claude n\'a pas rendu de résultat pour ces articles.');
                $this->entityManager->flush();
                continue;
            }

            foreach ($rows as $row) {
                $product = is_array($row) ? ($ids[(string) ($row['id'] ?? '')] ?? null) : null;
                if ($product === null) {
                    continue;
                }
                unset($ids[(string) $row['id']]);
                ++$summary['products'];
                $before = $product->getCategory();
                $snapshot = $this->journal->snapshot($product);
                $applied = $this->apply($user, $product, $row, $categories);
                // Les complements poses sur la fiche sont notes au journal de Claude: ils s'annulent apres coup.
                $this->journal->filled($user, $product, $snapshot);
                if (!$applied) {
                    ++$summary['unsure'];
                } else {
                    ++$summary['named'];
                    if ($product->getCategory() !== $before) {
                        $changes[] = ['product' => $product, 'from' => $before];
                    }
                    $other = null;
                    foreach ($batch as $index => $candidate) {
                        if ('p' . ($index + 1) === (string) ($row['same_article_as'] ?? '') && $candidate !== $product) {
                            $other = $candidate;
                        }
                    }
                    if ($other !== null) {
                        $hints[] = [$product, $other, 'Claude y voit le même article sous deux libellés.'];
                    }
                }
                if ($progress !== null) {
                    $progress(sprintf(
                        '%-34s => %-38s | %-14s | %-28s | %-15s %-6s %s%s',
                        mb_substr($this->encryption->decrypt($product->getEncryptedName()), 0, 34),
                        mb_substr($applied ? (string) $this->organizer->usualName($product) : '(inchangé)', 0, 38),
                        mb_substr((string) ($row['brand'] ?? '-'), 0, 14),
                        mb_substr(($before?->getName() ?? '-') . ($product->getCategory() !== $before ? ' -> ' . $product->getCategory()?->getName() : ''), 0, 28),
                        (string) ($row['source'] ?? ''),
                        (string) ($row['confidence'] ?? ''),
                        $product->getImageUrl() !== null ? '[photo] ' : '',
                        (string) ($row['note'] ?? ''),
                    ));
                }
            }
            $this->entityManager->flush();
            // Les tickets confirmes et la repartition de leurs operations suivent les nouvelles categories,
            // lot par lot: une recherche interrompue ne laisse pas des produits reclasses sans leurs tickets.
            $summary['recategorized'] += count($changes);
            $followed = $this->follower->followProductCategories($user, $changes);
            foreach (['verified', 'kept', 'failed'] as $key) {
                $summary[$key] += $followed[$key];
            }
            $summary['reason'] ??= $followed['reason'];
        }

        $organized = $this->organizer->organize($user, $hints);
        $summary['merged'] = $organized['merged'];
        $summary['proposed'] = $organized['proposed'];
        $this->entityManager->flush();

        return $summary;
    }

    /**
     * Applique la fiche trouvee pour un produit. Rend faux quand la recherche n'est pas assez assuree:
     * le produit est alors seulement note comme recherche.
     *
     * @param array<string, mixed>          $row
     * @param array<string, CourseCategory> $categories
     */
    private function apply(User $user, CourseProduct $product, array $row, array $categories): bool
    {
        $confidence = in_array($row['confidence'] ?? null, ['high', 'medium', 'low'], true) ? (string) $row['confidence'] : 'low';
        $source = in_array($row['source'] ?? null, ['open_food_facts', 'web', 'knowledge'], true) ? (string) $row['source'] : 'knowledge';
        $url = is_string($row['source_url'] ?? null) && preg_match('#^https?://#', $row['source_url']) === 1 ? $row['source_url'] : null;
        $usualName = CourseProductOrganizer::cleanName((string) ($row['product_type'] ?? ''));
        $product->markResearched($source, $confidence, $url);
        if ($confidence === 'low' || $usualName === '') {
            return false;
        }

        $current = $product->getGroup();
        if ($current === null && !$this->journal->mayName($user, $product)) {
            // Le nom que Claude avait donne a cet article a ete annule dans le journal: aucun autre ne lui est donne.
        } elseif ($current === null) {
            // Premier nom usuel de l'article: pose tout de suite, annulable depuis le journal de Claude.
            $carried = $this->journal->beforeMove($product);
            $group = $product->isGroupByUser() ? null : $this->organizer->assign($user, $product, $usualName, true);
            if ($group !== null) {
                $this->journal->named($user, $product, $group, $group->getId() === null, $carried);
            }
        } elseif (CourseProductOrganizer::key($this->organizer->groupName($current)) !== CourseProductOrganizer::key($usualName) && !$product->isGroupByUser() && !$current->isNameByUser()) {
            // L'article a deja un type: lui en donner un autre attend l'accord de l'utilisateur (jamais propose quand
            // ce type a ete saisi manuellement).
            $this->journal->proposeMove($user, $product, $usualName);
        }
        // La precision est posee quand l'article n'en a pas; une precision saisie manuellement est conservee.
        $precision = is_string($row['precision'] ?? null) ? trim($row['precision']) : '';
        if ($precision !== '' && $this->organizer->precision($product) === null && !$product->isPrecisionByUser() && $this->journal->mayFill($user, $product, 'precision')) {
            $this->articles->setPrecision($product, $precision, true);
        }
        $brand = trim((string) ($row['brand'] ?? ''));
        // La marque n'est posee que si la recherche est sure, jamais a la place d'une marque deja ecrite, ni apres
        // l'annulation de celle que Claude avait posee.
        $written = $product->getEncryptedBrand() !== null && trim((string) $this->encryption->decrypt($product->getEncryptedBrand())) !== '';
        if ($brand !== '' && $confidence === 'high' && !$written && $this->journal->mayFill($user, $product, 'brand')) {
            $product->setEncryptedBrand($this->encryption->encrypt(mb_substr($brand, 0, 80)));
        }
        $this->content($user, $product, $row, $confidence);
        $category = $categories[(string) ($row['category'] ?? '')] ?? null;
        // La famille se regle sur le type de produit, pour tous ses articles: celle que la recherche propose ne
        // vaut que pour un article sans type, ou seul dans le sien.
        if ($category !== null && !$product->isCategoryByUser() && $this->organizer->ownsItsFamily($product)) {
            $product->setCategory($category);
            // Une sous-categorie n'a de sens que dans sa famille.
            if ($product->getSubcategory()?->getCategory() !== $category) {
                $product->setSubcategory(null);
            }
        }

        // La fiche ouverte: relue par l'application elle-meme, pour ne garder ni un code-barres ni une
        // photo qui n'existeraient pas.
        $digits = static function (mixed $value): string {
            $code = preg_replace('/\D/', '', (string) $value) ?? '';

            return strlen($code) >= 8 && strlen($code) <= 14 ? $code : '';
        };
        $barcode = $digits($row['barcode'] ?? '');
        $image = null;
        // D'abord la fiche de l'article lui-meme (son code-barres connu, sinon celui que la recherche a trouve).
        foreach (array_unique(array_filter([(string) $product->getBarcode(), $barcode])) as $code) {
            $record = $this->record($code);
            if ($record === null) {
                continue;
            }
            $image ??= $record['image'];
            if ($product->getBarcode() === null && $code === $barcode && $confidence === 'high' && $this->journal->mayFill($user, $product, 'barcode')) {
                $product->setBarcode($barcode)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_AI);
            }
        }
        // A defaut, la photo d'une fiche voisine (meme marque et meme produit), pour illustrer seulement.
        $photo = $digits($row['photo_barcode'] ?? '');
        if ($image === null && $photo !== '') {
            $image = $this->record($photo)['image'] ?? null;
        }
        if ($image !== null && $this->journal->mayFill($user, $product, 'image')) {
            $product->setImageUrl($image);
        }

        return true;
    }

    /**
     * Fiche d'Open Food Facts pour ce code-barres, ou null quand elle n'existe pas ou que le service ne repond pas.
     *
     * @return array{barcode:string, name:?string, nameFr:?string, nameDe:?string, brand:?string, quantity:?string, image:?string}|null
     */
    private function record(string $barcode): ?array
    {
        try {
            return $this->openFoodFacts->product($barcode);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Description de chaque produit dans la demande.
     *
     * @param list<CourseProduct> $products
     * @return array<int, array<string, mixed>> par identifiant de produit
     */
    private function context(array $products): array
    {
        $labels = [];
        $last = [];
        foreach ($this->lines->findConfirmedForProducts($products[0]->getUser() ?? throw new \LogicException('Produit sans utilisateur.'), $products) as $line) {
            $product = $line->getProduct();
            $receipt = $line->getReceipt();
            $store = $receipt?->getStore();
            if ($product === null || $receipt === null) {
                continue;
            }
            $label = $this->withheld->isWithheld($receipt) ? '' : trim($this->encryption->decrypt($line->getEncryptedRawLabel()));
            $chain = trim((string) $store?->getChain()) !== '' ? trim((string) $store?->getChain()) : '?';
            $chain = $this->redactor->hidesLabel($chain) ? '?' : $chain;
            if ($label !== '' && !$this->redactor->hidesLabel($label, $line->getLineTotal())) {
                $labels[$product->getId()][mb_strtolower($label . '|' . $chain)] = ['label' => $label, 'chain' => $chain, 'country' => (string) ($store?->getCountry() ?? '')];
            }
            $date = $receipt->getPurchaseDate();
            if ($date !== null && $line->getQuantity() > 0 && (!isset($last[$product->getId()]) || $date >= $last[$product->getId()]['date'])) {
                $last[$product->getId()] = ['date' => $date, 'amount' => round(($line->getUnitPrice() ?? $line->getLineTotal() / $line->getQuantity()), 2), 'per' => $line->getUnit()];
            }
        }

        $context = [];
        foreach ($products as $product) {
            $name = $this->encryption->decrypt($product->getEncryptedName());
            $entry = [
                'labels' => array_values($labels[$product->getId()] ?? []) ?: [['label' => $name, 'chain' => '?', 'country' => '']],
                'catalogue_name' => $name,
                'barcode' => $product->getBarcode(),
                'content' => $product->getPackageQuantity() !== null && $product->getContentUnit() !== null
                    ? ['quantity' => $product->getPackageQuantity(), 'unit' => $product->getContentUnit()]
                    : CourseContentParser::parse($name),
                'unit_count' => $product->getUnitCount(),
                'last_price' => isset($last[$product->getId()]) ? ['amount_eur' => $last[$product->getId()]['amount'], 'per' => $last[$product->getId()]['per']] : null,
                'current_category' => $product->getCategory()?->getName(),
            ];
            if ($product->getBarcode() !== null) {
                try {
                    $record = $this->openFoodFacts->product($product->getBarcode());
                    $entry['open_food_facts_record'] = $record !== null ? ['name' => $record['nameFr'] ?? $record['name'], 'brand' => $record['brand'], 'quantity' => $record['quantity']] : null;
                } catch (\Throwable) {
                    $entry['open_food_facts_record'] = null;
                }
            }
            $context[$product->getId()] = $entry;
        }

        return $context;
    }

    /**
     * Contenu total et nombre d'unites d'un article: enregistres quand la reponse est sure, proposes (jamais poses) sinon,
     * comme le fait le rangement du catalogue. Une valeur deja presente est conservee.
     *
     * @param array<string, mixed> $row
     */
    private function content(User $user, CourseProduct $product, array $row, string $confidence): void
    {
        $quantity = is_numeric($row['content_quantity'] ?? null) ? (float) $row['content_quantity'] : 0.0;
        $unit = (string) ($row['content_unit'] ?? '');
        $count = is_numeric($row['unit_count'] ?? null) ? (float) $row['unit_count'] : 0.0;
        $byUnit = ($product->getGroup() ?? $product)->getCompareUnit() === CourseProductGroup::COMPARE_UNIT;
        // Ce qui a ete annule sur cette fiche n'est ni repose ni propose a nouveau.
        $mayContent = $product->getPackageQuantity() === null && $quantity > 0 && in_array($unit, CourseProduct::CONTENT_UNITS, true) && $this->journal->mayFill($user, $product, 'quantity');
        $mayCount = $product->getUnitCount() === null && $count > 0 && $this->journal->mayFill($user, $product, 'unitCount');
        if ($confidence !== 'high') {
            // Une estimation est proposee sur la fiche, a reprendre ou non: aucun prix n'en depend d'ici la.
            if ($mayContent && !$byUnit) {
                $product->proposeContent($quantity, $unit);
            }
            if ($mayCount && $byUnit) {
                $product->proposeCount($count);
            }

            return;
        }
        if ($mayContent) {
            $product->setPackageQuantity($quantity)->setContentUnit($unit)->setContentSource('claude');
        }
        // Le nombre d'unites sert a comparer « à l'unité »; au kilo ou au litre il ne sert qu'a dire « 6 × 1,5 l ».
        if ($mayCount && ($byUnit || $count > 1)) {
            // Un contenu saisi manuellement garde son origine: seul le nombre d'unites y est ajoute.
            $product->setUnitCount($count);
            if ($mayContent || $product->getPackageQuantity() === null) {
                $product->setContentSource('claude');
            }
        }
    }

    /** Recherche dans Open Food Facts pour le compte du modele. */
    private function openSearch(string $query): string
    {
        if ($this->redactor->hidesLabel($query)) {
            return 'This search was not run: its words look like a person\'s details. Search for the product only.';
        }
        // Les demandes arrivent par rafales (plusieurs produits a la fois): un court delai menage le service.
        usleep(250_000);
        $found = $this->openFoodFacts->search($query, 6);

        return $found === [] ? 'No record carries any of these words. Try other words: the brand alone, or the product name in the language of the country.' : (string) json_encode($found, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<string> $categories
     * @return array<string, mixed>
     */
    private static function schema(array $categories): array
    {
        $nullable = static fn (array $type): array => ['anyOf' => [$type, ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['products'],
            'properties' => [
                'products' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'product_type', 'precision', 'brand', 'content_quantity', 'content_unit', 'unit_count', 'category', 'barcode', 'photo_barcode', 'source', 'source_url', 'confidence', 'same_article_as', 'note'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'product_type' => ['type' => 'string'],
                            'precision' => $nullable(['type' => 'string']),
                            'brand' => $nullable(['type' => 'string']),
                            'content_quantity' => $nullable(['type' => 'number']),
                            'content_unit' => $nullable(['type' => 'string', 'enum' => CourseProduct::CONTENT_UNITS]),
                            'unit_count' => $nullable(['type' => 'number']),
                            'category' => ['type' => 'string', 'enum' => array_values($categories)],
                            'barcode' => $nullable(['type' => 'string']),
                            'photo_barcode' => $nullable(['type' => 'string']),
                            'source' => ['type' => 'string', 'enum' => ['open_food_facts', 'web', 'knowledge']],
                            'source_url' => $nullable(['type' => 'string']),
                            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                            'same_article_as' => $nullable(['type' => 'string']),
                            'note' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
