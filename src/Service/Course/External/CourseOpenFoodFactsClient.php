<?php

namespace App\Service\Course\External;

/**
 * Open Food Facts: fiche d'un produit par son code-barres (nom francais, nom allemand, contenance) et
 * recherche d'un code-barres par un nom. Lecture seule. Ce qui part: le code-barres, ou le nom saisi.
 */
final class CourseOpenFoodFactsClient
{
    private const PRODUCT = 'https://world.openfoodfacts.org/api/v2/product/%s.json';
    private const SEARCH = 'https://search.openfoodfacts.org/search';

    public function __construct(private readonly CourseHttp $http)
    {
    }

    /**
     * @return array{barcode:string, name:?string, nameFr:?string, nameDe:?string, brand:?string, quantity:?string}|null null quand le code-barres est inconnu
     */
    public function product(string $barcode): ?array
    {
        $data = $this->http->getJson('Open Food Facts', sprintf(self::PRODUCT, rawurlencode($barcode)), [
            'fields' => 'code,product_name,product_name_fr,product_name_de,generic_name_de,brands,quantity',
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
        ];
    }

    /**
     * Produits dont le nom contient ces mots, pour retrouver un code-barres.
     *
     * @return list<array{barcode:string, name:string, brand:?string, quantity:?string}>
     */
    public function search(string $terms, int $limit = 10): array
    {
        $terms = trim($terms);
        if (mb_strlen($terms) < 3) {
            return [];
        }
        $data = $this->http->getJson('Open Food Facts', self::SEARCH, [
            'q' => $terms,
            'page_size' => max(1, min(20, $limit)),
            'fields' => 'code,product_name,product_name_fr,brands,quantity',
        ]);

        $found = [];
        foreach (is_array($data['hits'] ?? null) ? $data['hits'] : [] as $product) {
            $code = is_array($product) ? preg_replace('/\D/', '', (string) ($product['code'] ?? '')) : '';
            $name = is_array($product) ? (self::text($product['product_name_fr'] ?? null) ?? self::text($product['product_name'] ?? null)) : null;
            if ($code === '' || $code === null || strlen($code) < 8 || $name === null) {
                continue;
            }
            $found[] = ['barcode' => $code, 'name' => $name, 'brand' => self::text($product['brands'] ?? null), 'quantity' => self::text($product['quantity'] ?? null)];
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
