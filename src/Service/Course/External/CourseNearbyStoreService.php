<?php

namespace App\Service\Course\External;

use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Magasins du secteur: recherche autour d'une commune dans OpenStreetMap, ajout d'un magasin trouve aux magasins de
 * l'utilisateur, ou rattachement a un magasin deja cree par un ticket.
 *
 * Les communes cherchees sont gardees dans les reglages pour relancer la recherche sans nouvelle saisie.
 */
final class CourseNearbyStoreService
{
    public function __construct(
        private readonly CourseOsmClient $osm,
        private readonly CourseStoreRepository $stores,
        private readonly CourseSettingsRepository $settings,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<array{label:string, lat:float, lon:float}>
     *
     * @throws CourseExternalException
     */
    public function findPlaces(string $query): array
    {
        return $this->osm->findPlaces($query);
    }

    /**
     * Magasins autour d'un point, avec pour chacun le magasin de l'utilisateur qui lui est deja relie.
     *
     * @param list<string> $kinds
     * @return list<array<string, mixed>>
     *
     * @throws CourseExternalException
     */
    public function search(User $user, float $lat, float $lon, int $radiusKm, array $kinds): array
    {
        return $this->withStores($user, $this->osm->shopsAround($lat, $lon, $radiusKm, $kinds));
    }

    /**
     * Ajoute a chaque magasin trouve le magasin de l'utilisateur qui lui est deja relie.
     *
     * @param list<array<string, mixed>> $shops
     * @return list<array<string, mixed>>
     */
    public function withStores(User $user, array $shops): array
    {
        $linked = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if ($store->getOsmRef() !== null) {
                $linked[$store->getOsmRef()] = $store;
            }
        }

        return array_map(static fn (array $shop): array => $shop + ['store' => $linked[$shop['osmRef']] ?? null], $shops);
    }

    /** Garde la commune dans les reglages (en tete, sans doublon, huit au plus). */
    public function rememberPlace(User $user, string $label, float $lat, float $lon): void
    {
        $settings = $this->settings->forUser($user);
        $short = trim(explode(',', $label)[0]);
        $places = array_values(array_filter($settings->getSearchPlaces(), static fn (array $place): bool => abs($place['lat'] - $lat) > 0.001 || abs($place['lon'] - $lon) > 0.001));
        array_unshift($places, ['label' => $short !== '' ? $short : $label, 'lat' => $lat, 'lon' => $lon]);
        $settings->setSearchPlaces(array_slice($places, 0, 8));
    }

    public function forgetPlace(User $user, float $lat, float $lon): void
    {
        $settings = $this->settings->forUser($user);
        $settings->setSearchPlaces(array_values(array_filter($settings->getSearchPlaces(), static fn (array $place): bool => abs($place['lat'] - $lat) > 0.0001 || abs($place['lon'] - $lon) > 0.0001)));
    }

    /**
     * Ajoute un magasin trouve aux magasins de l'utilisateur, comme magasin d'habitude.
     *
     * @param array{osmRef:string, name:string, brand:?string, lat:float, lon:float, address:?string, country:?string} $shop
     */
    public function add(User $user, array $shop): CourseStore
    {
        foreach ($this->stores->findActiveForUser($user) as $existing) {
            if ($existing->getOsmRef() === $shop['osmRef']) {
                return $existing;
            }
        }
        $name = trim($shop['name'] . ($shop['address'] !== null && preg_match('/\d{5}\s+(.+)$/u', $shop['address'], $m) === 1 ? ' ' . $m[1] : ''));
        $store = (new CourseStore())
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt($name) ?? '')
            ->setChain($shop['brand'])
            ->setEncryptedAddress($this->encryption->encrypt($shop['address']))
            ->setCountry($shop['country'] ?? 'FR')
            ->setOsmRef($shop['osmRef'])
            ->setPosition($shop['lat'], $shop['lon'])
            ->setUsual(true);
        $this->entityManager->persist($store);

        return $store;
    }

    /** Relie un magasin deja connu (cree par un ticket) a un magasin d'OpenStreetMap. */
    public function link(CourseStore $store, string $osmRef, float $lat, float $lon): void
    {
        $store->setOsmRef($osmRef)->setPosition($lat, $lon);
    }
}
