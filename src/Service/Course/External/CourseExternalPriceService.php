<?php

namespace App\Service\Course\External;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseReceiptRedactor;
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
        private readonly CourseReceiptRedactor $redactor,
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
            throw new CourseExternalException('Cet article n\'a pas de code-barres : renseignez-le sur sa fiche pour chercher ses prix publics.');
        }

        $linked = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            if ($store->getOsmRef() !== null) {
                $linked[$store->getOsmRef()] = $store;
            }
        }

        $added = 0;
        // Le meme prix peut revenir de la recherche generale et de celle d'un magasin: un seul par numero.
        $found = array_column($this->openPrices->prices($barcode, null, 30), null, 'id');
        foreach (array_keys($linked) as $osmRef) {
            $found += array_column($this->openPrices->prices($barcode, $osmRef, 10), null, 'id');
        }
        foreach ($found as $price) {
            $store = $price['osmRef'] !== null ? ($linked[$price['osmRef']] ?? null) : null;
            // Hors de ses magasins, seuls les prix en euros de France et d'Allemagne sont gardes.
            if ($price['currency'] !== 'EUR' || ($store === null && !in_array($price['country'], ['FR', 'DE'], true))) {
                continue;
            }
            $existing = $this->prices->findOneByOrigin($user, CoursePriceObservation::ORIGIN_OPEN_PRICES, (string) $price['id']);
            if ($existing !== null) {
                // Le code-barres a pu changer de fiche depuis: ses prix publics le suivent.
                $existing->setProduct($product)->setStore($store)->touch();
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
     * Complete la fiche du produit avec Open Food Facts: le nom allemand est pose quand la fiche n'en a pas; le contenu
     * est seulement rendu, pour etre montre a cote des champs avec « Reprendre ».
     *
     * Les textes d'Open Food Facts sont libres (« 6 bouteilles de 1,5 L » se lirait 1,5 l): la lecture doit etre
     * confirmee a l'ecran.
     *
     * @return array{found: bool, germanName: ?string, content: array{quantity: float, unit: string}|null, count: ?float, written: ?string, name: ?string} written: le contenu tel qu'il est ecrit la-bas
     *
     * @throws CourseExternalException
     */
    public function enrich(CourseProduct $product): array
    {
        $barcode = $product->getBarcode();
        if ($barcode === null) {
            throw new CourseExternalException('Cet article n\'a pas de code-barres : renseignez-le sur sa fiche.');
        }
        $data = $this->openFoodFacts->product($barcode);
        $product->setOffCheckedAt(new \DateTime());
        if ($data === null) {
            return ['found' => false, 'germanName' => null, 'content' => null, 'count' => null, 'written' => null, 'name' => null];
        }

        $germanName = null;
        if ($data['nameDe'] !== null && $product->getEncryptedGermanName() === null) {
            $product->setEncryptedGermanName($this->encryption->encrypt($data['nameDe']));
            $germanName = $data['nameDe'];
        }
        $written = $data['quantity'] !== null && trim($data['quantity']) !== '' && $product->getPackageQuantity() === null ? trim($data['quantity']) : null;
        $parsed = $written !== null ? CourseContentParser::parseRecord($written) : null;
        $pieces = $parsed !== null && $parsed['unit'] === CourseProduct::UNIT_PIECE;

        return ['found' => true, 'germanName' => $germanName, 'content' => $pieces ? null : $parsed, 'count' => $pieces && $product->getUnitCount() === null ? $parsed['quantity'] : null, 'written' => $written, 'name' => $data['nameFr'] ?? $data['name']];
    }

    /**
     * @return list<array{barcode:string, name:string, brand:?string, quantity:?string}>
     *
     * @throws CourseExternalException
     */
    public function searchBarcode(string $name): array
    {
        if ($this->redactor->hidesLabel($name)) {
            throw new CourseExternalException('Rien n\'a été envoyé à Open Food Facts : ces mots portent un nom de personne ou un numéro personnel. Cherchez avec le nom de l\'article seulement.');
        }

        return $this->openFoodFacts->search($name, 12);
    }
}
