<?php

namespace App\Tests\Support;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Une liste de courses inventee, qui reunit tous les cas de prix: article choisi ou le moins cher, vendu au poids,
 * contenu inconnu, promotion en cours ou passee, prix ancien, prix d'un seul magasin, texte libre.
 *
 * Partagee par CourseShopListPricesTest et par la suite de bout en bout (tests/Fixtures/prepare_shop_e2e.php).
 */
final class ShopListFixture
{
    /** @var array<string, CourseStore> */
    public array $stores = [];

    /** @var array<string, CourseProduct> */
    public array $articles = [];

    public CourseShoppingList $list;

    public function __construct(private readonly EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, CourseCategorySeeder $seeder, private readonly User $user)
    {
        // Les familles de Courses se rattachent a cette categorie de la Banque: sans elle, aucune n'est creee.
        $manager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE)->setDefault(true));
        $manager->flush();
        $seeder->ensureForUser($user);
        $manager->flush();
        $grocery = $this->category('Épicerie salée');
        $dairy = $this->category('Crèmerie & Produits laitiers');
        $fresh = $this->category('Fruits & Légumes');
        foreach (['Lidl' => 'Lidl Exempleville', 'Auchan' => 'Auchan Exempleville'] as $chain => $name) {
            $this->stores[$chain] = (new CourseStore())->setUser($user)->setEncryptedName($this->secret($name))->setChain($chain)->setCountry('FR');
            $manager->persist($this->stores[$chain]);
        }

        $pasta = $this->group('Coquillettes', 'kg');
        $eggs = $this->group('Œufs', 'unit', 'œuf');
        $milk = $this->group('Lait demi-écrémé', 'l');
        $pate = $this->group('Pâté de campagne', 'kg');
        $flour = $this->group('Farine', 'kg');
        $coffee = $this->group('Café moulu', 'kg');
        $butter = $this->group('Beurre doux', 'kg');
        $apples = $this->group('Pommes', 'kg');
        $this->articles = [
            'combino' => $this->product('COQUILLETTES 500G', $grocery, $pasta, 'Combino', 500, 'g'),
            'panzani' => $this->product('PANZANI COQUIL.', $grocery, $pasta, 'Panzani', 1, 'kg'),
            'eggs6' => $this->product('OEUFS SOL', $dairy, $eggs, 'Ferme Test')->setUnitCount(6),
            'milk' => $this->product('LAIT DEMI ECREME', $dairy, $milk, 'Milbona', 1, 'l'),
            'pate' => $this->product('PATE CAMPAGNE', $grocery, $pate, 'Maison Test'),
            'flour' => $this->product('FARINE T55', $grocery, $flour, 'Belbake', 1, 'kg'),
            'coffee' => $this->product('CAFE MOULU', $grocery, $coffee, 'Torref', 250, 'g'),
            'butter' => $this->product('BEURRE DOUX', $dairy, $butter, 'Présage', 250, 'g'),
            'apples' => $this->product('POMMES VRAC', $fresh, $apples)->setDefaultUnit(CourseProduct::UNIT_KG),
        ];
        // Consignes saisies a la main: jamais dans un total. Le beurre se compte en paquets entiers.
        $this->articles['milk']->setDeposit(0.25);
        $this->articles['butter']->setDeposit(0.10);
        $day = static fn (int $days): \DateTime => new \DateTime('-' . $days . ' days');
        $this->receipt('Lidl', $day(10), [['COQUILLETTES 500G', 'combino', 0.89], ['PANZANI COQUIL.', 'panzani', 2.30], ['OEUFS SOL', 'eggs6', 1.80], ['LAIT DEMI ECREME', 'milk', 0.95], ['PATE CAMPAGNE', 'pate', 1.35], ['BEURRE DOUX', 'butter', 2.40, 0.60], ['POMMES VRAC', 'apples', 2.49, 0.0, CourseProduct::UNIT_KG]]);
        $this->receipt('Lidl', $day(400), [['FARINE T55', 'flour', 0.65]]);
        $this->receipt('Auchan', $day(12), [['PANZANI COQUIL.', 'panzani', 2.10], ['CAFE MOULU', 'coffee', 3.20]]);
        $manager->persist((new CourseOffer())->setUser($user)->setProduct($this->articles['milk'])->setStore($this->stores['Lidl'])->setUnitPrice(0.79)->setUnit('piece')->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+3 days')));

        $this->list = (new CourseShoppingList())->setUser($user)->setName('Courses du samedi');
        $this->line($pasta, 2);
        $this->line($pasta, 1, article: $this->articles['panzani']);
        $this->line($eggs, 1);
        $this->line($milk, 6);
        $this->line($pate, 1);
        $this->line($flour, 1);
        $this->line($coffee, 1);
        $this->line($butter, 0.5, CourseProduct::UNIT_KG);
        $this->line($apples, 1.5, CourseProduct::UNIT_KG);
        $this->line($apples, 3);
        $this->list->addItem((new CourseShoppingListItem())->setEncryptedLabel($this->secret('Bougies d\'anniversaire'))->setDesiredQuantity(1)->setUnit(CourseProduct::UNIT_PIECE));
        $manager->persist($this->list);
        $manager->flush();
    }

    /** Assez de produits pour que le bloc d'un magasin occupe plusieurs pages une fois imprime. */
    public function fill(int $count): void
    {
        $categories = [$this->category('Hygiène & Beauté'), $this->category('Entretien & Maison')];
        $lines = [];
        for ($index = 1; $index <= $count; ++$index) {
            $group = $this->group('Produit de test ' . $index, 'l');
            $this->articles['filler' . $index] = $this->product('PRODUIT ' . $index, $categories[$index % 2], $group, 'Marque ' . $index, 750, 'ml');
            $lines[] = ['PRODUIT ' . $index, 'filler' . $index, 1 + $index / 10];
            $this->line($group, 1);
        }
        $this->receipt('Lidl', new \DateTime('-8 days'), $lines);
        $this->manager->flush();
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }

    private function category(string $name): CourseCategory
    {
        return Readable::one($this->manager->getRepository(CourseCategory::class), 'name', $name, ['user' => $this->user]) ?? throw new \LogicException('Famille absente: ' . $name);
    }

    private function group(string $name, string $unit, ?string $label = null): CourseProductGroup
    {
        $group = (new CourseProductGroup())->setUser($this->user)->setEncryptedName($this->secret($name))->setCompare($unit, $label);
        $this->manager->persist($group);

        return $group;
    }

    private function product(string $name, CourseCategory $category, CourseProductGroup $group, ?string $brand = null, ?float $quantity = null, ?string $unit = null): CourseProduct
    {
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret($name))->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group)
            ->setEncryptedBrand($brand !== null ? $this->secret($brand) : null)->setPackageQuantity($quantity)->setContentUnit($unit);
        $this->manager->persist($product);

        return $product;
    }

    /**
     * @param list<array{0: string, 1: string, 2: float, 3?: float, 4?: string}> $lines libelle, article, prix, remise, unite
     */
    private function receipt(string $store, \DateTime $date, array $lines): void
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->stores[$store])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate($date)->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as $line) {
            $product = $this->articles[$line[1]];
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret($line[0]))->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit($line[4] ?? CourseProduct::UNIT_PIECE)->setUnitPrice($line[2])->setLineTotal($line[2])->setDiscountAmount($line[3] ?? 0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->manager->persist($receipt);
    }

    private function line(CourseProductGroup $group, float $quantity, string $unit = CourseProduct::UNIT_PIECE, ?CourseProduct $article = null): void
    {
        $this->list->addItem((new CourseShoppingListItem())->setGroup($group)->setProduct($article)->setDesiredQuantity($quantity)->setUnit($unit));
    }
}
