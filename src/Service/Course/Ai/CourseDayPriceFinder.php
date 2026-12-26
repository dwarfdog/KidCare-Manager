<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseSettings;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseDayPriceResult;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prix du jour des produits d'une liste de courses, cherches a la demande par Claude sur le web (site, drive ou
 * catalogue de l'enseigne), une demande par magasin choisi.
 *
 * Une enseigne n'est interrogee que sur les lignes dont un article a deja un prix connu (ticket, prix vu en rayon,
 * offre saisie) dans un de ses magasins. Un magasin sans aucune de ces lignes n'est pas interroge.
 *
 * Aucun prix trouve ne compte sans validation: les prix sont ecrits « en attente » (CourseDayPriceResult), et
 * l'utilisateur les accepte ou les refuse. Les releves publics (Open Prices) ne sont pas demandes ici: ils entrent
 * directement dans le releve des prix, donc dans la liste, sans attendre de reponse.
 *
 * Ce qui part chez Anthropic, par ligne: le type de produit, l'unite de comparaison, l'article choisi ou la marque voulue;
 * pour trois de ses articles au plus, la marque, la precision, le contenu, le code-barres et si un prix est deja connu
 * dans ce magasin; et, pour toute la demande, l'enseigne, le pays et la commune du magasin, et la date du jour.
 */
final class CourseDayPriceFinder
{
    public const MAX_STORES = 6;

    private const SYSTEM = <<<'TEXT'
        You look up today's shelf prices for a French family's shopping list, in one specific shop. Your results are shown next to the prices from the family's own receipts, labelled with their source and date, and they decide in which shop each product gets bought: a wrong price does more harm than no price.

        For the shop named in the request, find for each product of the list the current price of the article this shop sells for it.
        - Search the chain's own website first (online shop, drive or click-and-collect for that town, weekly leaflet), in the language of the shop's country; then well-known price pages that quote this chain by name. A price from another chain is useless here.
        - A search result rarely shows the price itself: open the product or shop page it points to with web_fetch and read the price there.
        - known_articles are what the family has already bought. When the price you report is for exactly one of them (same brand, same variety, same content), put its article id in "article"; otherwise leave article null.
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

    public function __construct(
        private readonly CourseProductAiClientInterface $client,
        private readonly CourseCatalog $catalog,
        private readonly CourseStoreRepository $stores,
        private readonly CourseDayPriceResult $results,
        private readonly Connection $connection,
        private readonly CourseSettingsRepository $settings,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseAiBudget $budget,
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
     * Ce que la recherche demanderait, sans rien lancer: les magasins d'habitude qui ont au moins une ligne a demander
     * (le plus de lignes d'abord), leurs lignes et le cout maximal de leur demande (la somme reservee sur le budget).
     *
     * @return array{shops: list<array{id: string, name: string, chain: string, lines: list<string>, max: float}>, lines: list<array{id: string, name: string}>, free: list<string>, limit: ?float, remaining: float, most: int}
     */
    public function offers(User $user, CourseShoppingList $list): array
    {
        $model = $this->settings->forUser($user)->getProductAiModel();
        $wanted = $this->wanted($user, $list);
        $shops = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $lines = $store->isUsual() ? $this->linesFor($user, $store, $wanted) : [];
            if ($lines === []) {
                continue;
            }
            $name = (string) $this->encryption->decrypt($store->getEncryptedName());
            $shops[] = [
                'id' => $store->getPublicId(),
                'name' => $name,
                'chain' => CourseChains::fold(CourseChains::of($store, $name)),
                'lines' => array_map(static fn (array $row): string => $row['item']->getPublicId(), $lines),
                'max' => $this->request($store, $lines, $model)['estimate'],
            ];
        }
        usort($shops, static fn (array $a, array $b): int => count($b['lines']) <=> count($a['lines']) ?: \App\Service\Course\CourseOrder::compare($a['name'], $b['name']));
        $free = [];
        foreach ($list->getItems() as $item) {
            if (!$item->isChecked() && $item->getGroup() === null && $item->getProduct() === null && $item->getEncryptedLabel() !== null) {
                $free[] = (string) $this->encryption->decrypt($item->getEncryptedLabel());
            }
        }
        $budget = $this->budget->status($user);

        return [
            'shops' => $shops,
            'lines' => array_map(static fn (array $row): array => ['id' => $row['item']->getPublicId(), 'name' => $row['entry']['name']], $wanted),
            'free' => $free,
            'limit' => $budget['limit'],
            'remaining' => $budget['remaining'],
            'most' => self::MAX_STORES,
        ];
    }

    /**
     * @param list<string> $storePublicIds magasins ou chercher
     * @param callable(string): void|null $progress
     *
     * @return array{items: int, asked: int, stores: int, found: int, calls: int, webSearches: int, cost: float} items: lignes demandees; asked: recherches (une ligne dans un magasin)
     */
    public function refresh(User $user, CourseShoppingList $list, array $storePublicIds, ?string $model = null, ?callable $progress = null): array
    {
        $this->errors = [];
        $summary = ['items' => 0, 'asked' => 0, 'stores' => 0, 'found' => 0, 'calls' => 0, 'webSearches' => 0, 'cost' => 0.0];
        $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
        $wanted = $this->wanted($user, $list);
        $stores = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if (in_array($store->getPublicId(), $storePublicIds, true) && count($stores) < self::MAX_STORES && ($lines = $this->linesFor($user, $store, $wanted)) !== []) {
                $stores[] = ['store' => $store, 'lines' => $lines];
            }
        }
        if ($stores === []) {
            $this->errors[] = 'Aucun article de la liste n\'est déjà connu dans les enseignes choisies : rien n\'a été demandé.';

            return $summary;
        }
        $summary['items'] = count(array_unique(array_merge(...array_map(static fn (array $one): array => array_map(static fn (array $row): string => $row['item']->getPublicId(), $one['lines']), $stores))));
        $search = $this->results->open($user, $list);

        foreach ($stores as ['store' => $store, 'lines' => $lines]) {
            $storeName = (string) $this->encryption->decrypt($store->getEncryptedName());
            ['ids' => $ids, 'instruction' => $instruction, 'searches' => $searches, 'fetches' => $fetches, 'estimate' => $estimate] = $this->request($store, $lines, $model);
            // Le cout maximal de la recherche dans ce magasin est reserve sur le budget du compte.
            try {
                $usage = $this->budget->reserve($user, $model, CourseAiUsage::PURPOSE_PRICES, CourseAiUsage::TRIGGER_MANUAL, $estimate, count($lines));
            } catch (CourseAiBudgetException $exception) {
                $this->errors[] = $exception->getMessage();
                break;
            }
            ++$summary['calls'];
            try {
                $response = $this->client->ask($model, self::SYSTEM, $instruction, 'record_prices', 'Record the result: one entry per product of the request, found or not. Call it exactly once, when your searches are finished; nothing is saved otherwise.', self::schema(), $searches, AnthropicProductClient::MAX_TOKENS, $fetches, $estimate);
            } catch (CourseAiException $exception) {
                $this->errors[] = $storeName . ' : ' . $exception->getMessage();
                $this->budget->settleFailure($usage, $exception);
                $summary['cost'] = round($summary['cost'] + $usage->getEstimatedCost(), 4);
                $this->entityManager->flush();
                continue;
            }
            $rows = is_array($response['result']['prices'] ?? null) ? $response['result']['prices'] : null;
            // Consommation, cout reel et issue de la demande: regles en un seul endroit (CourseAiBudget).
            $cost = $this->budget->settleResponse($usage, $response, $rows !== null);
            $summary['webSearches'] += $response['webSearches'];
            $summary['cost'] = round($summary['cost'] + $cost, 4);
            if ($rows === null) {
                $this->errors[] = $storeName . ' : ' . ($response['stopReason'] === 'refusal' ? 'Claude a décliné la recherche.' : ($response['stopReason'] === 'budget' ? 'recherche arrêtée, elle allait dépasser la somme réservée sur votre budget.' : 'Claude n\'a pas rendu de résultat.'));
                $this->entityManager->flush();
                continue;
            }
            ++$summary['stores'];
            $summary['asked'] += count($lines);

            foreach ($rows as $row) {
                $target = is_array($row) ? ($ids[(string) ($row['id'] ?? '')] ?? null) : null;
                if ($target === null) {
                    continue;
                }
                unset($ids[(string) $row['id']]);
                $note = is_string($row['note'] ?? null) ? trim($row['note']) : '';
                $price = is_numeric($row['price'] ?? null) ? (float) $row['price'] : 0.0;
                $url = trim((string) ($row['source_url'] ?? ''));
                // Seul est garde un prix trouve, avec sa page d'origine et une confiance au moins moyenne.
                $why = match (true) {
                    ($row['found'] ?? false) !== true || $price <= 0 => '',
                    preg_match('#^https?://#i', $url) !== 1 || mb_strlen($url) > 500 => 'Prix écarté : sans page d\'origine.',
                    !in_array($row['confidence'] ?? '', ['high', 'medium'], true) => 'Prix écarté : trop peu sûr.',
                    default => null,
                };
                if ($why !== null) {
                    $this->results->missed($user, $search, $store, $target['group'], $target['product'], trim($why . ' ' . $note));
                    if ($progress !== null) {
                        $progress(sprintf('%-28s %-34s %s', mb_substr($storeName, 0, 28), mb_substr($target['entry']['name'], 0, 34), trim(($why !== '' ? $why : 'non trouvé') . ($note !== '' ? ' (' . mb_substr($note, 0, 160) . ')' : ''))));
                    }
                    continue;
                }
                $unit = in_array($row['price_unit'] ?? '', [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) ? (string) $row['price_unit'] : CourseProduct::UNIT_PIECE;
                // Le prix d'un article deja connu remplace le sien ce jour-la; sinon il vaut pour le type de produit.
                $article = $target['articles'][(string) ($row['article'] ?? '')] ?? $target['product'];
                $this->results->found($search, (new CoursePriceObservation())
                    ->setUser($user)
                    ->setGroup($target['group'])
                    ->setProduct($article)
                    ->setStore($store)
                    ->setSourceLabel((string) ($row['label'] ?? ''))
                    ->setUnitPrice($price)
                    ->setUnit($unit)
                    ->setContent(is_numeric($row['content_quantity'] ?? null) ? (float) $row['content_quantity'] : null, is_string($row['content_unit'] ?? null) ? $row['content_unit'] : null)
                    ->setUnitCount(is_numeric($row['unit_count'] ?? null) ? (float) $row['unit_count'] : null)
                    ->setDiscounted(($row['discounted'] ?? false) === true)
                    ->setSourceUrl($url)
                    ->setConfidence((string) $row['confidence']), $note);
                ++$summary['found'];
                if ($progress !== null) {
                    $progress(sprintf('%-28s %-34s %8.2f € %s | %s | %s', mb_substr($storeName, 0, 28), mb_substr($target['entry']['name'], 0, 34), $price, $unit === CourseProduct::UNIT_PIECE ? trim((string) ($row['content_quantity'] ?? '') . ' ' . (string) ($row['content_unit'] ?? '')) : '/ ' . $unit, (string) $row['confidence'], mb_substr((string) ($row['label'] ?? ''), 0, 40)));
                }
            }
            // Lignes demandees dont la reponse ne parle pas.
            foreach ($ids as $target) {
                $this->results->missed($user, $search, $store, $target['group'], $target['product'], '');
            }
            $this->entityManager->flush();
        }
        $this->catalog->reset();

        return $summary;
    }

    /**
     * Les lignes de la liste qui peuvent etre cherchees: celles du catalogue, pas encore prises. « products »: les
     * articles admis par la ligne (celui qu'elle nomme, ceux de sa marque, ou tous ceux de son type de produit). Une ligne
     * dont le nom ou la marque porte quelque chose de personnel (CourseReceiptRedactor), ou dont le nom est celui d'une
     * ligne retenue (CourseWithheldLines), n'y figure pas.
     *
     * @return list<array<string, mixed>>
     */
    private function wanted(User $user, CourseShoppingList $list): array
    {
        $wanted = [];
        $withheld = $this->withheld->labels($user);
        foreach ($list->getItems() as $item) {
            if ($item->isChecked()) {
                continue;
            }
            $group = $item->getGroup();
            $product = $item->getProduct();
            $entry = $group !== null ? $this->catalog->entry($user, 'g' . $group->getPublicId()) : ($product !== null ? $this->catalog->entry($user, $this->catalog->keyOf($product)) : null);
            if ($entry === null || isset($withheld[CourseChains::fold((string) $entry['name'])]) || $this->redactor->hidesLabel($entry['name']) || ($product === null && $item->getEncryptedBrand() !== null && $this->redactor->hidesLabel((string) $this->encryption->decrypt($item->getEncryptedBrand())))) {
                continue;
            }
            $brand = $product === null && $item->getEncryptedBrand() !== null ? CourseChains::fold((string) $this->encryption->decrypt($item->getEncryptedBrand())) : null;
            $products = [];
            foreach ($entry['articles'] as $article) {
                if ($product !== null ? $article['product'] === $product : ($brand === null || CourseChains::fold((string) $article['brand']) === $brand)) {
                    $products[(int) $article['product']->getId()] = $article;
                }
            }
            $wanted[] = ['item' => $item, 'entry' => $entry, 'group' => $entry['group'], 'product' => $product, 'products' => $products];
        }

        return $wanted;
    }

    /**
     * Les lignes a demander a un magasin: celles dont un article a deja un prix (ticket, rayon, offre), meme ancien,
     * dans un magasin quelconque de son enseigne, archive ou non.
     *
     * @param list<array<string, mixed>> $wanted
     *
     * @return list<array<string, mixed>>
     */
    private function linesFor(User $user, CourseStore $store, array $wanted): array
    {
        $seen = $this->seenByChain($user)[$this->chainKey($store)] ?? [];

        return array_values(array_filter($wanted, static fn (array $row): bool => array_intersect_key($row['products'], $seen) !== []));
    }

    /** @return array<string, array<int, true>> articles deja vus, par enseigne */
    private function seenByChain(User $user): array
    {
        $chains = [];
        foreach ($this->stores->findBy(['user' => $user]) as $store) {
            $chains[(int) $store->getId()] = $this->chainKey($store);
        }
        $seen = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT product_id, store_id FROM course_price_observation WHERE user_id = ? AND source IN (?) AND product_id IS NOT NULL AND store_id IS NOT NULL',
            [(int) $user->getId(), [CoursePriceObservation::SOURCE_TICKET, CoursePriceObservation::SOURCE_SHELF, CoursePriceObservation::SOURCE_OFFER]],
            [ParameterType::INTEGER, ArrayParameterType::STRING]
        );
        foreach ($rows as $row) {
            if (isset($chains[(int) $row['store_id']])) {
                $seen[$chains[(int) $row['store_id']]][(int) $row['product_id']] = true;
            }
        }

        return $seen;
    }

    private function chainKey(CourseStore $store): string
    {
        return CourseChains::fold(CourseChains::of($store, (string) $this->encryption->decrypt($store->getEncryptedName())));
    }

    /**
     * La demande d'un magasin: son texte, ses limites et son cout maximal. La meme pour l'annonce (offers()) et pour
     * l'envoi.
     *
     * @param list<array<string, mixed>> $lines
     *
     * @return array{ids: array<string, array<string, mixed>>, instruction: string, searches: int, fetches: int, estimate: float}
     */
    private function request(CourseStore $store, array $lines, string $model): array
    {
        $storeName = (string) $this->encryption->decrypt($store->getEncryptedName());
        $clean = fn (?string $text): ?string => $text !== null && !$this->redactor->hidesLabel($text) ? $text : null;
        // L'enseigne, jamais le nom du magasin: un magasin sans enseigne renseignee est dit « unknown ».
        $chain = trim((string) $store->getChain()) !== '' ? $clean(trim((string) $store->getChain())) : null;
        $ids = [];
        $payload = [];
        foreach ($lines as $index => $row) {
            $id = 'i' . ($index + 1);
            $known = [];
            $articles = [];
            // Trois articles au plus, ceux deja achetes dans ce magasin d'abord.
            $sorted = array_values($row['products']);
            usort($sorted, static fn (array $a, array $b): int => isset($b['prices'][(int) $store->getId()]) <=> isset($a['prices'][(int) $store->getId()]));
            foreach (array_slice($sorted, 0, 3) as $rank => $article) {
                $articles['a' . ($rank + 1)] = $article['product'];
                $known[] = array_filter([
                    'article' => 'a' . ($rank + 1),
                    'brand' => $clean($article['brand']),
                    'variety' => $clean($article['precision']),
                    'content' => $article['contentText'] !== '' ? $article['contentText'] : null,
                    'barcode' => $article['product']->getBarcode(),
                    'bought_here' => isset($article['prices'][(int) $store->getId()]) ? true : null,
                ], static fn (mixed $value): bool => $value !== null && $value !== '');
            }
            $ids[$id] = $row + ['articles' => $articles];
            $payload[] = array_filter([
                'id' => $id,
                'usual_name' => $row['entry']['name'],
                'compared_per' => $row['entry']['unitLabel'],
                'must_be' => $row['product'] !== null ? 'the article below' : ($row['item']->getEncryptedBrand() !== null ? 'brand ' . $this->encryption->decrypt($row['item']->getEncryptedBrand()) : null),
                'known_articles' => $known,
            ], static fn (mixed $value): bool => $value !== null && $value !== []);
        }
        $instruction = 'Shop: ' . json_encode(array_filter([
            'chain' => $chain ?? 'unknown',
            'town' => $clean(CourseChains::commune($storeName, $store->getChain()) ?: null),
            'country' => $store->getCountry(),
        ]), JSON_UNESCAPED_UNICODE)
            . "\nDate: " . (new \DateTimeImmutable())->format('Y-m-d')
            . "\n\nProducts:\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        [$searches, $fetches] = [min(30, 2 * count($payload) + 2), min(20, 2 * count($payload))];

        return [
            'ids' => $ids,
            'instruction' => $instruction,
            'searches' => $searches,
            'fetches' => $fetches,
            'estimate' => CourseAiPricing::ceiling($model, CourseAiPricing::tokens(self::SYSTEM . json_encode(self::schema()) . $instruction), AnthropicProductClient::MAX_TOKENS, $searches, $fetches),
        ];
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
                        'required' => ['id', 'found', 'article', 'label', 'price', 'price_unit', 'content_quantity', 'content_unit', 'unit_count', 'discounted', 'source_url', 'confidence', 'note'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'found' => ['type' => 'boolean'],
                            'article' => $nullable(['type' => 'string', 'description' => 'Id of the known article this price is for (a1, a2...), or null.']),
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
