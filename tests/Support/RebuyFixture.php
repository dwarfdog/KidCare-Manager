<?php

namespace App\Tests\Support;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Des achats inventes, aux rythmes connus, pour « À racheter bientôt » (CourseRebuyTest et tests/e2e/rebuy.spec.js).
 *
 * Proposes aujourd'hui, dans l'ordre: Cafe, Lait, Pommes, Beurre doux, Oeufs, Savon, Farine.
 */
final class RebuyFixture
{
    public readonly CourseStore $store;

    /** @var array<string, CourseProductGroup> */
    public array $types = [];

    /** @var array<string, CourseProduct> */
    public array $articles = [];

    public function __construct(private readonly EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, CourseCategorySeeder $seeder, private readonly User $user)
    {
        $manager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE));
        $manager->flush();
        $seeder->ensureForUser($user);
        $this->store = (new CourseStore())->setUser($user)->setEncryptedName($this->secret('Lidl Exempleville'))->setChain('Lidl')->setCountry('FR');
        $manager->persist($this->store);

        // Deux lignes le meme jour ne font qu'un jour d'achat: 4 + 2 bouteilles il y a 20 jours.
        $this->type('Lait', 'Crèmerie & Produits laitiers', 'l');
        $this->buy('Lait', [[29, 6], [20, 4], [20, 2], [11, 6]]);
        $this->type('Œufs', 'Crèmerie & Produits laitiers', 'unit');
        $this->buy('Œufs', [[40, 1], [30, 1], [20, 2], [10, 1]]);
        $this->type('Pommes', 'Fruits & Légumes', 'kg', CourseProduct::UNIT_KG);
        $this->buy('Pommes', [[22, 0.8, 'kg'], [15, 1.5, 'kg'], [8, 1.2, 'kg']]);
        // Achete a la piece puis au poids: pas de quantite habituelle.
        $this->type('Beurre doux', 'Crèmerie & Produits laitiers', 'kg');
        $this->buy('Beurre doux', [[36, 1], [24, 1], [12, 0.25, 'kg']]);
        $this->type('Café', 'Épicerie salée', 'kg');
        $this->buy('Café', [[50, 2], [35, 2], [20, 2]]);
        // 18 jours sur un rythme de 21: 86 %.
        $this->type('Farine', 'Épicerie salée', 'kg');
        $this->buy('Farine', [[60, 1], [40, 1], [18, 1]]);
        $this->type('Savon', 'Hygiène & Beauté', 'unit');
        $this->buy('Savon', [[30, 1], [20, 1], [10, 1]]);
        // Jamais proposes: deux jours d'achat; deux achats le meme jour; trop tot; rythme depasse de plus de trois
        // fois.
        $this->type('Riz', 'Épicerie salée', 'kg');
        $this->buy('Riz', [[30, 1], [10, 1]]);
        $this->type('Thé', 'Épicerie salée', 'kg');
        $this->buy('Thé', [[10, 1], [10, 1]]);
        $this->type('Sucre', 'Épicerie salée', 'kg');
        $this->buy('Sucre', [[20, 1], [10, 1], [3, 1]]);
        $this->type('Sel', 'Épicerie salée', 'kg');
        $this->buy('Sel', [[200, 1], [190, 1], [180, 1]]);
        // Un article sans type de produit, achete regulierement: il est dit, pas propose.
        $this->articles['Huile'] = $this->article('Huile', 'Épicerie salée', null, CourseProduct::UNIT_PIECE);
        $this->buy('Huile', [[30, 1], [20, 1], [10, 1]]);
        // Un ticket pas encore relu ne compte pas: le dernier achat de lait reste celui d'il y a 11 jours.
        $this->receipt('Lait', 1, 6.0, 'piece', false);
        $manager->flush();
    }

    private function type(string $name, string $family, string $compare, string $unit = CourseProduct::UNIT_PIECE): void
    {
        $this->types[$name] = (new CourseProductGroup())->setUser($this->user)->setEncryptedName($this->secret($name))->setCompare($compare);
        $this->manager->persist($this->types[$name]);
        $this->articles[$name] = $this->article(mb_strtoupper($name) . ' TEST', $family, $this->types[$name], $unit);
    }

    private function article(string $label, string $family, ?CourseProductGroup $group, string $unit): CourseProduct
    {
        $category = Readable::one($this->manager->getRepository(CourseCategory::class), 'name', $family, ['user' => $this->user]) ?? throw new \LogicException('Famille absente: ' . $family);
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret($label))->setCategory($category)->setDefaultUnit($unit)->setGroup($group);
        $this->manager->persist($product);

        return $product;
    }

    /** @param list<array{0: int, 1: int|float, 2?: string}> $purchases jours ecoules, quantite, unite de vente */
    private function buy(string $name, array $purchases): void
    {
        foreach ($purchases as $purchase) {
            $this->receipt($name, $purchase[0], (float) $purchase[1], $purchase[2] ?? CourseProduct::UNIT_PIECE, true);
        }
    }

    public function receipt(string $name, int $ago, float $quantity, string $unit, bool $confirmed): CourseReceipt
    {
        $product = $this->articles[$name];
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('today -' . $ago . ' days'))->setTotalAmount(2 * $quantity);
        $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret(mb_strtoupper($name)))->setProduct($product)->setCategory($product->getCategory())->setQuantity($quantity)->setUnit($unit)->setUnitPrice(2)->setLineTotal(2 * $quantity)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        if ($confirmed) {
            $receipt->markConfirmed();
        }
        $this->manager->persist($receipt);

        return $receipt;
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }
}
