<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Entity\CourseOffer;
use App\Entity\CourseSettings;
use App\Repository\CourseExternalPriceRepository;
use App\Repository\CourseOfferRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CourseShoppingListOptimizer;
use PHPUnit\Framework\TestCase;

/**
 * App\Service\Course\CourseProductPriceAnalyticsService et App\Service\Course\CourseShoppingListOptimizer
 * sont des classes "final" (comme le reste du code metier de l'application) : au lieu de les mocker
 * (impossible avec PHPUnit sur une classe finale), on construit des instances reelles au-dessus d'un
 * repository mocke, exactement comme App\Service\BankEncryptionService l'est deja dans
 * tests/Unit/KidCareBankBridgeTest.php et tests/Unit/BankAccountManagerTest.php.
 */
final class CourseShoppingListOptimizerTest extends TestCase
{
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->encryption = new BankEncryptionService(base64_encode(str_repeat('b', 32)));
    }

    public function testBestSingleStorePrefersTheStoreCoveringTheMostItemsThenCheapest(): void
    {
        $user = new User();
        $storeA = $this->store('Magasin A');
        $storeB = $this->store('Magasin B');
        $milk = $this->product('Lait');
        $bread = $this->product('Pain');

        $lineRepository = $this->createMock(CourseReceiptLineRepository::class);
        $lineRepository->method('findConfirmedForProduct')->willReturnCallback(function (User $forUser, CourseProduct $product) use ($milk, $bread, $storeA, $storeB) {
            if ($product === $milk) {
                return [
                    $this->line($storeA, '2026-01-01', 1.0, 1.0),
                    $this->line($storeB, '2026-01-02', 1.0, 0.8),
                ];
            }
            if ($product === $bread) {
                // Le pain n'est connu que dans le magasin A : le magasin B ne couvre pas tous les articles.
                return [$this->line($storeA, '2026-01-01', 1.0, 2.0)];
            }

            return [];
        });

        $optimizer = $this->optimizer($lineRepository);

        $list = (new CourseShoppingList())->setUser($user);
        $list->addItem((new CourseShoppingListItem())->setProduct($milk)->setDesiredQuantity(1));
        $list->addItem((new CourseShoppingListItem())->setProduct($bread)->setDesiredQuantity(1));

        $result = $optimizer->bestSingleStore($user, $list);

        self::assertSame('Magasin A', $result['stores'][0]['storeName']);
        self::assertSame(2, $result['stores'][0]['coveredCount']);
        self::assertSame(3.0, $result['stores'][0]['total']);
        self::assertSame('Magasin B', $result['stores'][1]['storeName']);
        self::assertSame(1, $result['stores'][1]['coveredCount']);
        self::assertSame(1, $result['stores'][1]['missingCount']);
        // Le detail dit quels articles sont chiffres et lesquels manquent.
        self::assertSame(['Lait', 'Pain'], array_column($result['stores'][0]['items'], 'label'));
        self::assertSame(['Pain'], $result['stores'][1]['missingItems']);
    }

    public function testMultiStoreSplitAssignsEachItemToItsCheapestKnownStore(): void
    {
        $user = new User();
        $storeA = $this->store('Magasin A');
        $storeB = $this->store('Magasin B');
        $milk = $this->product('Lait');

        $lineRepository = $this->createMock(CourseReceiptLineRepository::class);
        $lineRepository->method('findConfirmedForProduct')->willReturn([
            $this->line($storeA, '2026-01-01', 1.0, 1.0),
            $this->line($storeB, '2026-01-02', 1.0, 0.8),
        ]);

        $optimizer = $this->optimizer($lineRepository);

        $list = (new CourseShoppingList())->setUser($user);
        $list->addItem((new CourseShoppingListItem())->setProduct($milk)->setDesiredQuantity(3));

        $result = $optimizer->multiStoreSplit($user, $list);

        self::assertCount(1, $result['groups']);
        self::assertSame('Magasin B', $result['groups'][0]['storeName']);
        self::assertSame(2.4, $result['groups'][0]['subtotal']);
        self::assertSame(2.4, $result['grandTotal']);
        self::assertSame([], $result['unknownItems']);
    }

    public function testMultiStoreSplitReportsItemsWithNoPriceHistory(): void
    {
        $user = new User();
        $unknownProduct = $this->product('Produit inconnu');

        $lineRepository = $this->createMock(CourseReceiptLineRepository::class);
        $lineRepository->method('findConfirmedForProduct')->willReturn([]);

        $optimizer = $this->optimizer($lineRepository);

        $list = (new CourseShoppingList())->setUser($user);
        $list->addItem((new CourseShoppingListItem())->setProduct($unknownProduct)->setDesiredQuantity(1));

        $result = $optimizer->multiStoreSplit($user, $list);

        self::assertSame([], $result['groups']);
        self::assertSame(0.0, $result['grandTotal']);
        self::assertSame(['Produit inconnu'], $result['unknownItems']);
    }

    public function testAPricePerKiloIsNeverMultipliedByANumberOfPieces(): void
    {
        $user = new User();
        $storeA = $this->store('Magasin A');
        $storeB = $this->store('Magasin B');
        $ribs = $this->product('Travers de porc');

        $lineRepository = $this->createMock(CourseReceiptLineRepository::class);
        $lineRepository->method('findConfirmedForProduct')->willReturn([
            $this->line($storeA, '2026-01-01', 0.596, 12.95, CourseProduct::UNIT_KG),
            $this->line($storeB, '2026-01-02', 0.5, 11.0, CourseProduct::UNIT_KG),
        ]);
        $optimizer = $this->optimizer($lineRepository);

        // Deux pieces: le prix au kilo ne permet pas de chiffrer.
        $pieces = (new CourseShoppingList())->setUser($user);
        $pieces->addItem((new CourseShoppingListItem())->setProduct($ribs)->setDesiredQuantity(2)->setUnit(CourseProduct::UNIT_PIECE));
        self::assertSame(['groups' => [], 'grandTotal' => 0.0, 'unknownItems' => ['Travers de porc']], $optimizer->multiStoreSplit($user, $pieces));
        self::assertSame([], $optimizer->bestSingleStore($user, $pieces)['stores']);

        // 800 g: converti en kilos, puis chiffre au magasin le moins cher.
        $grams = (new CourseShoppingList())->setUser($user);
        $grams->addItem((new CourseShoppingListItem())->setProduct($ribs)->setDesiredQuantity(800)->setUnit(CourseProduct::UNIT_G));
        $split = $optimizer->multiStoreSplit($user, $grams);
        self::assertSame('Magasin B', $split['groups'][0]['storeName']);
        self::assertSame(8.8, $split['grandTotal']);
        $line = $split['groups'][0]['items'][0];
        self::assertSame(['Travers de porc', 800.0, 'g', 11.0, 'kg', 8.8], [$line['label'], $line['quantity'], $line['unit'], $line['unitPrice'], $line['priceUnit'], $line['lineTotal']]);

        $single = $optimizer->bestSingleStore($user, $grams)['stores'];
        self::assertSame(['Magasin B', 'Magasin A'], array_column($single, 'storeName'));
        self::assertSame([8.8, 10.36], array_column($single, 'total'));
    }

    public function testAnotherPackSizeIsComparedThroughThePricePerKilo(): void
    {
        $user = new User();
        $storeA = $this->store('Magasin A');
        $storeB = $this->store('Magasin B');
        // Le produit est un paquet de 500 g.
        $pasta = $this->product('Coquillettes')->setPackageQuantity(500)->setContentUnit(CourseProduct::UNIT_G);

        $lineRepository = $this->createMock(CourseReceiptLineRepository::class);
        $lineRepository->method('findConfirmedForProduct')->willReturn([
            $this->line($storeA, '2026-01-01', 1.0, 0.75, CourseProduct::UNIT_PIECE, 'COQUILLETTES 500G'),
            // Magasin B ne vend que le paquet d'un kilo: 1,30 la piece, soit 0,65 les 500 g.
            $this->line($storeB, '2026-01-02', 1.0, 1.30, CourseProduct::UNIT_PIECE, 'COQUILLETTES 1KG'),
        ]);
        $list = (new CourseShoppingList())->setUser($user);
        $list->addItem((new CourseShoppingListItem())->setProduct($pasta)->setDesiredQuantity(2));

        $split = $this->optimizer($lineRepository)->multiStoreSplit($user, $list);
        self::assertSame('Magasin B', $split['groups'][0]['storeName']);
        self::assertSame(1.3, $split['grandTotal']);
        $line = $split['groups'][0]['items'][0];
        self::assertSame(['reference', 1.3, 'kg'], [$line['basis'], $line['unitPrice'], $line['priceUnit']]);
    }

    public function testAnOfferReplacesTheStorePriceAndOnlyUsualStoresCount(): void
    {
        $user = new User();
        $storeA = $this->store('Magasin A');
        $storeB = $this->store('Magasin B');
        $occasional = $this->store('Magasin de passage')->setUsual(false);
        $milk = $this->product('Lait');

        $lineRepository = $this->createMock(CourseReceiptLineRepository::class);
        $lineRepository->method('findConfirmedForProduct')->willReturn([
            $this->line($storeA, '2026-01-01', 1.0, 1.0),
            $this->line($storeB, '2026-01-02', 1.0, 0.9),
            // Le moins cher, mais ce n'est pas un magasin d'habitude: il n'entre pas dans le calcul.
            $this->line($occasional, '2026-01-03', 1.0, 0.5),
        ]);
        $offer = (new CourseOffer())->setProduct($milk)->setStore($storeA)->setUnitPrice(0.7)->setStartsOn(new \DateTime('-1 day'))->setEndsOn(new \DateTime('+3 days'));
        $list = (new CourseShoppingList())->setUser($user);
        $list->addItem((new CourseShoppingListItem())->setProduct($milk)->setDesiredQuantity(2));
        // Un article libre n'a jamais de prix.
        $list->addItem((new CourseShoppingListItem())->setEncryptedLabel($this->encryption->encrypt('Piles'))->setDesiredQuantity(1));

        $split = $this->optimizer($lineRepository, [$offer])->multiStoreSplit($user, $list);
        self::assertSame(['Magasin A'], array_column($split['groups'], 'storeName'));
        self::assertSame(1.4, $split['grandTotal']);
        self::assertSame('offer', $split['groups'][0]['items'][0]['source']);
        self::assertSame(['Piles'], $split['unknownItems']);

        $single = $this->optimizer($lineRepository, [$offer])->bestSingleStore($user, $list)['stores'];
        self::assertSame(['Magasin A', 'Magasin B'], array_column($single, 'storeName'));
        self::assertSame(['Piles'], $single[0]['missingItems']);
    }

    /**
     * @param CourseOffer[] $offers
     */
    private function optimizer(CourseReceiptLineRepository $lineRepository, array $offers = []): CourseShoppingListOptimizer
    {
        $offerRepository = $this->createMock(CourseOfferRepository::class);
        $offerRepository->method('findActiveOn')->willReturn($offers);
        $settingsRepository = $this->createMock(CourseSettingsRepository::class);
        $settingsRepository->method('forUser')->willReturn(new CourseSettings());
        $externalRepository = $this->createMock(CourseExternalPriceRepository::class);
        $externalRepository->method('findForProduct')->willReturn([]);

        return new CourseShoppingListOptimizer(
            new CourseProductPriceAnalyticsService($lineRepository, $offerRepository, $settingsRepository, $externalRepository, $this->encryption),
            $this->encryption,
        );
    }

    private function store(string $name): CourseStore
    {
        return (new CourseStore())->setEncryptedName($this->encryption->encrypt($name) ?? '');
    }

    private function product(string $name): CourseProduct
    {
        return (new CourseProduct())->setEncryptedName($this->encryption->encrypt($name) ?? '');
    }

    private function line(CourseStore $store, string $date, float $quantity, float $unitPrice, string $unit = CourseProduct::UNIT_PIECE, string $label = 'ARTICLE'): CourseReceiptLine
    {
        $receipt = (new CourseReceipt())->setStore($store)->setPurchaseDate(new \DateTimeImmutable($date));

        return (new CourseReceiptLine())
            ->setReceipt($receipt)
            ->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')
            ->setQuantity($quantity)
            ->setUnit($unit)
            ->setUnitPrice($unitPrice)
            ->setLineTotal(round($quantity * $unitPrice, 2));
    }
}
