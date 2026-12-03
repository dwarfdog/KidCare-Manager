<?php

namespace App\Service\Course\External;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseContentParser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Complements venus de l'exterieur pour un produit qui a un code-barres:
 *  - prix publics d'Open Prices, gardes en copie locale dans le releve des prix (App\Entity\CoursePriceObservation, source « public »): ceux releves
 *    dans les magasins de l'utilisateur relies a OpenStreetMap, et les derniers releves ailleurs en
 *    France et en Allemagne;
 *  - nom allemand et contenance d'Open Food Facts, pour completer une fiche qui ne les a pas.
 * Ces donnees viennent de contributeurs: elles sont toujours montrees a part des prix des tickets.
 */
final class CourseExternalPriceService
{
    public function __construct(
        private readonly CourseOpenPricesClient $openPrices,
        private readonly CourseOpenFoodFactsClient $openFoodFacts,
        private readonly CoursePriceObservationRepository $prices,
        private readonly CourseStoreRepository $stores,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Relit les prix publics du produit et met a jour la copie locale.
     *
     * @return array{stores: int, added: int, total: int} magasins relies interroges, prix nouveaux, prix connus apres coup
     *
     * @throws CourseExternalException
     */
    public function refreshPrices(User $user, CourseProduct $product): array
    {
        $barcode = $product->getBarcode();
        if ($barcode === null) {
            throw new CourseExternalException('Ce produit n\'a pas de code-barres : renseignez-le sur sa fiche pour chercher ses prix publics.');
        }

        $linked = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if ($store->getOsmRef() !== null) {
                $linked[$store->getOsmRef()] = $store;
            }
        }

        $added = 0;
        $found = $this->openPrices->prices($barcode, null, 30);
        foreach (array_keys($linked) as $osmRef) {
            $found = [...$found, ...$this->openPrices->prices($barcode, $osmRef, 10)];
        }
        foreach ($found as $price) {
            $store = $price['osmRef'] !== null ? ($linked[$price['osmRef']] ?? null) : null;
            // Hors de ses magasins, seuls les prix en euros de France et d'Allemagne sont gardes.
            if ($price['currency'] !== 'EUR' || ($store === null && !in_array($price['country'], ['FR', 'DE'], true))) {
                continue;
            }
            $existing = $this->prices->findOneByOrigin($user, CoursePriceObservation::ORIGIN_OPEN_PRICES, (string) $price['id']);
            if ($existing !== null) {
                $existing->setStore($store)->touch();
                continue;
            }
            // Un prix public est un prix observe comme un autre: il entre dans le releve des prix, avec sa source.
            $entity = (new CoursePriceObservation())
                ->setUser($user)
                ->setProduct($product)
                ->setStore($store)
                ->setSource(CoursePriceObservation::SOURCE_PUBLIC)
                ->setOrigin(CoursePriceObservation::ORIGIN_OPEN_PRICES, (string) $price['id'])
                ->setUnit(CourseProduct::UNIT_PIECE)
                ->setUnitPrice($price['price'])
                ->setCurrency($price['currency'])
                ->setDiscounted($price['discounted'])
                ->setObservedOn(\DateTime::createFromImmutable($price['date']))
                ->setPlaceName(trim(($price['place'] ?? '') . ($price['city'] !== null ? ', ' . $price['city'] : '') . ($price['country'] !== null ? ' (' . $price['country'] . ')' : '')) ?: null);
            $this->entityManager->persist($entity);
            ++$added;
        }
        $this->entityManager->flush();

        return ['stores' => count($linked), 'added' => $added, 'total' => count($this->prices->findPublicForProduct($user, $product))];
    }

    /**
     * Complete la fiche du produit avec Open Food Facts: nom allemand et contenance, seulement quand la
     * fiche ne les a pas (une valeur saisie n'est jamais ecrasee).
     *
     * @return array{found: bool, germanName: ?string, content: ?string, name: ?string}
     *
     * @throws CourseExternalException
     */
    public function enrich(CourseProduct $product): array
    {
        $barcode = $product->getBarcode();
        if ($barcode === null) {
            throw new CourseExternalException('Ce produit n\'a pas de code-barres : renseignez-le sur sa fiche.');
        }
        $data = $this->openFoodFacts->product($barcode);
        $product->setOffCheckedAt(new \DateTime());
        if ($data === null) {
            return ['found' => false, 'germanName' => null, 'content' => null, 'name' => null];
        }

        $germanName = null;
        if ($data['nameDe'] !== null && $product->getEncryptedGermanName() === null) {
            $product->setEncryptedGermanName($this->encryption->encrypt($data['nameDe']));
            $germanName = $data['nameDe'];
        }
        $content = null;
        if ($data['quantity'] !== null && $product->getPackageQuantity() === null && ($parsed = CourseContentParser::parse($data['quantity'])) !== null) {
            $product->setPackageQuantity($parsed['quantity'])->setContentUnit($parsed['unit']);
            $content = $data['quantity'];
        }

        return ['found' => true, 'germanName' => $germanName, 'content' => $content, 'name' => $data['nameFr'] ?? $data['name']];
    }

    /**
     * @return list<array{barcode:string, name:string, brand:?string, quantity:?string}>
     *
     * @throws CourseExternalException
     */
    public function searchBarcode(string $name): array
    {
        return $this->openFoodFacts->search($name, 12);
    }
}
