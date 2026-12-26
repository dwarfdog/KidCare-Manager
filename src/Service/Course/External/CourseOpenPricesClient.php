<?php

namespace App\Service\Course\External;

use App\Service\Course\CourseDates;

/**
 * Open Prices (Open Food Facts): prix releves par des contributeurs, par code-barres et par magasin (identifiant
 * OpenStreetMap).
 *
 * Lecture seule: rien n'est publie. Ce qui part: le code-barres, et l'identifiant OpenStreetMap du magasin quand la
 * recherche porte sur un magasin.
 */
final class CourseOpenPricesClient
{
    private const PRICES = 'https://prices.openfoodfacts.org/api/v1/prices';

    public function __construct(private readonly CourseHttp $http)
    {
    }

    /**
     * Derniers prix releves pour un code-barres, dans un magasin donne ou partout.
     *
     * @param string|null $osmRef magasin, sous la forme "node/123" (null: tous les lieux)
     * @return list<array{id:string, price:float, currency:string, date:\DateTimeImmutable, discounted:bool, osmRef:?string, place:?string, city:?string, country:?string}>
     */
    public function prices(string $barcode, ?string $osmRef = null, int $limit = 20): array
    {
        $query = ['product_code' => $barcode, 'order_by' => '-date', 'size' => max(1, min(50, $limit))];
        if ($osmRef !== null && preg_match('/^(node|way|relation)\/(\d+)$/', $osmRef, $m) === 1) {
            $query['location_osm_type'] = strtoupper($m[1]);
            $query['location_osm_id'] = $m[2];
        }
        $data = $this->http->getJson('Open Prices', self::PRICES, $query);

        $prices = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            if (!is_array($item) || !isset($item['id'], $item['price'], $item['date'])) {
                continue;
            }
            $date = CourseDates::purchase(CourseDates::day(substr((string) $item['date'], 0, 10)));
            if ($date === null || (float) $item['price'] <= 0) {
                continue;
            }
            $location = is_array($item['location'] ?? null) ? $item['location'] : [];
            $type = strtolower((string) ($location['osm_type'] ?? $item['location_osm_type'] ?? ''));
            $osmId = $location['osm_id'] ?? $item['location_osm_id'] ?? null;
            $prices[] = [
                'id' => (string) $item['id'],
                'price' => (float) $item['price'],
                'currency' => strtoupper((string) ($item['currency'] ?? 'EUR')),
                'date' => $date,
                'discounted' => (bool) ($item['price_is_discounted'] ?? false),
                'osmRef' => $type !== '' && $osmId !== null ? $type . '/' . $osmId : null,
                'place' => isset($location['osm_name']) ? (string) $location['osm_name'] : (isset($location['osm_display_name']) ? (string) $location['osm_display_name'] : null),
                'city' => isset($location['osm_address_city']) ? (string) $location['osm_address_city'] : null,
                'country' => isset($location['osm_address_country_code']) ? strtoupper((string) $location['osm_address_country_code']) : null,
            ];
        }

        return $prices;
    }
}
