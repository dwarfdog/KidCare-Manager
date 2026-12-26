<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseLineProposal;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseLabelSimilarity;
use App\Service\Course\CourseProductMatcher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Un meme libelle brut peut designer un produit different d'un magasin a l'autre: les alias appris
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

    /**
     * Regles de confiance.
     *
     * Sur: code-barres, libelle deja associe dans ce magasin, nom identique. A verifier (preselectionne): le meme
     * libelle, ou un libelle tres proche, deja vu dans la meme enseigne; un libelle tres proche du nom ou du nom
     * allemand. Propose seulement: tout le reste, et toujours une autre enseigne.
     */
    public function testWhatIsSureWhatIsPreselectedToCheckAndWhatIsOnlySuggested(): void
    {
        $user = new User();
        $kehl = $this->savedStore(1)->setChain('Kaufland')->setEncryptedName($this->encryption->encrypt('Kaufland Kehl') ?? '');
        // Les noms des articles ne sont pas les libelles de ces tickets: sinon le nom identique suffirait
        // (rapprochement sur).
        $bottle = $this->product('Saint-Yorre bouteille');
        $almond = $this->product('Amandes en poudre', 'Mandeln gemahlen');
        $pasta = $this->product('Coquillettes Combino');
        $tomato = $this->product('Tomates concassées');
        $coded = $this->product('Pâte à tartiner')->setBarcode('3017620422003');
        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->method('findOneForUserStoreAndLabel')->willReturnCallback(fn (User $forUser, CourseStore $store, string $label): ?CourseProductAlias => $label === 'klc tomaten gehackt' ? (new CourseProductAlias())->setStore($store)->setProduct($tomato)->setNormalizedLabel($label) : null);
        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $label = static fn (string $shown, string $chain, int $storeId, string $storeName): array => CourseProductMatcher::text($shown, 'label', $chain, $storeId, $storeName);
        $catalog = [
            $this->entry($bottle, [$label('ST YORRE EAU GAZEU..', 'kaufland', 2, 'Kaufland Rastatt')]),
            $this->entry($almond, [$label('KLC.Mandeln gemahl', 'kaufland', 2, 'Kaufland Rastatt')]),
            $this->entry($pasta, [$label('COQUILLETTES 500G', 'auchan', 3, 'Auchan Exempleville')]),
            $this->entry($tomato, []),
            $this->entry($coded, []),
        ];
        $first = fn (string $line, ?string $barcode = null): ?CourseLineProposal => $matcher->candidates($user, $line, $catalog, $kehl, $barcode)[0] ?? null;

        // Sur: ce que la confirmation sans relecture accepte (matchExact), et rien d'autre.
        $sure = $first('KLC.Tomaten gehackt');
        self::assertSame([$tomato, CourseLineProposal::TRUST_SURE, 'même libellé déjà associé à cet article dans ce magasin'], [$sure?->article, $sure?->trust, $sure?->reason]);
        self::assertSame([$coded, CourseLineProposal::TRUST_SURE, 'même code-barres'], [$first('NUT. 400G', '3017620422003')?->article, $first('NUT. 400G', '3017620422003')?->trust, $first('NUT. 400G', '3017620422003')?->reason]);
        self::assertSame([$pasta, CourseLineProposal::TRUST_SURE], [$first('COQUILLETTES COMBINO')?->article, $first('COQUILLETTES COMBINO')?->trust]);

        // (a) Le meme libelle, deja vu dans un autre magasin de la meme enseigne: preselectionne, a verifier.
        $chain = $first('ST YORRE EAU GAZEU..');
        self::assertSame([$bottle, CourseLineProposal::TRUST_CHECK, CourseLineProposal::SOURCE_CHAIN_LABEL, 'même libellé déjà vu chez Kaufland Rastatt'], [$chain?->article, $chain?->trust, $chain?->source, $chain?->reason]);
        self::assertTrue($chain->preselects());
        self::assertSame($bottle, $matcher->match($user, 'ST YORRE EAU GAZEU..', $catalog, $kehl));
        self::assertNull($matcher->matchExact($user, 'ST YORRE EAU GAZEU..', $catalog, $kehl), 'Un libelle connu ailleurs dans l\'enseigne ne confirme pas un ticket sans relecture.');

        // (b) Un libelle tres proche d'un libelle de la meme enseigne (lettre mal lue): preselectionne, a verifier.
        $close = $first('GT YORRE EAU GAZEU..');
        self::assertSame([$bottle, CourseLineProposal::TRUST_CHECK, CourseLineProposal::SOURCE_SIMILAR_LABEL], [$close?->article, $close?->trust, $close?->source]);
        self::assertStringContainsString('libellé proche de « ST YORRE EAU GAZEU.. », vu chez Kaufland Rastatt', $close->reason);
        self::assertNull($matcher->matchExact($user, 'GT YORRE EAU GAZEU..', $catalog, $kehl));

        // (c) Le nom allemand de l'article: preselectionne quand il est presque identique.
        $german = $first('MANDELN GEMAHLEN 200G');
        self::assertSame([$almond, CourseLineProposal::TRUST_CHECK, CourseLineProposal::SOURCE_ARTICLE_NAME], [$german?->article, $german?->trust, $german?->source]);
        self::assertStringContainsString('nom allemand', $german->reason);
        self::assertNull($matcher->matchExact($user, 'MANDELN GEMAHLEN 200G', $catalog, $kehl));

        // Une autre enseigne ne preselectionne jamais, meme a libelle identique: proposition seulement.
        $elsewhere = $first('COQUILLETTES 500G');
        self::assertSame([$pasta, CourseLineProposal::TRUST_SUGGEST], [$elsewhere?->article, $elsewhere?->trust]);
        self::assertStringContainsString('Auchan Exempleville (autre enseigne)', $elsewhere->reason);
        self::assertNull($matcher->match($user, 'COQUILLETTES 500G', $catalog, $kehl));

        // Proche sans l'etre assez (sous PRESELECT): proposition seulement.
        $loose = $first('ST YORRE 6X1,15L');
        self::assertSame([$bottle, CourseLineProposal::TRUST_SUGGEST], [$loose?->article, $loose?->trust]);
        self::assertGreaterThanOrEqual(CourseProductMatcher::SUGGEST, CourseLabelSimilarity::score('ST YORRE 6X1,15L', 'ST YORRE EAU GAZEU..'));
        self::assertLessThan(CourseProductMatcher::PRESELECT, CourseLabelSimilarity::score('ST YORRE 6X1,15L', 'ST YORRE EAU GAZEU..'));
        self::assertNull($matcher->match($user, 'ST YORRE 6X1,15L', $catalog, $kehl));

        // Rien de commun: aucun candidat.
        self::assertSame([], $matcher->candidates($user, 'Bio Dinkel Vollkornbrot', $catalog, $kehl));

        // Avec l'index du catalogue (un ticket entier), les memes candidats.
        $index = CourseProductMatcher::index($catalog);
        foreach (['ST YORRE EAU GAZEU..', 'GT YORRE EAU GAZEU..', 'MANDELN GEMAHLEN 200G', 'COQUILLETTES 500G', 'ST YORRE 6X1,15L', 'Bio Dinkel Vollkornbrot'] as $line) {
            self::assertEquals($matcher->candidates($user, $line, $catalog, $kehl), $matcher->candidates($user, $line, $catalog, $kehl, null, null, $index), $line);
        }
    }

    /** Sans magasin connu, l'enseigne lue sur le ticket suffit a reconnaitre « la meme enseigne ». */
    public function testTheChainReadOnTheReceiptStandsForTheStoreWhenItIsNotKnownYet(): void
    {
        $user = new User();
        $bottle = $this->product('Eau');
        $matcher = new CourseProductMatcher($this->createMock(CourseProductAliasRepository::class), $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $catalog = [$this->entry($bottle, [CourseProductMatcher::text('ST YORRE EAU GAZEU..', 'label', 'kaufland', 2, 'Kaufland Rastatt')])];

        self::assertSame($bottle, $matcher->match($user, 'ST YORRE EAU GAZEU..', $catalog, null, null, 'KAUFLAND'));
        self::assertNull($matcher->match($user, 'ST YORRE EAU GAZEU..', $catalog, null, null, 'Lidl'));
        self::assertNull($matcher->match($user, 'ST YORRE EAU GAZEU..', $catalog, null));
    }

    /** Deux articles « à vérifier » a egalite: aucun n'est preselectionne, les deux sont proposes. */
    public function testTwoEquallyCloseArticlesAreBothSuggestedAndNonePreselected(): void
    {
        $user = new User();
        $kehl = $this->savedStore(1)->setChain('Kaufland')->setEncryptedName($this->encryption->encrypt('Kaufland Kehl') ?? '');
        $bottle = $this->product('Bouteille');
        $twin = $this->product('Doublon');
        $matcher = new CourseProductMatcher($this->createMock(CourseProductAliasRepository::class), $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $catalog = [
            $this->entry($bottle, [CourseProductMatcher::text('ST YORRE EAU GAZEU..', 'label', 'kaufland', 2, 'Kaufland Rastatt')]),
            $this->entry($twin, [CourseProductMatcher::text('ST YORRE EAU GAZEU..', 'label', 'kaufland', 4, 'Kaufland Offenburg')]),
        ];

        $candidates = $matcher->candidates($user, 'ST YORRE EAU GAZEU..', $catalog, $kehl);
        self::assertCount(2, $candidates);
        self::assertSame([CourseLineProposal::TRUST_SUGGEST, CourseLineProposal::TRUST_SUGGEST], array_map(static fn (CourseLineProposal $one): string => $one->trust, $candidates));
        self::assertNull($matcher->match($user, 'ST YORRE EAU GAZEU..', $catalog, $kehl));
    }

    /** Deux tailles connues et differentes ne sont jamais rapprochees, meme dans le meme magasin. */
    public function testALabelOfAnotherSizeIsNeverACandidate(): void
    {
        $user = new User();
        $kehl = $this->savedStore(1)->setChain('Kaufland')->setEncryptedName($this->encryption->encrypt('Kaufland Kehl') ?? '');
        $big = $this->product('Soda');
        $matcher = new CourseProductMatcher($this->createMock(CourseProductAliasRepository::class), $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $catalog = [$this->entry($big, [CourseProductMatcher::text('COCA COLA 1,5L', 'label', 'kaufland', 1, 'Kaufland Kehl')])];

        self::assertSame([], $matcher->candidates($user, 'COCA COLA 6X50CL', $catalog, $kehl));
        self::assertSame($big, $matcher->match($user, 'COCA-COLA 150CL', $catalog, $kehl), 'La meme taille ecrite autrement reste le meme article.');
    }

    /** Deux articles du meme nom (la bouteille et le pack): le nom ne designe plus aucun des deux a coup sur. */
    public function testANameCarriedByTwoArticlesIsNotASureMatch(): void
    {
        $user = new User();
        $bottle = $this->product('ST YORRE EAU GAZEU..');
        $pack = $this->product('ST YORRE EAU GAZEU..');
        $matcher = new CourseProductMatcher($this->createMock(CourseProductAliasRepository::class), $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));

        self::assertSame($bottle, $matcher->matchExact($user, 'ST YORRE EAU GAZEU..', [$this->entry($bottle, [])], null));
        self::assertNull($matcher->matchExact($user, 'ST YORRE EAU GAZEU..', [$this->entry($bottle, []), $this->entry($pack, [])], null));
        self::assertNull($matcher->match($user, 'ST YORRE EAU GAZEU..', [$this->entry($bottle, []), $this->entry($pack, [])], null));
        self::assertCount(2, $matcher->candidates($user, 'ST YORRE EAU GAZEU..', [$this->entry($bottle, []), $this->entry($pack, [])], null));
    }

    /** Un ecran qui examine toutes les lignes d'un ticket lit les alias du magasin en une seule fois. */
    public function testThePrimedAliasesOfAStoreAreReadOnce(): void
    {
        $user = new User();
        $store = $this->savedStore(1);
        $chocolate = $this->product('Chocolat noir');
        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->expects(self::once())->method('findBy')->willReturn([(new CourseProductAlias())->setStore($store)->setProduct($chocolate)->setNormalizedLabel('choco noir 100g')]);
        $aliases->expects(self::never())->method('findOneForUserStoreAndLabel');
        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));

        $matcher->prime($user, $store);
        $matcher->prime($user, $store);
        self::assertSame($chocolate, $matcher->sure($user, 'Choco noir 100g', [], $store, null)?->article);
        self::assertNull($matcher->sure($user, 'CHOCOLAT AU LAIT 100G', [], $store, null));
    }

    /** Ni les accents ni la ponctuation ne separent un libelle d'un produit. */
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
        // Ces rapprochements sont surs: la relecture les dit « reconnus », pas « à vérifier ».
        self::assertSame(CourseLineProposal::TRUST_SURE, $matcher->sure($user, 'CAFE MOULU', $catalog, $store, null)?->trust);
        self::assertSame(CourseLineProposal::TRUST_SURE, $matcher->sure($user, 'CREME UHT 18 %', $catalog, $store, null)?->trust);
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

        // Sans magasin connu, seul le nom du produit est compare (pas d'alias): presque identique, il est
        // preselectionne « à vérifier », mais ce n'est pas un rapprochement sur.
        $result = $matcher->match($user, 'LAIT DEMI ECREME 1L', $catalog, null);

        self::assertSame($product, $result);
        self::assertNull($matcher->matchExact($user, 'LAIT DEMI ECREME 1L', $catalog, null));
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
        // L'alias prepare sert tout de suite, et la correspondance sure n'accepte pas une simple ressemblance.
        self::assertSame($product, $matcher->matchExact($user, 'Oeufs sol x12', [], $store));
        $similar = new CourseProduct();
        self::assertNull($matcher->matchExact($user, 'Oeufs sol x6 bio', [['product' => $similar, 'normalizedName' => 'oeufs']], $store));
        // Un nom d'article qui figure dans le libelle (« oeufs ») n'est qu'une proposition: rien n'est preselectionne.
        self::assertNull($matcher->match($user, 'Oeufs sol x6 bio', [['product' => $similar, 'normalizedName' => 'oeufs']], $store));
        $suggested = $matcher->candidates($user, 'Oeufs sol x6 bio', [['product' => $similar, 'normalizedName' => 'oeufs']], $store);
        self::assertSame([$similar, CourseLineProposal::TRUST_SUGGEST], [$suggested[0]->article, $suggested[0]->trust]);
    }

    /**
     * Libelle partage: la bouteille et le pack d'une meme eau ont ete achetes sous « ST YORRE EAU GAZEU.. » dans
     * l'enseigne.
     *
     * Ce libelle n'est sur pour aucun des deux, meme si le magasin l'a associe a l'un. Le prix de la ligne designe l'un
     * d'eux « à vérifier » quand il les departage nettement; sinon rien n'est preselectionne.
     */
    public function testALabelSharedByTwoArticlesIsNeverSureAndThePriceDecidesOnlyWhenItSeparatesThem(): void
    {
        $user = new User();
        $kehl = $this->savedStore(1)->setChain('Kaufland')->setEncryptedName($this->encryption->encrypt('Kaufland Kehl') ?? '');
        $bottle = $this->product('Saint-Yorre bouteille');
        $pack = $this->product('Saint-Yorre pack');
        $other = $this->product('Eau de source');
        $shared = 'ST YORRE EAU GAZEU..';
        $alias = (new CourseProductAlias())->setStore($kehl)->setProduct($bottle)->setNormalizedLabel(\App\Entity\CourseStoreAlias::normalize($shared));
        $aliases = $this->createMock(CourseProductAliasRepository::class);
        $aliases->method('findOneForUserStoreAndLabel')->willReturnCallback(static fn (User $forUser, CourseStore $store, string $label): ?CourseProductAlias => $label === $alias->getNormalizedLabel() ? $alias : null);
        $matcher = new CourseProductMatcher($aliases, $this->createMock(CourseProductRepository::class), $this->encryption, $this->createMock(EntityManagerInterface::class));
        $seen = static fn (string $label, string $chain = 'kaufland', int $store = 1): array => CourseProductMatcher::text($label, 'label', $chain, $store, 'Kaufland Kehl');
        $catalog = [
            $this->entry($bottle, [$seen($shared)]) + ['last' => ['piece' => 0.55]],
            $this->entry($pack, [$seen($shared, 'kaufland', 2)]) + ['last' => ['piece' => 3.19]],
            $this->entry($other, [$seen('EAU DE SOURCE 1,5L')]) + ['last' => ['piece' => 0.30]],
        ];

        // Sur pour aucun: ni le magasin (alias vers la bouteille) ni rien d'autre. Un ticket qui le porte reste a
        // relire.
        self::assertNull($matcher->sure($user, $shared, $catalog, $kehl, null));
        self::assertNull($matcher->matchExact($user, $shared, $catalog, $kehl));
        self::assertTrue($matcher->ambiguous($user, $shared, $catalog, $kehl));
        self::assertFalse($matcher->ambiguous($user, 'EAU DE SOURCE 1,5L', $catalog, $kehl));

        // 3,24 EUR: le prix du pack (3,19), pas celui de la bouteille (0,55). Le pack est preselectionne « à
        // vérifier », la raison dite.
        $found = $matcher->candidates($user, $shared, $catalog, $kehl, null, null, null, 3.24);
        self::assertSame([$pack, $bottle], [$found[0]->article, $found[1]->article]);
        self::assertSame([CourseLineProposal::TRUST_CHECK, CourseLineProposal::TRUST_SUGGEST], [$found[0]->trust, $found[1]->trust]);
        self::assertSame('2 articles portent ce libellé dans cette enseigne ; le prix de la ligne (3,24 €) correspond au dernier prix de celui-ci (3,19 €)', $found[0]->reason);
        self::assertSame('même libellé dans cette enseigne, mais son dernier prix (0,55 €) ne correspond pas au prix de la ligne (3,24 €)', $found[1]->reason);
        self::assertSame($pack, $matcher->match($user, $shared, $catalog, $kehl, null, null, 3.24));
        self::assertSame($bottle, $matcher->match($user, $shared, $catalog, $kehl, null, null, 0.59));

        // Un prix qui ne correspond a aucun, ou pas de prix: rien n'est preselectionne, les deux sont proposes.
        foreach ([1.50, null] as $price) {
            self::assertNull($matcher->match($user, $shared, $catalog, $kehl, null, null, $price));
            $found = $matcher->candidates($user, $shared, $catalog, $kehl, null, null, null, $price);
            self::assertSame([CourseLineProposal::TRUST_SUGGEST, CourseLineProposal::TRUST_SUGGEST], [$found[0]->trust, $found[1]->trust]);
            self::assertSame('2 articles portent ce libellé dans cette enseigne, et le prix de la ligne ne les départage pas : à vous de choisir', $found[0]->reason);
        }
        // Le dernier prix de l'un n'est pas connu: le prix ne departage pas nettement.
        $unknown = $catalog;
        unset($unknown[0]['last']);
        self::assertNull($matcher->match($user, $shared, $unknown, $kehl, null, null, 3.24));
        // Le code-barres, lui, reste sur.
        $pack->setBarcode('3760000000017');
        self::assertSame($pack, $matcher->matchExact($user, $shared, $catalog, $kehl, '3760000000017'));
        // Dans une autre enseigne, le libelle n'a ete vu pour personne: l'alias du magasin n'y vaut pas, rien n'est sur
        // ni partage.
        self::assertFalse($matcher->ambiguous($user, 'EAU DE SOURCE 1,5L', $catalog, null, 'Lidl'));
        // Un seul article sous ce libelle: l'alias du magasin redevient sur.
        self::assertSame($bottle, $matcher->matchExact($user, $shared, [$catalog[0], $catalog[2]], $kehl));
    }

    public function testThePriceSeparatesTwoArticlesOnlyWhenOneAloneFitsAndEveryLastPriceIsKnown(): void
    {
        self::assertSame('pack', CourseProductMatcher::separatedByPrice(3.24, ['bottle' => 0.55, 'pack' => 3.19]));
        self::assertSame('bottle', CourseProductMatcher::separatedByPrice(0.60, ['bottle' => 0.55, 'pack' => 3.19]));
        // A 25 % pres, pas au-dela.
        self::assertSame('pack', CourseProductMatcher::separatedByPrice(3.98, ['bottle' => 0.55, 'pack' => 3.19]));
        self::assertNull(CourseProductMatcher::separatedByPrice(4.00, ['bottle' => 0.55, 'pack' => 3.19]));
        // Les deux correspondent, aucun ne correspond, un dernier prix manque, prix nul: pas de choix.
        self::assertNull(CourseProductMatcher::separatedByPrice(1.00, ['a' => 0.95, 'b' => 1.10]));
        self::assertNull(CourseProductMatcher::separatedByPrice(1.50, ['bottle' => 0.55, 'pack' => 3.19]));
        self::assertNull(CourseProductMatcher::separatedByPrice(3.24, ['bottle' => null, 'pack' => 3.19]));
        self::assertNull(CourseProductMatcher::separatedByPrice(0.0, ['bottle' => 0.55, 'pack' => 3.19]));
    }

    private function product(string $name, ?string $german = null): CourseProduct
    {
        return (new CourseProduct())->setEncryptedName($this->encryption->encrypt($name) ?? '')->setEncryptedGermanName($german !== null ? $this->encryption->encrypt($german) : null);
    }

    /**
     * Une entree du catalogue telle que buildCatalog() la construit: le nom, le nom allemand, puis les libelles deja
     * vus.
     *
     * @param list<array<string, mixed>> $labels
     *
     * @return array{product: CourseProduct, normalizedName: string, texts: list<array<string, mixed>>}
     */
    private function entry(CourseProduct $product, array $labels): array
    {
        $name = (string) $this->encryption->decrypt($product->getEncryptedName());
        $texts = [CourseProductMatcher::text($name, 'name')];
        if ($product->getEncryptedGermanName() !== null) {
            $texts[] = CourseProductMatcher::text((string) $this->encryption->decrypt($product->getEncryptedGermanName()), 'german');
        }

        return ['product' => $product, 'normalizedName' => \App\Entity\CourseStoreAlias::normalize($name), 'texts' => [...$texts, ...$labels]];
    }

    private function savedStore(int $id): CourseStore
    {
        $store = new CourseStore();
        (new \ReflectionProperty(CourseStore::class, 'id'))->setValue($store, $id);

        return $store;
    }
}
