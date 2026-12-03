<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseSettings;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseChains;
use App\Service\Course\External\CourseExternalException;
use App\Service\Course\External\CourseExternalPriceService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prix du jour des produits d'une liste de courses, cherches a la demande dans les magasins choisis:
 *  - dans Open Prices (releves publics, gratuits) pour les articles qui ont un code-barres, quand un
 *    magasin est relie a OpenStreetMap;
 *  - par Claude sur le web (site, drive ou catalogue de l'enseigne), une demande par magasin.
 * Ce qui part chez Anthropic: le nom usuel, la marque, la contenance et le code-barres des articles,
 * l'enseigne, le pays et la commune du magasin. Un prix trouve n'est garde qu'avec sa page d'origine,
 * et il est toujours affiche avec sa source et sa date.
 */
final class CourseDayPriceFinder
{
    public const MAX_STORES = 6;

    private const SYSTEM = <<<'TEXT'
        You look up today's shelf prices for a French family's shopping list, in one specific shop. Your results are shown next to the prices from the family's own receipts, labelled with their source and date, and they decide in which shop each product gets bought: a wrong price does more harm than no price.

        For the shop named in the request, find for each product of the list the current price of the article this shop sells for it.
        - Search the chain's own website first (online shop, drive or click-and-collect for that town, weekly leaflet), in the language of the shop's country; then well-known price pages that quote this chain by name. A price from another chain is useless here.
        - A search result rarely shows the price itself: open the product or shop page it points to with web_fetch and read the price there.
        - When a product names a brand or an article, price that one. Otherwise price the cheapest ordinary article that matches the usual name, which is often the chain's own brand.
        - Give the normal shelf price. Set discounted to true only when the only price you can find is a promotion.
        - Report the price of ONE sold piece together with its net content, or the price per kg or per litre for products sold by weight, exactly as the page shows them. Never derive a price from another size, and never estimate one.
        - source_url is the page where you read the price.
        - confidence: "high" when the page belongs to the chain and shows this town's shop or a national price; "medium" for a chain page of another town or a recent leaflet; "low" otherwise.
        - When you cannot find a price you can stand behind, return found: false for that product. That is a normal, expected answer: many shops do not publish their prices.
        You have a limited number of web searches. Spend them on the products most likely to be listed online, and stop searching for a product after two attempts that lead nowhere.
        TEXT;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> pour chaque magasin sans aucun prix, ce que Claude en dit */
    private array $notes = [];

    public function __construct(
        private readonly CourseProductAiClientInterface $client,
        private readonly CourseCatalog $catalog,
        private readonly CourseExternalPriceService $openPrices,
        private readonly CourseStoreRepository $stores,
        private readonly CoursePriceObservationRepository $dayPrices,
        private readonly CourseSettingsRepository $settings,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAiBudget $budget,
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

    /** @return list<string> */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @param list<string> $storePublicIds magasins ou chercher
     * @param callable(string): void|null $progress
     *
     * @return array{items: int, stores: int, found: int, public: int, calls: int, webSearches: int, cost: float}
     */
    public function refresh(User $user, CourseShoppingList $list, array $storePublicIds, ?string $model = null, ?callable $progress = null): array
    {
        $this->errors = [];
        $this->notes = [];
        $summary = ['items' => 0, 'stores' => 0, 'found' => 0, 'public' => 0, 'calls' => 0, 'webSearches' => 0, 'cost' => 0.0];
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $catalog = $this->catalog->build($user);

        // Les lignes a chercher: celles du catalogue, pas encore prises.
        $wanted = [];
        foreach ($list->getItems() as $item) {
            if ($item->isChecked()) {
                continue;
            }
            $group = $item->getGroup();
            $product = $item->getProduct();
            $entry = $group !== null ? $this->catalog->entry($user, 'g' . $group->getPublicId()) : ($product !== null ? $this->catalog->entry($user, $this->catalog->keyOf($product)) : null);
            if ($entry === null) {
                continue;
            }
            $wanted[] = ['item' => $item, 'entry' => $entry, 'group' => $entry['group'], 'product' => $product];
        }
        $summary['items'] = count($wanted);
        $stores = array_slice(array_values(array_filter($this->stores->findActiveForUser($user), static fn (CourseStore $store): bool => in_array($store->getPublicId(), $storePublicIds, true))), 0, self::MAX_STORES);
        if ($wanted === [] || $stores === []) {
            return $summary;
        }

        // Open Prices, pour les articles a code-barres, si un magasin choisi est relie a OpenStreetMap.
        if (array_filter($stores, static fn (CourseStore $store): bool => $store->getOsmRef() !== null) !== []) {
            $seen = [];
            foreach ($wanted as $row) {
                foreach ($row['entry']['articles'] as $article) {
                    $product = $article['product'];
                    if ($product->getBarcode() === null || isset($seen[$product->getId()]) || count($seen) >= 30 || ($row['product'] !== null && $row['product'] !== $product)) {
                        continue;
                    }
                    $seen[$product->getId()] = true;
                    try {
                        $summary['public'] += $this->openPrices->refreshPrices($user, $product)['added'];
                    } catch (CourseExternalException $exception) {
                        $this->errors[] = 'Open Prices : ' . $exception->getMessage();
                        break 2;
                    }
                }
            }
        }

        foreach ($stores as $store) {
            $storeName = $this->encryption->decrypt($store->getEncryptedName());
            $chain = trim((string) $store->getChain()) !== '' ? trim((string) $store->getChain()) : $storeName;
            $ids = [];
            $payload = [];
            foreach ($wanted as $index => $row) {
                $id = 'i' . ($index + 1);
                $ids[$id] = $row;
                $articles = [];
                foreach ($row['entry']['articles'] as $article) {
                    if ($row['product'] !== null && $row['product'] !== $article['product']) {
                        continue;
                    }
                    $articles[] = array_filter([
                        'brand' => $article['brand'],
                        'content' => $article['contentText'] !== '' ? $article['contentText'] : null,
                        'barcode' => $article['product']->getBarcode(),
                        'bought_here' => isset($article['prices'][(int) $store->getId()]) ? true : null,
                    ], static fn (mixed $value): bool => $value !== null);
                    if (count($articles) >= 3) {
                        break;
                    }
                }
                $payload[] = array_filter([
                    'id' => $id,
                    'usual_name' => $row['entry']['name'],
                    'compared_per' => $row['entry']['unitLabel'],
                    'must_be' => $row['product'] !== null ? 'the article below' : ($row['item']->getEncryptedBrand() !== null ? 'brand ' . $this->encryption->decrypt($row['item']->getEncryptedBrand()) : null),
                    'known_articles' => array_values(array_filter($articles)),
                ], static fn (mixed $value): bool => $value !== null && $value !== []);
            }
            $instruction = 'Shop: ' . json_encode(array_filter([
                'chain' => $chain,
                'town' => CourseChains::commune($storeName, $store->getChain()) ?: null,
                'country' => $store->getCountry(),
            ]), JSON_UNESCAPED_UNICODE)
                . "\nDate: " . (new \DateTimeImmutable())->format('Y-m-d')
                . "\n\nProducts:\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            // Le cout maximal de la recherche dans ce magasin est reserve sur le budget du compte.
            [$searches, $fetches] = [min(30, 2 * count($payload) + 2), min(20, 2 * count($payload))];
            $estimate = CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema()) . $instruction), AnthropicProductClient::MAX_TOKENS, $searches, $fetches);
            try {
                $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_PRICES, CourseAiUsage::TRIGGER_MANUAL, $estimate, count($payload));
            } catch (CourseAiBudgetException $exception) {
                $this->errors[] = $exception->getMessage();
                break;
            }
            ++$summary['calls'];
            try {
                $response = $this->client->ask($model, self::SYSTEM, $instruction, 'record_prices', 'Record the result: one entry per product of the request, found or not. Call it exactly once, when your searches are finished; nothing is saved otherwise.', self::schema(), $searches, AnthropicProductClient::MAX_TOKENS, $fetches, $estimate);
            } catch (CourseAiException $exception) {
                $this->errors[] = $storeName . ' : ' . $exception->getMessage();
                $this->budget->settle($usage);
                $this->entityManager->flush();
                continue;
            }
            $cost = CourseAiPricing::cost($response);
            $usage->setModel($response['model'] !== '' ? $response['model'] : $model)
                ->setInputTokens($response['inputTokens'] + $response['cachedTokens'] + $response['cacheWriteTokens'])
                ->setOutputTokens($response['outputTokens'])
                ->setWebSearches($response['webSearches'])
                ->setEstimatedCost($cost);
            $summary['webSearches'] += $response['webSearches'];
            $summary['cost'] = round($summary['cost'] + $cost, 4);
            $rows = is_array($response['result']['prices'] ?? null) ? $response['result']['prices'] : null;
            if ($rows === null) {
                $usage->setStatus($response['stopReason'] === 'refusal' ? CourseAiUsage::STATUS_REFUSED : CourseAiUsage::STATUS_ERROR);
                $this->errors[] = $storeName . ' : ' . ($response['stopReason'] === 'refusal' ? 'Claude a décliné la recherche.' : ($response['stopReason'] === 'budget' ? 'recherche arrêtée, elle allait dépasser la somme réservée sur votre budget.' : 'Claude n\'a pas rendu de résultat.'));
                $this->budget->settle($usage);
                $this->entityManager->flush();
                continue;
            }
            $usage->setStatus(CourseAiUsage::STATUS_OK);
            $this->budget->settle($usage);
            ++$summary['stores'];

            $found = 0;
            $firstNote = null;
            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['note'] ?? null) && trim($row['note']) !== '' && ($row['found'] ?? false) !== true) {
                    $firstNote ??= trim($row['note']);
                }
                $target = is_array($row) ? ($ids[(string) ($row['id'] ?? '')] ?? null) : null;
                $price = is_array($row) && is_numeric($row['price'] ?? null) ? (float) $row['price'] : 0.0;
                $url = is_array($row) ? trim((string) ($row['source_url'] ?? '')) : '';
                // Garde: un prix trouve, avec sa page d'origine, et dont Claude repond au moins moyennement.
                if ($target === null || ($row['found'] ?? false) !== true || $price <= 0 || preg_match('#^https?://#i', $url) !== 1 || !in_array($row['confidence'] ?? '', ['high', 'medium'], true)) {
                    if ($progress !== null && $target !== null) {
                        $why = ($row['found'] ?? false) !== true || $price <= 0 ? 'non trouvé' : (preg_match('#^https?://#i', $url) !== 1 ? 'écarté : sans page d\'origine' : 'écarté : trop peu sûr');
                        $progress(sprintf('%-28s %-34s %s%s', mb_substr($storeName, 0, 28), mb_substr($target['entry']['name'], 0, 34), $why, is_string($row['note'] ?? null) && $row['note'] !== '' ? ' (' . mb_substr($row['note'], 0, 160) . ')' : ''));
                    }
                    continue;
                }
                unset($ids[(string) $row['id']]);
                foreach ($this->dayPrices->findWebFor($user, $store, $target['group'], $target['product']) as $older) {
                    $this->entityManager->remove($older);
                }
                $unit = in_array($row['price_unit'] ?? '', [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) ? (string) $row['price_unit'] : CourseProduct::UNIT_PIECE;
                // Un prix du web est un prix observe comme un autre: il entre dans le releve des prix, avec sa source.
                $day = (new CoursePriceObservation())
                    ->setUser($user)
                    ->setGroup($target['group'])
                    ->setProduct($target['product'])
                    ->setStore($store)
                    ->setSource(CoursePriceObservation::SOURCE_WEB)
                    ->setSourceLabel((string) ($row['label'] ?? ''))
                    ->setUnitPrice($price)
                    ->setUnit($unit)
                    ->setContent(is_numeric($row['content_quantity'] ?? null) ? (float) $row['content_quantity'] : null, is_string($row['content_unit'] ?? null) ? $row['content_unit'] : null)
                    ->setUnitCount(is_numeric($row['unit_count'] ?? null) ? (float) $row['unit_count'] : null)
                    ->setDiscounted(($row['discounted'] ?? false) === true)
                    ->setSourceUrl($url)
                    ->setConfidence((string) $row['confidence']);
                $this->entityManager->persist($day);
                ++$found;
                if ($progress !== null) {
                    $progress(sprintf('%-28s %-34s %8.2f € %s | %s | %s', mb_substr($storeName, 0, 28), mb_substr($target['entry']['name'], 0, 34), $price, $unit === CourseProduct::UNIT_PIECE ? trim((string) ($row['content_quantity'] ?? '') . ' ' . (string) ($row['content_unit'] ?? '')) : '/ ' . $unit, (string) $row['confidence'], mb_substr((string) ($row['label'] ?? ''), 0, 40)));
                }
            }
            $summary['found'] += $found;
            if ($found === 0 && $firstNote !== null) {
                $this->notes[] = $storeName . ' : ' . rtrim($firstNote, '.') . '.';
            }
            $this->entityManager->flush();
        }
        $this->catalog->reset();

        return $summary;
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        $nullable = static fn (array $type): array => ['anyOf' => [$type, ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['prices'],
            'properties' => [
                'prices' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'found', 'label', 'price', 'price_unit', 'content_quantity', 'content_unit', 'unit_count', 'discounted', 'source_url', 'confidence', 'note'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'found' => ['type' => 'boolean'],
                            'label' => $nullable(['type' => 'string', 'description' => 'Name of the article as the page shows it.']),
                            'price' => $nullable(['type' => 'number', 'description' => 'Price in euros of one sold piece, or per kg / per litre when price_unit says so.']),
                            'price_unit' => ['type' => 'string', 'enum' => ['piece', 'kg', 'l']],
                            'content_quantity' => $nullable(['type' => 'number']),
                            'content_unit' => $nullable(['type' => 'string', 'enum' => ['g', 'kg', 'ml', 'l']]),
                            'unit_count' => $nullable(['type' => 'number', 'description' => 'Number of counted things in one sold piece (eggs, nappies, rolls), when that is how the product is compared.']),
                            'discounted' => ['type' => 'boolean'],
                            'source_url' => $nullable(['type' => 'string']),
                            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                            'note' => $nullable(['type' => 'string', 'description' => 'One short sentence in French when something needs saying; null otherwise.']),
                        ],
                    ],
                ],
            ],
        ];
    }
}
