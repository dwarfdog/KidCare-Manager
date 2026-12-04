<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseContentParser;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\External\CourseOpenFoodFactsClient;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Recherche des produits du catalogue par Claude: a partir des libelles de ticket, trouver ce qu'est le
 * produit, son nom usuel (francais, sans marque), sa marque, sa contenance, sa categorie, et sa fiche
 * dans Open Food Facts quand elle existe (d'ou viennent le code-barres et la photo).
 *
 * Ce qui part chez Anthropic, par produit: ses libelles de ticket avec l'enseigne et le pays, son
 * code-barres et sa contenance quand ils sont connus, son dernier prix paye, sa categorie actuelle; et,
 * pour toute la demande, la liste des categories et des noms usuels deja en usage. Rien d'autre: ni le
 * nom de l'utilisateur, ni ses comptes, ni ses tickets.
 *
 * Ce qui est applique: le nom usuel (le produit rejoint le groupe de ce nom), la marque, la contenance
 * si elle manquait, la categorie sauf si l'utilisateur l'a choisie lui-meme (les tickets confirmes et la
 * repartition de leurs operations dans la Banque suivent), le code-barres quand la fiche ouverte est
 * sûrement celle de l'article, la photo de cette fiche. Une recherche peu assuree ne change rien.
 */
final class CourseProductResearcher
{
    /** Produits envoyes dans une meme demande. */
    public const BATCH = 8;
    /** « Autant qu'il y en a »: seul le budget du compte limite la recherche automatique. */
    public const AUTO_UNLIMITED = 100000;

    private const SYSTEM = <<<'TEXT'
        You identify grocery and household products from the labels printed on shop receipts in France and Germany. Your results organise a family's product catalogue in a self-hosted budgeting application: they decide under which everyday name each product is shown, in which spending category it counts, and which products are compared with each other across shops. Receipt labels are short, upper-cased and abbreviated by each chain in its own way ("AUC LAIT 1/2E BK 8X1L", "KLC.Kinderquark", "Pamp.BDP Gr.8 Maxi"); the people reading the catalogue want to see "Lait demi-écrémé" instead, with the brand and the content (8 x 1 L) recorded beside it.

        For each product you receive its receipt labels with the chain and country that printed them, and when known its barcode, the matching Open Food Facts record, its content, the last price paid and its current category.

        How to research:
        - Start from what the label and the chain already tell you. Store brands are a strong clue (Milbona, Pouce, K-Classic, Balea, Denkmit...). Fresh produce and other obvious generic items need no search at all.
        - Use search_open_food_facts to find the product's open record when it is a packaged product. Write the query the way a product page is written: brand, product, type or flavour, size. You can send several queries at once, for several products.
        - Use web_search only for a product you cannot identify with confidence from the label and Open Food Facts. It is billed per search and limited for the whole request, so keep it for the labels that are truly unclear.

        What to record for each product:
        - usual_name: the everyday French name a shopper would write on a shopping list, without any brand and without any size, weight, volume or pack count (the content is recorded separately, below), keeping what tells it apart from its neighbours (type, flavour, fat content, cut, organic, fresh, frozen or canned). Translate German products into French ("Kinder-Hose" becomes "Pantalon enfant"). Two products are given the same usual name when a shopper would treat them as the same thing, whatever the brand and the size: this name is the key under which shops are compared, each price being converted to the kilo, the litre or the unit. When the list of existing usual names already holds the right one, reuse it exactly as written.
        - brand: the commercial brand, store brands included; null for unbranded goods or when you do not know it.
        - content_quantity and content_unit: the content of one sales unit ("g", "kg", "ml", "l", or "piece" for a pack counted in pieces); both null when unknown.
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
        private readonly CourseProductCategoryFollower $follower,
        private readonly CourseProductRepository $products,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseReceiptLineRepository $lines,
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

    /**
     * Nombre de produits qui peuvent etre recherches sans le demander (0: aucun). Il n'y a plus de plafond en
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
     * Produits jamais recherches, les plus achetes d'abord.
     *
     * @return list<CourseProduct>
     */
    public function pending(User $user, ?int $limit = null, bool $spread = false): array
    {
        $purchases = $this->lines->countConfirmedByProduct($user);
        $pending = array_values(array_filter($this->products->findActiveForUser($user), static fn (CourseProduct $product): bool => $product->getResearchedAt() === null));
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
     * Recherche ces produits et applique ce qui est trouve.
     *
     * @param list<CourseProduct>        $products
     * @param (callable(string): void)|null $progress recoit une ligne par produit, pour une commande
     *
     * @return array{products: int, named: int, unsure: int, recategorized: int, merged: int, proposed: int, calls: int, webSearches: int, openSearches: int, inputTokens: int, cachedTokens: int, outputTokens: int, cost: float}
     */
    public function research(User $user, array $products, string $trigger = CourseAiUsage::TRIGGER_MANUAL, ?string $model = null, ?callable $progress = null): array
    {
        $this->errors = [];
        $this->journal->begin(CourseAiJournal::ORIGIN_RESEARCH);
        $summary = ['products' => 0, 'named' => 0, 'unsure' => 0, 'recategorized' => 0, 'merged' => 0, 'proposed' => 0, 'calls' => 0, 'webSearches' => 0, 'openSearches' => 0, 'inputTokens' => 0, 'cachedTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0];
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $categories = [];
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $categories[$category->getName()] = $category;
        }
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
            $instruction = "Categories:\n" . json_encode(array_keys($categories), JSON_UNESCAPED_UNICODE)
                . "\n\nUsual names already in use (reuse one exactly when it fits):\n" . json_encode($this->organizer->usualNames($user), JSON_UNESCAPED_UNICODE)
                . "\n\nProducts to research:\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

            // Le cout maximal du lot est reserve sur le budget du compte: sans budget, la recherche s'arrete la.
            $estimate = CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema(array_keys($categories))) . $instruction), AnthropicProductClient::MAX_TOKENS, count($batch));
            try {
                $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_PRODUCTS, $trigger, $estimate, count($batch));
            } catch (CourseAiBudgetException $exception) {
                $this->errors[] = $exception->getMessage();
                break;
            }
            ++$summary['calls'];
            try {
                $response = $this->client->research($model, self::SYSTEM, $instruction, self::schema(array_keys($categories)), $this->openSearch(...), count($batch), $estimate);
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
                $this->errors[] = $response['stopReason'] === 'refusal' ? 'Claude a décliné la recherche de ces produits.' : ($response['stopReason'] === 'budget' ? 'La recherche de ces produits a été arrêtée : elle allait dépasser la somme réservée sur votre budget.' : 'Claude n\'a pas rendu de résultat pour ces produits.');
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
            $this->follower->followProductCategories($user, $changes);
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
        $usualName = CourseProductOrganizer::cleanName((string) ($row['usual_name'] ?? ''));
        $product->markResearched($source, $confidence, $url);
        if ($confidence === 'low' || $usualName === '') {
            return false;
        }

        $current = $product->getGroup();
        if ($current === null && !$this->journal->mayName($user, $product)) {
            // Le nom que Claude avait donne a cet article a ete annule dans le journal: il ne lui en redonne pas.
        } elseif ($current === null) {
            // Premier nom usuel de l'article: pose tout de suite, annulable depuis le journal de Claude.
            $group = $this->organizer->assign($user, $product, $usualName);
            if ($group !== null) {
                $this->journal->named($user, $product, $group, $group->getId() === null);
            }
        } elseif (CourseProductOrganizer::key($this->organizer->groupName($current)) !== CourseProductOrganizer::key($usualName)) {
            // L'article a deja un nom usuel: lui en donner un autre attend l'accord de l'utilisateur.
            $this->journal->proposeMove($user, $product, $usualName);
        }
        $brand = trim((string) ($row['brand'] ?? ''));
        // La marque n'est posee que si la recherche en est sûre, jamais a la place d'une marque deja ecrite
        // (decision du 04/12/2026), et pas si l'utilisateur a annule celle que Claude avait posee.
        $written = $product->getEncryptedBrand() !== null && trim((string) $this->encryption->decrypt($product->getEncryptedBrand())) !== '';
        if ($brand !== '' && $confidence === 'high' && !$written && $this->journal->mayFill($user, $product, 'brand')) {
            $product->setEncryptedBrand($this->encryption->encrypt(mb_substr($brand, 0, 80)));
        }
        $quantity = is_numeric($row['content_quantity'] ?? null) ? (float) $row['content_quantity'] : null;
        $unit = in_array($row['content_unit'] ?? null, CourseProduct::UNITS, true) ? (string) $row['content_unit'] : null;
        if ($product->getPackageQuantity() === null && $quantity !== null && $quantity > 0 && $unit !== null && $this->journal->mayFill($user, $product, 'quantity')) {
            if ($confidence === 'high') {
                $product->setPackageQuantity($quantity)->setContentUnit($unit);
            } elseif ($unit !== CourseProduct::UNIT_PIECE) {
                // Confiance moyenne: la taille n'est pas sûre. Elle est proposee sur la fiche, a confirmer,
                // comme le fait le rangement du catalogue; elle n'entre dans aucun prix au kilo d'ici la.
                $product->proposeContent($quantity, $unit);
            } elseif ($product->getUnitCount() === null) {
                $product->proposeCount($quantity);
            }
        }
        $category = $categories[(string) ($row['category'] ?? '')] ?? null;
        if ($category !== null && !$product->isCategoryByUser()) {
            $product->setCategory($category);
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
     * Ce qui est dit de chaque produit dans la demande.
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
            $label = trim($this->encryption->decrypt($line->getEncryptedRawLabel()));
            $chain = trim((string) $store?->getChain()) !== '' ? trim((string) $store?->getChain()) : '?';
            $labels[$product->getId()][mb_strtolower($label . '|' . $chain)] = ['label' => $label, 'chain' => $chain, 'country' => (string) ($store?->getCountry() ?? '')];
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

    /** Recherche dans Open Food Facts pour le compte du modele. */
    private function openSearch(string $query): string
    {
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
                        'required' => ['id', 'usual_name', 'brand', 'content_quantity', 'content_unit', 'category', 'barcode', 'photo_barcode', 'source', 'source_url', 'confidence', 'same_article_as', 'note'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'usual_name' => ['type' => 'string'],
                            'brand' => $nullable(['type' => 'string']),
                            'content_quantity' => $nullable(['type' => 'number']),
                            'content_unit' => $nullable(['type' => 'string', 'enum' => CourseProduct::UNITS]),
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
