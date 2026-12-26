<?php

namespace App\Tests\Support;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseSubcategorySeeder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Un catalogue invente, de la taille d'un vrai: quelques types connus (avec leurs libelles de ticket, leur nom
 * allemand, leur code-barres) et assez d'autres articles pour remplir plusieurs pages.
 *
 * Partage par CourseCataloguePageTest et par la suite de bout en bout (tests/Fixtures/prepare_catalogue_e2e.php).
 */
final class CatalogueFixture
{
    /** @var array<string, CourseStore> */
    public array $stores = [];

    /** @var array<string, CourseProduct> */
    public array $articles = [];

    /** @var array<string, CourseProductGroup> */
    public array $types = [];

    /** @var array<string, list<array{0: string, 1: CourseProduct, 2: float}>> */
    private array $lines = [];

    public function __construct(private readonly EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, CourseCategorySeeder $categories, CourseSubcategorySeeder $subcategories, private readonly User $user, int $filler = 0)
    {
        // Les familles de Courses se rattachent a cette categorie de la Banque: sans elle, aucune n'est creee.
        $manager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE)->setDefault(true));
        $manager->flush();
        $categories->ensureForUser($user);
        $manager->flush();
        $subcategories->seed($user);
        $manager->flush();
        foreach (['Lidl' => 'Lidl Exempleville', 'Auchan' => 'Auchan Exempleville', 'Kaufland' => 'Kaufland Exempelstadt'] as $chain => $name) {
            $this->stores[$chain] = (new CourseStore())->setUser($user)->setEncryptedName($this->secret($name))->setChain($chain)->setCountry($chain === 'Kaufland' ? 'DE' : 'FR');
            $manager->persist($this->stores[$chain]);
        }
        $dairy = 'Crèmerie & Produits laitiers';
        $this->article('mimolette', 'Mimolette', 'kg', $dairy, 'Fromages', 'MIMOLETTE VIEILLE', 'Isigny', 'demi-vieille', 200, 'g', ['Lidl' => 3.20, 'Auchan' => 3.60]);
        $this->article('mimolette-rapee', 'Mimolette', 'kg', $dairy, 'Fromages', 'MIMO RAP 150', 'Président', 'râpée', 150, 'g', ['Auchan' => 2.10]);
        $this->article('emmental', 'Emmental', 'kg', $dairy, 'Fromages', 'EMMENTAL RAPE', 'Entremont', 'râpé', 250, 'g', ['Lidl' => 2.00]);
        $this->article('lait', 'Lait demi-écrémé', 'l', $dairy, 'Lait', 'LAIT 1/2 ECR 1L', 'Milbona', null, 1, 'l', ['Lidl' => 0.95])->setEncryptedGermanName($this->secret('Fettarme Vollmilch'));
        $this->article('creme', 'Crème fraîche', 'l', $dairy, 'Crème & Beurre', 'CREME FR EPAISSE', 'Elle & Vire', 'épaisse', 50, 'cl', ['Auchan' => 2.40]);
        $this->article('tartiner', 'Pâte à tartiner', 'kg', 'Épicerie sucrée', null, 'NUTELLA 400', 'Ferrero', null, 400, 'g', ['Kaufland' => 3.50])->setBarcode('3017620422003');
        $this->article('huile', "Huile d'olive", 'l', 'Épicerie salée', null, 'HUILE OLIV VE', 'Puget', 'vierge extra', 75, 'cl', ['Lidl' => 6.90]);
        $this->article('farine', 'Farine de blé', 'kg', 'Épicerie salée', null, 'FARINE T55', 'Francine', 'T55', null, null, ['Lidl' => 1.10]);
        // Rangees dans « Autres »: la page « Classer les produits ».
        $this->article('piles', null, null, 'Autres', null, 'PILES LR06 X8', null, null, null, null, ['Auchan' => 5.00]);
        $this->article('bougie', null, null, 'Autres', null, 'BOUGIE PARFUMEE', null, null, null, null, ['Lidl' => 2.50]);
        $this->article('divers', null, null, 'Autres', null, 'ARTICLE DIVERS', null, null, null, null, ['Lidl' => 1.50]);
        $families = [['Boissons', 'l', 75, 'cl'], ['Hygiène & Beauté', 'unit', null, null], ['Entretien & Maison', 'l', 1, 'l'], ['Épicerie salée', 'kg', 500, 'g']];
        for ($index = 1; $index <= $filler; ++$index) {
            [$family, $unit, $quantity, $content] = $families[$index % 4];
            // Deux articles par type; un sur sept sans contenu (« Articles à compléter »).
            $known = $index % 7 !== 0;
            $this->article('f' . $index, 'Essai ' . sprintf('%03d', intdiv($index + 7, 8) * 4 + $index % 4), $unit, $family, null, 'ESSAI ' . $index, 'Marque ' . $index, null, $known ? $quantity : null, $known ? $content : null, [['Lidl', 'Auchan', 'Kaufland'][$index % 3] => 1 + $index / 100]);
        }
        $day = 5;
        foreach ($this->lines as $store => $lines) {
            $this->receipt($store, new \DateTime('-' . $day . ' days'), $lines);
            $day += 3;
        }
        $manager->flush();
    }

    /**
     * Un type avec trois declinaisons d'un meme produit (dont une en promotion chez Lidl) et un article d'une autre
     * marque.
     *
     * @return array<string, CourseProduct>
     */
    public function addVariants(): array
    {
        $this->lines = [];
        $family = 'Épicerie sucrée';
        $this->article('gourde-pomme', 'Gourdes de fruits', 'kg', $family, null, 'PTD GOURDE POMME', "P'tit Déli", 'pomme', 120, 'g', ['Lidl' => 1.05]);
        $this->article('gourde-andros', 'Gourdes de fruits', 'kg', $family, null, 'ANDROS GOURDE', 'Andros', 'pomme', 400, 'g', ['Auchan' => 2.80]);
        $this->article('gourde-fraise', 'Gourdes de fruits', 'kg', $family, null, 'PTD GOURDE FRAISE', "P'tit Déli", 'fraise', 120, 'g', ['Lidl' => 1.20, 'Auchan' => 1.35]);
        $this->article('gourde-cassis', 'Gourdes de fruits', 'kg', $family, null, 'ZZ GOURDE CASSIS', "P'tit Déli", 'framboise-cassis', 120, 'g', ['Lidl' => 1.50]);
        foreach ($this->lines as $store => $lines) {
            $this->receipt($store, new \DateTime('-1 day'), $lines, ['PTD GOURDE FRAISE' => $store === 'Lidl' ? 0.45 : 0.0]);
        }
        $this->manager->flush();

        return $this->articles;
    }

    /** @param array<string, float> $prices enseigne => prix paye */
    private function article(string $key, ?string $type, ?string $unit, string $family, ?string $sub, string $label, ?string $brand, ?string $precision, ?float $quantity, ?string $content, array $prices): CourseProduct
    {
        $category = Readable::one($this->manager->getRepository(CourseCategory::class), 'name', $family, ['user' => $this->user]) ?? throw new \LogicException('Famille absente: ' . $family);
        if ($type !== null && !isset($this->types[$type])) {
            $this->types[$type] = (new CourseProductGroup())->setUser($this->user)->setEncryptedName($this->secret($type))->setCompare((string) $unit);
            $this->manager->persist($this->types[$type]);
        }
        // Un contenu donne en centilitres est garde en millilitres.
        [$quantity, $content] = $content === 'cl' ? [$quantity * 10, 'ml'] : [$quantity, $content];
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret($label))->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($type !== null ? $this->types[$type] : null)
            ->setSubcategory($sub !== null ? Readable::one($this->manager->getRepository(CourseSubcategory::class), 'name', $sub, ['user' => $this->user, 'category' => $category]) : null)
            ->setEncryptedBrand($brand !== null ? $this->secret($brand) : null)->setEncryptedPrecision($precision !== null ? $this->secret($precision) : null)
            ->setPackageQuantity($quantity)->setContentUnit($content);
        $this->manager->persist($product);
        foreach ($prices as $store => $price) {
            $this->lines[$store][] = [$label, $product, $price];
        }

        return $this->articles[$key] = $product;
    }

    /**
     * @param list<array{0: string, 1: CourseProduct, 2: float}> $lines
     * @param array<string, float>                               $discounts remise par libelle
     */
    private function receipt(string $store, \DateTime $date, array $lines, array $discounts = []): void
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->stores[$store])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate($date)->setTotalAmount(array_sum(array_column($lines, 2)) - array_sum($discounts));
        foreach ($lines as [$label, $product, $price]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret($label))->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setDiscountAmount($discounts[$label] ?? 0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->manager->persist($receipt);
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }
}
