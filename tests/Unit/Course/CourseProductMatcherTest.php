<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseProductMatcher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Un meme libelle brut peut designer un produit different d'un magasin a l'autre : les alias appris
 * (App\Entity\CourseProductAlias) doivent donc etre segmentes par magasin, pas seulement par utilisateur.
 */
final class CourseProductMatcherTest extends TestCase
{
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->encryption = new BankEncryptionService(base64_encode(str_repeat('b', 32)));
    }

    public function testSameRawLabelResolvesToDifferentProductsInDifferentStores(): void
    {
        $user = new User();
        $storeA = $this->savedStore(1);
        $storeB = $this->savedStore(2);
        $productA = new CourseProduct();
        $productB = new CourseProduct();

        $aliasA = (new CourseProductAlias())->setStore($storeA)->setProduct($productA)->setNormalizedLabel('marque repere x');
        $aliasB = (new CourseProductAlias())->setStore($storeB)->setProduct($productB)->setNormalizedLabel('marque repere x');

        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->method('findOneForUserStoreAndLabel')->willReturnCallback(
            static fn (User $forUser, CourseStore $store): ?CourseProductAlias => $store === $storeA ? $aliasA : ($store === $storeB ? $aliasB : null)
        );

        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));

        self::assertSame($productA, $matcher->match($user, 'Marque Repere X', [], $storeA));
        self::assertSame($productB, $matcher->match($user, 'Marque Repere X', [], $storeB));
    }

    /** Decision du 04/12/2026: a la relecture, un produit propose par simple ressemblance est signale. */
    public function testALineMatchedByResemblanceOnlyIsFlaggedApproximate(): void
    {
        $user = new User();
        $store = $this->savedStore(1);
        $milk = (new CourseProduct())->setEncryptedName($this->encryption->encrypt('Lait') ?? '');
        $chocolate = (new CourseProduct())->setEncryptedName($this->encryption->encrypt('Chocolat noir') ?? '');
        $coded = (new CourseProduct())->setEncryptedName($this->encryption->encrypt('Pâte à tartiner') ?? '')->setBarcode('3017620422003');
        $aliases = $this->createMock(CourseProductAliasRepository::class);
        // Les alias du magasin sont lus en une seule fois, quel que soit le nombre de lignes.
        $aliases->expects(self::once())->method('findBy')->willReturn([(new CourseProductAlias())->setStore($store)->setProduct($chocolate)->setNormalizedLabel('choco noir 100g')]);
        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));

        self::assertSame([true, false, false, false, false, true], $matcher->approximate($user, [
            // « Lait » propose pour du chocolat au lait: ressemblance seulement.
            ['label' => 'CHOCOLAT AU LAIT 100G', 'product' => $milk, 'barcode' => null],
            // Libelle deja associe a ce produit dans ce magasin.
            ['label' => 'Choco noir 100g', 'product' => $chocolate, 'barcode' => null],
            // Nom identique.
            ['label' => 'LAIT', 'product' => $milk, 'barcode' => null],
            // Meme code-barres, quel que soit le libelle.
            ['label' => 'NUT. 400G', 'product' => $coded, 'barcode' => '3017620422003'],
            // Ligne sans produit propose: rien a signaler.
            ['label' => 'Sac de caisse', 'product' => null, 'barcode' => null],
            // Le libelle est connu dans ce magasin, mais pour un autre produit.
            ['label' => 'Choco noir 100g', 'product' => $milk, 'barcode' => null],
        ], $store));
    }

    /** Decision du 04/12/2026: ni les accents ni la ponctuation ne separent un libelle d'un produit. */
    public function testALabelFindsItsProductWhateverTheAccentsAndPunctuation(): void
    {
        $user = new User();
        $store = $this->savedStore(1);
        $coffee = (new CourseProduct())->setEncryptedName($this->encryption->encrypt('Café moulu') ?? '');
        $cream = (new CourseProduct())->setEncryptedName($this->encryption->encrypt('Crème entière') ?? '');
        $alias = (new CourseProductAlias())->setStore($store)->setProduct($cream)->setNormalizedLabel('Crème UHT 18%');
        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->method('findBy')->willReturn([$alias]);
        // La recherche d'un alias part avec la forme sans accent ni ponctuation.
        $aliases->method('findOneForUserStoreAndLabel')->willReturnCallback(static fn (User $forUser, CourseStore $inStore, string $label): ?CourseProductAlias => $label === 'creme uht 18' ? $alias : null);
        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $catalog = [['product' => $coffee, 'normalizedName' => \App\Entity\CourseStoreAlias::normalize('Café moulu')]];

        // Par le nom du produit, ecrit autrement sur le ticket.
        self::assertSame($coffee, $matcher->matchExact($user, 'CAFE MOULU', $catalog, $store));
        self::assertSame($coffee, $matcher->matchExact($user, 'Café-moulu.', $catalog, $store));
        // Par un libelle deja associe dans ce magasin, ecrit autrement.
        self::assertSame($cream, $matcher->matchExact($user, 'CREME UHT 18 %', $catalog, $store));
        // Ces rapprochements sont sûrs: pas de mention « a verifier » a la relecture.
        self::assertSame([false, false], $matcher->approximate($user, [
            ['label' => 'CAFE MOULU', 'product' => $coffee, 'barcode' => null],
            ['label' => 'CREME UHT 18 %', 'product' => $cream, 'barcode' => null],
        ], $store));
    }

    public function testSkipsAliasLookupEntirelyWhenTheStoreIsUnknown(): void
    {
        $user = new User();
        $product = new CourseProduct();
        $product->setEncryptedName($this->encryption->encrypt('Lait demi ecreme') ?? '');

        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->expects(self::never())->method('findOneForUserStoreAndLabel');

        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $catalog = [['product' => $product, 'normalizedName' => 'lait demi ecreme']];

        // Sans magasin connu, seule la correspondance floue par nom de produit est tentee (pas d'alias).
        $result = $matcher->match($user, 'LAIT DEMI ECREME 1L', $catalog, null);

        self::assertSame($product, $result);
    }

    public function testLearnCreatesAStoreScopedAliasAndUpdatesItOnConflict(): void
    {
        $user = new User();
        $store = $this->savedStore(1);
        $firstProduct = new CourseProduct();
        $secondProduct = new CourseProduct();

        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $existing = (new CourseProductAlias())->setStore($store)->setProduct($firstProduct)->setNormalizedLabel('gelatine vahine');
        $aliases->method('findOneForUserStoreAndLabel')->willReturn($existing);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $entityManager);
        $matcher->learn($user, 'Gelatine Vahine', $secondProduct, $store);

        self::assertSame($secondProduct, $existing->getProduct());
    }
    /**
     * Le meme libelle deux fois sur un ticket, dans un magasin qui vient d'etre cree: un seul alias est
     * prepare (sinon l'enregistrement echoue sur la contrainte d'unicite), et aucune requete ne part
     * sur un magasin qui n'est pas encore en base.
     */
    public function testLearningTheSameLabelTwiceInANewStorePreparesASingleAlias(): void
    {
        $user = new User();
        $store = new CourseStore();
        $product = new CourseProduct();

        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->expects(self::never())->method('findOneForUserStoreAndLabel');
        $persisted = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $entityManager->method('contains')->willReturnCallback(static function (object $entity) use (&$persisted): bool {
            return in_array($entity, $persisted, true);
        });

        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $entityManager);
        $matcher->learn($user, 'Oeufs sol x12', $product, $store);
        $matcher->learn($user, 'OEUFS SOL X12', $product, $store);

        self::assertCount(1, $persisted);
        // L'alias prepare sert tout de suite, et la correspondance sûre n'accepte pas une simple ressemblance.
        self::assertSame($product, $matcher->matchExact($user, 'Oeufs sol x12', [], $store));
        $similar = new CourseProduct();
        self::assertNull($matcher->matchExact($user, 'Oeufs sol x6 bio', [['product' => $similar, 'normalizedName' => 'oeufs']], $store));
        self::assertSame($similar, $matcher->match($user, 'Oeufs sol x6 bio', [['product' => $similar, 'normalizedName' => 'oeufs']], $store));
    }

    private function savedStore(int $id): CourseStore
    {
        $store = new CourseStore();
        (new \ReflectionProperty(CourseStore::class, 'id'))->setValue($store, $id);

        return $store;
    }
}
