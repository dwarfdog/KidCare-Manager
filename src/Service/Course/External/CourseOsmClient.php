<?php

namespace App\Service\Course\External;

/**
 * OpenStreetMap: retrouver une commune (service Nominatim) et les magasins autour d'un point
 * (service Overpass). Ce qui part: le nom de commune saisi, puis les coordonnees de cette commune et
 * un rayon. Rien d'autre.
 */
final class CourseOsmClient
{
    private const NOMINATIM = 'https://nominatim.openstreetmap.org/search';
    private const OVERPASS = 'https://overpass-api.de/api/interpreter';

    /** Familles de magasins proposees, et les valeurs de l'attribut "shop" d'OpenStreetMap qu'elles couvrent. */
    public const KINDS = [
        'food' => ['label' => 'Supermarchés et alimentation', 'shops' => ['supermarket', 'convenience', 'greengrocer', 'butcher', 'bakery', 'frozen_food', 'wholesale']],
        'chemist' => ['label' => 'Drogueries et parfumeries', 'shops' => ['chemist', 'cosmetics']],
        'variety' => ['label' => 'Bazars et discount', 'shops' => ['variety_store', 'department_store', 'general']],
        'clothes' => ['label' => 'Vêtements et chaussures', 'shops' => ['clothes', 'shoes']],
        'home' => ['label' => 'Maison, bricolage, jardin', 'shops' => ['doityourself', 'hardware', 'garden_centre', 'houseware', 'furniture']],
    ];

    public function __construct(private readonly CourseHttp $http)
    {
    }

    /**
     * Communes qui portent ce nom, en France et dans les pays voisins.
     *
     * @return list<array{label:string, lat:float, lon:float}>
     */
    public function findPlaces(string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        $rows = $this->http->getJson('OpenStreetMap', self::NOMINATIM, [
            'q' => $query,
            'format' => 'jsonv2',
            'limit' => 6,
            'addressdetails' => 0,
            'accept-language' => 'fr',
            'countrycodes' => 'fr,de,be,lu,ch,es,it',
            'featureType' => 'settlement',
        ]);

        // La meme commune revient souvent deux fois (son centre et son contour): une seule ligne par nom.
        $places = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['lat'], $row['lon'], $row['display_name'])) {
                $places[(string) $row['display_name']] ??= ['label' => (string) $row['display_name'], 'lat' => round((float) $row['lat'], 5), 'lon' => round((float) $row['lon'], 5)];
            }
        }

        return array_values($places);
    }

    /**
     * Magasins dans un rayon autour d'un point, les plus proches d'abord.
     *
     * @param list<string> $kinds familles voulues (cles de KINDS)
     * @return list<array{osmRef:string, name:string, brand:?string, kind:string, lat:float, lon:float, address:?string, city:?string, country:?string, distanceKm:float}>
     */
    public function shopsAround(float $lat, float $lon, int $radiusKm, array $kinds): array
    {
        $shops = [];
        foreach ($kinds as $kind) {
            foreach (self::KINDS[$kind]['shops'] ?? [] as $shop) {
                $shops[$shop] = $kind;
            }
        }
        if ($shops === []) {
            return [];
        }
        $radius = max(1, min(50, $radiusKm)) * 1000;
        $query = sprintf(
            '[out:json][timeout:25];nwr["shop"~"^(%s)$"]["name"](around:%d,%F,%F);out center tags 300;',
            implode('|', array_keys($shops)),
            $radius,
            $lat,
            $lon,
        );
        // Le service public des magasins est souvent charge: delai long, et un second essai apres une
        // courte attente quand il se dit sature.
        try {
            $data = $this->http->postFormJson('OpenStreetMap', self::OVERPASS, ['data' => $query], 60);
        } catch (CourseExternalException $exception) {
            if (!in_array($exception->getCode(), [429, 502, 503, 504], true)) {
                throw $exception;
            }
            sleep(4);
            $data = $this->http->postFormJson('OpenStreetMap', self::OVERPASS, ['data' => $query], 60);
        }

        $found = [];
        foreach (is_array($data['elements'] ?? null) ? $data['elements'] : [] as $element) {
            if (!is_array($element) || !isset($element['type'], $element['id'])) {
                continue;
            }
            $tags = is_array($element['tags'] ?? null) ? $element['tags'] : [];
            $shopLat = (float) ($element['lat'] ?? $element['center']['lat'] ?? 0);
            $shopLon = (float) ($element['lon'] ?? $element['center']['lon'] ?? 0);
            $name = trim((string) ($tags['name'] ?? ''));
            if ($name === '' || ($shopLat === 0.0 && $shopLon === 0.0)) {
                continue;
            }
            $street = trim(((string) ($tags['addr:housenumber'] ?? '')) . ' ' . ((string) ($tags['addr:street'] ?? '')));
            $city = trim((string) ($tags['addr:city'] ?? ''));
            $found[] = [
                'osmRef' => $element['type'] . '/' . $element['id'],
                'name' => $name,
                'brand' => isset($tags['brand']) ? (string) $tags['brand'] : null,
                'kind' => $shops[(string) ($tags['shop'] ?? '')] ?? 'food',
                'lat' => round($shopLat, 6),
                'lon' => round($shopLon, 6),
                'address' => trim($street . ($street !== '' && $city !== '' ? ', ' : '') . trim(((string) ($tags['addr:postcode'] ?? '')) . ' ' . $city)) ?: null,
                'city' => $city !== '' ? $city : null,
                'country' => isset($tags['addr:country']) ? strtoupper((string) $tags['addr:country']) : null,
                'distanceKm' => round(self::distanceKm($lat, $lon, $shopLat, $shopLon), 1),
            ];
        }
        usort($found, static fn (array $a, array $b): int => $a['distanceKm'] <=> $b['distanceKm']);

        return $found;
    }

    public static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
