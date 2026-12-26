<?php

namespace App\Service\Course\External;

/**
 * Open Food Facts: fiche d'un produit par son code-barres (nom francais, nom allemand, contenance) et recherche d'un
 * code-barres par un nom.
 *
 * Lecture seule. Ce qui part: le code-barres, ou le nom saisi.
 */
final class CourseOpenFoodFactsClient
{
    private const PRODUCT = 'https://world.openfoodfacts.org/api/v2/product/%s.json';
    private const SEARCH = 'https://search.openfoodfacts.org/search';

    public function __construct(private readonly CourseHttp $http)
    {
    }

    /**
     * @return array{barcode:string, name:?string, nameFr:?string, nameDe:?string, brand:?string, quantity:?string, image:?string}|null null quand le code-barres est inconnu
     */
    public function product(string $barcode): ?array
    {
        $data = $this->http->getJson('Open Food Facts', sprintf(self::PRODUCT, rawurlencode($barcode)), [
            'fields' => 'code,product_name,product_name_fr,product_name_de,generic_name_de,brands,quantity,image_front_small_url,image_front_url',
        ]);
        $product = is_array($data['product'] ?? null) ? $data['product'] : null;
        if ($product === null || (int) ($data['status'] ?? 1) === 0) {
            return null;
        }

        return [
            'barcode' => $barcode,
            'name' => self::text($product['product_name'] ?? null),
            'nameFr' => self::text($product['product_name_fr'] ?? null),
            'nameDe' => self::text($product['product_name_de'] ?? null) ?? self::text($product['generic_name_de'] ?? null),
            'brand' => self::text($product['brands'] ?? null),
            'quantity' => self::text($product['quantity'] ?? null),
            'image' => self::image($product['image_front_small_url'] ?? null) ?? self::image($product['image_front_url'] ?? null),
        ];
    }

    /** Adresse d'une photo, seulement si elle est bien servie par Open Food Facts en https. */
    private static function image(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https://(?:[a-z0-9-]+\.)*open(food|beauty|petfood|products)facts\.org/#', $url) === 1 && strlen($url) <= 500 ? $url : null;
    }

    /**
     * Produits qui portent ces mots, pour retrouver une fiche.
     *
     * La recherche ouverte n'accepte que les fiches qui portent tous les mots, et rend donc souvent une liste vide;
     * quand elle trouve peu, la liste est completee par les fiches qui en portent le plus (les mieux classees d'abord).
     *
     * @return list<array{barcode:string, name:string, brand:?string, quantity:?string}>
     */
    public function search(string $terms, int $limit = 10): array
    {
        $terms = trim(preg_replace('/\s+/u', ' ', $terms) ?? '');
        if (mb_strlen($terms) < 3) {
            return [];
        }
        $limit = max(1, min(20, $limit));
        $found = $this->query($terms, $limit);
        if (count($found) < min(3, $limit)) {
            // Les caracteres propres a la syntaxe de recherche sont retires: seuls les mots comptent.
            $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}-]+/u', $terms) ?: [], static fn (string $word): bool => mb_strlen($word) >= 3 && !in_array(mb_strtoupper($word), ['AND', 'OR', 'NOT'], true)));
            if (count($words) >= 2) {
                foreach ($this->query(implode(' OR ', $words), $limit) as $barcode => $product) {
                    $found[$barcode] ??= $product;
                }
            }
        }

        return array_slice(array_values($found), 0, $limit);
    }

    /**
     * @return array<string, array{barcode:string, name:string, brand:?string, quantity:?string}> par code-barres
     */
    private function query(string $query, int $limit): array
    {
        $data = $this->http->getJson('Open Food Facts', self::SEARCH, [
            'q' => $query,
            'page_size' => $limit,
            'fields' => 'code,product_name,product_name_fr,brands,quantity',
        ]);

        $found = [];
        foreach (is_array($data['hits'] ?? null) ? $data['hits'] : [] as $product) {
            $code = is_array($product) ? preg_replace('/\D/', '', (string) ($product['code'] ?? '')) : '';
            $name = is_array($product) ? (self::text($product['product_name_fr'] ?? null) ?? self::text($product['product_name'] ?? null)) : null;
            if ($code === '' || $code === null || strlen($code) < 8 || $name === null) {
                continue;
            }
            $found[$code] = ['barcode' => $code, 'name' => $name, 'brand' => self::text($product['brands'] ?? null), 'quantity' => self::text($product['quantity'] ?? null)];
        }

        return $found;
    }

    private static function text(mixed $value): ?string
    {
        // La recherche rend les marques en liste, la fiche produit en texte.
        if (is_array($value)) {
            // Chaque marque y porte un prefixe de langue ("xx:Ferrero").
            $value = implode(', ', array_map(static fn (string $item): string => preg_replace('/^[a-z]{2}:/', '', $item) ?? $item, array_filter($value, 'is_string')));
        }
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? mb_substr($value, 0, 160) : null;
    }
}
