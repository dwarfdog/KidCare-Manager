<?php

namespace App\Tests\Functional;

use App\Entity\CourseChain;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseLineInsight;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CoursePriceSurveyBuilder;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Un meme prix se lit de la meme facon sur tous les ecrans: fiche d'un type, page « Évolution du prix » du type, tableau
 * « Comparer » et comparatif par magasin d'un article.
 */
final class CourseSamePriceEverywhereTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private ReceiptReviewFixture $f;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = $this->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('memes-prix')->setPassword('test-password')->setEmail('memes-prix@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->f = new ReceiptReviewFixture($this->manager, $this->get(BankEncryptionService::class), $this->get(CourseCategorySeeder::class), $this->user);
        foreach ($this->f->articles as $article) {
            $article->archive();
        }
        $this->client->loginUser($this->user);
    }

    /** Reglages d'un type: nom, unite, nom de l'unite comptee. */
    private const SETTINGS = [['kilo', 'kg', null], ['piece', 'unit', null], ['oeuf', 'unit', 'œuf'], ['automatique', null, null]];

    /** Paquets: unite de vente, prix, nombre d'unites, contenu d'une unite en grammes. */
    private const PACKS = [
        ['piece', 3.0, null, null],
        ['piece', 4.0, null, 500.0],
        ['piece', 2.6, 3.0, null],
        ['piece', 2.0, 1.0, null],
        ['piece', 9.0, 4.0, 250.0],
        ['kg', 10.0, null, null],
    ];

    /** Un achat reste compte quand son magasin est archive: la fiche annonce le nombre du tableau de ses achats. */
    public function testAPurchaseInAnArchivedStoreIsStillCounted(): void
    {
        $type = $this->f->type('Compote', 'kg');
        $this->f->articles['compote'] = $this->f->article('COMPOTE', $this->f->category('Épicerie salée'), $type, null, null, null, 500.0, 'g');
        foreach ([['auchan', 40], ['auchan', 20], ['kehl', 5]] as [$store, $days]) {
            $this->f->receipt($store, new \DateTime('-' . $days . ' days'), [['COMPOTE', 'compote', 2.0]]);
        }
        $this->f->stores['auchan']->archive();
        $this->ready();
        $card = self::clean($this->client->request('GET', '/courses/card/g' . $type->getPublicId())->text());
        self::assertStringContainsString('Les 3 achats', $card);
        self::assertStringContainsString('3 achats, le dernier le', $card);
        self::assertTrue($this->get(CourseCatalog::class)->entry($this->user, 'g' . $type->getPublicId())['usual']);
    }

    /** Page d'un magasin: les articles achetes et ceux dont le prix y est seulement connu ne se comptent pas ensemble. */
    public function testTheStorePageCountsBoughtArticlesApart(): void
    {
        $family = $this->f->category('Épicerie salée');
        foreach (['un', 'deux', 'vu'] as $key) {
            $this->f->articles[$key] = $this->f->article('ARTICLE ' . $key, $family);
        }
        $this->f->receipt('auchan', new \DateTime('-5 days'), [['ARTICLE un', 'un', 2.0], ['ARTICLE deux', 'deux', 3.0]]);
        $url = '/courses/stores/' . $this->f->stores['auchan']->getPublicId();
        $this->ready();
        self::assertStringContainsString('2 articles achetés ici d\'après les tickets confirmés', self::clean($this->client->request('GET', $url)->text()));

        $seen = (new CoursePriceObservation())->setUser($this->user)->setProduct($this->manager->find(CourseProduct::class, $this->f->articles['vu']->getId()))->setStore($this->manager->find(CourseStore::class, $this->f->stores['auchan']->getId()))
            ->setSource(CoursePriceObservation::SOURCE_SHELF)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(1.5)->setCurrency('EUR')->setObservedOn(new \DateTime('-1 day'));
        $this->manager->persist($seen);
        $this->ready();
        self::assertStringContainsString('3 articles au prix connu ici : 2 achetés d\'après les tickets confirmés, 1 connu seulement par un prix vu en rayon, du web ou une offre', self::clean($this->client->request('GET', $url)->text()));
    }

    /** Comparatif par magasin d'un article: un prix ancien plus bas vient apres un prix recent, et la page le dit. */
    public function testTheComparisonSaysThatOldPricesComeAfterRecentOnes(): void
    {
        $this->f->articles['compote'] = $this->f->article('COMPOTE', $this->f->category('Épicerie salée'), null, null, null, null, 500.0, 'g');
        $this->f->receipt('auchan', new \DateTime('-400 days'), [['COMPOTE', 'compote', 1.0]]);
        $this->f->receipt('kehl', new \DateTime('-5 days'), [['COMPOTE', 'compote', 2.0]]);
        $this->ready();
        self::assertSame([2.0, 1.0], array_column(array_values($this->comparison($this->f->articles['compote'])), 'unitPrice'));
        self::assertStringContainsString('Le moins cher d\'abord ; les prix anciens viennent après les récents.', self::clean($this->client->request('GET', '/courses/analytics?product=' . $this->f->articles['compote']->getPublicId())->text()));
    }

    /** Une habitude tient aux jours d'achat, pas au magasin: deux jours dans un magasin archive suffisent. */
    public function testTheHabitKeepsTheDaysOfAnArchivedStore(): void
    {
        $type = $this->f->type('Compote', 'kg');
        $this->f->articles['compote'] = $this->f->article('COMPOTE', $this->f->category('Épicerie salée'), $type, null, null, null, 500.0, 'g');
        foreach ([['auchan', 40], ['auchan', 20]] as [$store, $days]) {
            $this->f->receipt($store, new \DateTime('-' . $days . ' days'), [['COMPOTE', 'compote', 2.0]]);
        }
        $this->f->stores['auchan']->archive();
        $this->ready();
        self::assertTrue($this->get(CourseCatalog::class)->entry($this->user, 'g' . $type->getPublicId())['usual']);
    }

    public function testTheTypePageShowsTheRowsOfTheCard(): void
    {
        $types = [];
        foreach (self::SETTINGS as [$name, $unit, $label]) {
            foreach (self::PACKS as $a => $one) {
                foreach (self::PACKS as $b => $two) {
                    $types[$name . ' ' . $a . '-' . $b] = $this->pair($name . ' ' . $a . '-' . $b, $unit, $label, $one, $two)->getPublicId();
                }
            }
        }
        $this->ready();
        $differ = [];
        foreach ($types as $case => $id) {
            $page = $this->client->request('GET', '/courses/analytics?group=' . $id)->filter('[data-type-price]')->each(
                static fn (Crawler $row): array => [(string) $row->attr('data-type-price'), self::clean($row->filter('[data-price]')->text())]
            );
            $card = $this->client->request('GET', '/courses/card/g' . $id)->filterXPath('//li[.//*[@data-card-article]]')->each(
                static fn (Crawler $row): array => [self::clean(explode('·', $row->filter('p')->first()->text())[0]), self::clean(str_replace('(le moins cher)', '', $row->filter('p.tabular-nums')->first()->text()))]
            );
            self::assertCount(2, $card, $case);
            if ($page !== $card) {
                $differ[$case] = ['page' => $page, 'fiche' => $card];
            }
        }
        self::assertSame([], $differ);
    }

    public function testPacksOfDifferentCountsOfAnAutomaticTypeCompareByTheUnit(): void
    {
        $type = $this->pair('lots', null, null, ['piece', 2.0, 1.0, null], ['piece', 2.6, 3.0, null]);
        $same = $this->pair('memes lots', null, null, ['piece', 2.0, 3.0, null], ['piece', 2.6, 3.0, null]);
        $partly = $this->pair('nombre inconnu', null, null, ['piece', 2.0, 1.0, null], ['piece', 2.6, 3.0, null], ['piece', 0.5, null, null]);
        $this->ready();
        self::assertSame([['Kaufland', '0,87 € / pièce', true], ['Auchan', '2,00 € / pièce', true]], $this->card($type));
        // Meme nombre d'unites: les prix se lisent tels que vendus.
        self::assertSame([['Auchan', '2,00 € / pièce', true], ['Kaufland', '2,60 € / pièce', true]], $this->card($same));
        self::assertSame([['Kaufland', '0,87 € / pièce', true], ['Auchan', '2,00 € / pièce', true]], array_slice($this->card($partly), 0, 2));

        // Les courbes suivent la meme unite.
        $entry = $this->get(CourseCatalog::class)->entry($this->user, 'g' . $type->getPublicId());
        $history = $this->get(CourseCatalog::class)->history($this->user, $entry);
        self::assertSame([0, 2], [$history['skipped'], $history['points']]);
        $products = array_map(fn (array $article): CourseProduct => $article['product'], $entry['articles']);
        self::assertSame(0, $this->get(CourseProductPriceAnalyticsService::class)->evolutionByChain($this->user, $products, $entry)['skipped']);
    }

    public function testTheCheapestOfTwoOffersOfDifferentCountsIsTheCheapestByTheUnit(): void
    {
        $type = $this->pair('offres', null, null, ['piece', 5.0, 1.0, null], ['piece', 6.0, 1.0, null]);
        $product = $this->f->articles['offres 0'];
        foreach ([[2.6, 3.0], [2.0, 1.0]] as [$price, $count]) {
            $this->manager->persist((new \App\Entity\CourseOffer())->setUser($this->user)->setProduct($product)->setStore($this->f->stores['auchan'])->setUnitPrice($price)->setUnit('piece')->setUnitCount($count)->setStartsOn(new \DateTime('-1 day'))->setEndsOn(new \DateTime('+5 days')));
        }
        $this->ready();
        self::assertSame(['Auchan', '0,87 € / pièce', true], $this->card($type)[0]);
    }

    public function testAPriceByWeightIsNeverRankedWithAPriceByPiece(): void
    {
        $article = $this->f->articles['fromage'] = $this->f->article('FROMAGE', $this->f->category('Épicerie salée'), $this->f->type('Fromage', 'kg'));
        $this->f->receipt('auchan', new \DateTime('-3 days'), [['FROMAGE', 'fromage', 3.0]]);
        $this->f->receipt('kehl', new \DateTime('-5 days'), [['FROMAGE', 'fromage', 10.0]])->getLines()->first()->setUnit(CourseProduct::UNIT_KG);
        $this->ready();
        $rows = array_values($this->comparison($article));
        self::assertSame([['Kaufland Kehl', false], ['Auchan Exempleville', true]], array_map(static fn (array $row): array => [$row['storeName'], $row['apart']], $rows));
        $page = self::clean($this->client->request('GET', '/courses/analytics?product=' . $article->getPublicId())->text());
        self::assertMatchesRegularExpression('/3,00 € \/ pièce ?contenu du paquet à compléter : non comparé/u', $page);
        self::assertDoesNotMatchRegularExpression('/10,00 € \/ kg ?soit/u', $page);
        self::assertStringContainsString('Prix au kilo, hors remise.', $page);

        // Compare a l'unite: c'est le prix au poids qui est a part.
        $this->manager->find(CourseProductGroup::class, $article->getGroup()->getId())->setCompare('unit', null);
        $this->ready();
        $rows = array_values($this->comparison($article));
        self::assertSame([['Auchan Exempleville', false], ['Kaufland Kehl', true]], array_map(static fn (array $row): array => [$row['storeName'], $row['apart']], $rows));
        self::assertMatchesRegularExpression('/10,00 € \/ kg ?vendu au poids : non comparé/u', self::clean($this->client->request('GET', '/courses/analytics?product=' . $article->getPublicId())->text()));
    }

    public function testAPriceNamesItsPackInCorrectFrench(): void
    {
        $type = $this->pair('tablettes', 'unit', 'tablette', ['piece', 2.0, 1.0, null], ['piece', 9.0, 6.0, null]);
        $flour = $this->pair('farine', 'kg', null, ['piece', 1.2, null, 1000.0], ['piece', 0.9, null, 500.0]);
        $this->ready();
        $card = self::clean($this->client->request('GET', '/courses/card/g' . $type->getPublicId())->text());
        self::assertStringContainsString('2,00 € la tablette', $card);
        self::assertStringContainsString('9,00 € les 6 tablettes', $card);
        self::assertStringNotContainsString('les 1 ', $card);
        foreach (['/courses/card/g' . $flour->getPublicId(), '/courses/analytics?group=' . $flour->getPublicId()] as $url) {
            self::assertStringContainsString('1,20 € les 1 000 g', self::clean($this->client->request('GET', $url)->text()));
        }
        foreach ($this->manager->find(CourseProductGroup::class, $flour->getId()) !== null ? $this->manager->getRepository(CourseProduct::class)->findBy(['group' => $flour->getId(), 'packageQuantity' => 1000.0]) : [] as $product) {
            $product->setPackageQuantity(1.0)->setContentUnit('kg');
        }
        $this->ready();
        $card = self::clean($this->client->request('GET', '/courses/card/g' . $flour->getPublicId())->text());
        self::assertStringContainsString('1,20 € le kg', $card);
        self::assertStringNotContainsString('les 1 ', $card);
    }

    /** Un prix de vente sous dix centimes garde ses decimales sur chaque ecran, comme le prix a l'unite a cote. */
    public function testATinyPriceKeepsItsDecimals(): void
    {
        $spice = $this->pair('epice', 'kg', null, ['g', 0.0125, null, null], ['g', 0.0135, null, null]);
        $screw = $this->pair('vis', 'unit', null, ['piece', 0.045, 1.0, null], ['piece', 0.055, 1.0, null]);
        $this->ready();
        $catalog = $this->get(CourseCatalog::class);
        $sold = fn (CourseProductGroup $type): array => array_map(static fn (array $row): string => self::clean($row['sold']), $catalog->chainPrices($this->user, $catalog->entry($this->user, 'g' . $type->getPublicId())));
        self::assertSame(['0,0125 € / g', '0,0135 € / g'], $sold($spice));
        self::assertSame(['0,045 €', '0,055 €'], $sold($screw));
        foreach (['/courses/card/g' . $screw->getPublicId(), '/courses/analytics?group=' . $screw->getPublicId(), '/courses/analytics?product=' . $this->f->articles['vis 0']->getPublicId()] as $url) {
            $text = self::clean($this->client->request('GET', $url)->text());
            self::assertStringContainsString('0,045 €', $text, $url);
            self::assertDoesNotMatchRegularExpression('/0,0450 €|0,05 € \/ pièce/u', $text, $url);
        }
    }

    /** Releve de prix en Excel: le texte garde les decimales d'un petit prix, la case reste un nombre. */
    public function testThePriceSurveyWritesATinyPriceLikeTheScreens(): void
    {
        $price = ['promo' => 0.035, 'unitPrice' => 0.045, 'unit' => 'piece', 'until' => null, 'date' => new \DateTime('2026-12-01'), 'source' => 'ticket', 'content' => null, 'count' => 1.0];
        $old = CoursePriceSurveyBuilder::old($price, ['compareUnit' => 'unit', 'compareLabel' => 'vis']);
        self::assertSame(['0,035 € / vis', 'PROMO (normal 0,045 €)'], array_map(self::clean(...), array_slice($old['lines'], 1)));
        self::assertSame(0.035, $old['price']);
    }

    /** Une reference de photo qui n'est pas un identifiant ne donne ni image ni erreur, pour un type, un article ou une enseigne. */
    public function testAnUnreadablePictureReferenceShowsNoPicture(): void
    {
        $type = $this->pair('photo', 'kg', null, ['piece', 2.0, null, 500.0], ['piece', 2.6, null, 500.0])->setPictureRef('photo-type.jpg');
        $product = $this->f->articles['photo 0']->setPictureRef('photo-article.jpg');
        $this->manager->flush();
        $this->client->request('GET', '/courses/stores');
        $chains = $this->manager->getRepository(CourseChain::class)->findAll();
        self::assertNotSame([], $chains);
        foreach ($chains as $chain) {
            $chain->setPictureRef('logo.png');
        }
        $this->ready();
        $pages = ['/courses/card/g' . $type->getPublicId(), '/courses/analytics', '/courses/analytics?group=' . $type->getPublicId(), '/courses/analytics?product=' . $product->getPublicId(), '/courses/products/' . $product->getPublicId() . '/edit', '/courses/stores', '/courses/products', '/courses'];
        $wrong = [];
        foreach ($pages as $url) {
            $this->client->request('GET', $url);
            $response = $this->client->getResponse();
            if ($response->getStatusCode() !== 200 || str_contains((string) $response->getContent(), '/courses/pictures/')) {
                $wrong[$url] = $response->getStatusCode();
            }
        }
        self::assertSame([], $wrong);
    }

    public function testADepositIsAddedToThePriceShownBesideIt(): void
    {
        $type = $this->pair('consigne', null, null, ['piece', 2.0, 3.0, null], ['piece', 2.6, 3.0, null]);
        $this->f->articles['consigne 0']->setDeposit(0.75);
        $this->ready();
        $catalog = $this->get(CourseCatalog::class);
        $row = $catalog->chainPrices($this->user, $catalog->entry($this->user, 'g' . $type->getPublicId()))[0];
        self::assertSame(['2,00 € / pièce', '2,75 € / pièce'], [self::clean($row['text']), self::clean($row['withDeposit'])]);
    }

    public function testAnOldPriceIsNamedElsewhereOnlyWithoutARecentOne(): void
    {
        foreach (['LAIT', 'BEURRE', 'MIEL'] as $label) {
            $this->f->articles[$label] = $this->f->article($label, $this->f->category('Épicerie salée'), $this->f->type($label, 'kg'), null, null, null, 500, 'g');
            $this->f->receipt('auchan', new \DateTime('-4 days'), [[$label, $label, 3.0]]);
        }
        // Un prix ancien plus bas et un prix recent; un prix ancien seul; un prix ancien au kilo et un prix recent.
        $this->f->receipt('rastatt', new \DateTime('-400 days'), [['LAIT', 'LAIT', 1.0], ['BEURRE', 'BEURRE', 1.0], ['MIEL', 'MIEL', 1.0]]);
        $this->f->receipt('kehl', new \DateTime('-6 days'), [['LAIT', 'LAIT', 2.0], ['MIEL', 'MIEL', 3.5]]);
        $this->ready();
        $page = $this->client->request('GET', '/courses/stores/' . $this->f->stores['auchan']->getPublicId());
        $said = fn (string $label): string => self::clean($page->filter('tr[data-row-key="' . $this->f->articles[$label]->getPublicId() . '"] td')->last()->text());
        self::assertStringContainsString('4,00 € / kg chez Kaufland Kehl', $said('LAIT'));
        self::assertStringNotContainsString('ancien', $said('LAIT'));
        self::assertStringContainsString('7,00 € / kg chez Kaufland Kehl', $said('MIEL'));
        self::assertStringContainsString('2,00 € / kg chez Kaufland Rastatt', $said('BEURRE'));
        self::assertStringContainsString('relevé le ' . (new \DateTime('-400 days'))->format('d/m/Y') . ' · ancien', $said('BEURRE'));
    }

    /** « Le moins cher » se dit a partir de deux prix comparables, sur la fiche comme dans le tableau « Comparer ». */
    public function testTheCheapestIsNamedFromTwoComparablePrices(): void
    {
        $types = [
            1 => $this->pair('deux prix', 'kg', null, ['piece', 3.0, null, 500.0], ['piece', 2.0, null, 500.0]),
            0 => $this->pair('un seul comparable', 'kg', null, ['piece', 3.0, null, 500.0], ['piece', 2.0, null, null]),
            2 => $this->pair('a egalite', 'kg', null, ['piece', 3.0, null, 500.0], ['piece', 3.0, null, 500.0]),
        ];
        $this->ready();
        foreach ($types as $named => $type) {
            foreach (['/courses/card/g' . $type->getPublicId(), '/courses/analytics/compare?k[]=g' . $type->getPublicId()] as $url) {
                $text = $this->client->xmlHttpRequest('GET', $url)->text();
                self::assertResponseIsSuccessful();
                self::assertSame($named, substr_count($text, '(le moins cher)'), $url);
            }
        }
    }

    /** Le prix d'un paquet, sur une ligne de ticket, dit ce que l'on a pour ce prix. */
    public function testTheTicketLineNamesThePackOfItsPrice(): void
    {
        $this->pair('lots', null, null, ['piece', 2.0, 1.0, null], ['piece', 2.6, 3.0, null]);
        $this->pair('kilo', 'kg', null, ['piece', 2.6, 3.0, null], ['piece', 2.0, null, null]);
        $this->pair('oeufs', 'unit', 'œuf', ['piece', 1.8, 6.0, null], ['piece', 1.5, null, 500.0]);
        $this->manager->flush();
        $said = fn (string $key, float $price): string => self::clean(explode(' — ', $this->get(CourseLineInsight::class)->describe($this->user, $this->f->articles[$key], 'LIGNE', 'piece', $price)['tracking'])[1]);
        self::assertSame(['2,60 € les 3 pièces', '2,00 € / pièce'], [$said('lots 1', 2.6), $said('lots 0', 2.0)]);
        self::assertStringStartsWith('2,60 € les 3 pièces (prix au kilo non calculable', $said('kilo 0', 2.6));
        self::assertStringStartsWith('2,00 € / pièce (prix au kilo non calculable', $said('kilo 1', 2.0));
        self::assertSame('0,30 € / œuf', $said('oeufs 0', 1.8));
        self::assertStringStartsWith('1,50 € les 500 g (prix à l\'unité non calculable', $said('oeufs 1', 1.5));
    }

    /** Un article sans type range parmi les prix a verifier: la page ne le dit pas d'un type. */
    public function testAnArticleWithoutATypeIsNotGivenOneAmongThePricesToCheck(): void
    {
        $this->f->articles['seul'] = $this->f->article('SIROP SEUL', $this->f->category('Boissons'), null, null, null, null, 1000, 'ml');
        foreach ([90, 60, 30, 3] as $days) {
            $this->f->receipt('auchan', new \DateTime('-' . $days . ' days'), [['SIROP SEUL', 'seul', 9.0]]);
        }
        $this->f->receipt('kehl', new \DateTime('-5 days'), [['SIROP SEUL', 'seul', 1.0]]);
        $this->ready();
        $row = $this->client->request('GET', '/courses/complete/prices')->filter('[data-row-key="' . $this->f->articles['seul']->getPublicId() . '"]');
        self::assertCount(1, $row);
        self::assertStringNotContainsString('Type SIROP', self::clean($row->text()));
        self::assertStringContainsString('Sans type de produit', self::clean($row->text()));
    }

    /**
     * Un type dont un article est vendu chez Auchan, l'autre chez Kaufland (et le dernier dans un second magasin
     * Kaufland).
     *
     * @param array{0: string, 1: float, 2: ?float, 3: ?float} ...$packs
     */
    private function pair(string $name, ?string $unit, ?string $label, array ...$packs): CourseProductGroup
    {
        $type = $this->f->type($name, 'kg')->setCompare($unit, $label);
        foreach ($packs as $index => [$sold, $price, $count, $grams]) {
            $key = $name . ' ' . $index;
            $this->f->articles[$key] = $this->f->article(mb_strtoupper($key), $this->f->category('Épicerie salée'), $type, null, null, $count, $grams, 'g')->setDefaultUnit($sold);
            $this->f->receipt(['auchan', 'kehl', 'rastatt'][$index], new \DateTime('-' . (3 + $index) . ' days'), [[mb_strtoupper($key), $key, $price]])->getLines()->first()->setUnit($sold);
        }

        return $type;
    }

    /** @return list<array{0: string, 1: string, 2: bool}> enseigne, prix ecrit, compare ou non */
    private function card(CourseProductGroup $type): array
    {
        $catalog = $this->get(CourseCatalog::class);

        return array_map(static fn (array $row): array => [$row['chain']['name'], self::clean($row['text']), $row['comparable']], $catalog->chainPrices($this->user, $catalog->entry($this->user, 'g' . $type->getPublicId()) ?? []));
    }

    /** @return array<string, array<string, mixed>> */
    private function comparison(CourseProduct $product): array
    {
        return $this->get(CourseProductPriceAnalyticsService::class)->latestPricesByStore($this->user, $this->manager->find(CourseProduct::class, $product->getId()));
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text));
    }

    private function ready(): void
    {
        $this->manager->flush();
        $this->get(CoursePriceObservationWriter::class)->rebuild((int) $this->user->getId());
        $this->manager->clear();
        $this->user = $this->manager->find(User::class, $this->user->getId());
        $this->get(CoursePriceBook::class)->reset();
        $this->get(CourseCatalog::class)->reset();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function get(string $class): object
    {
        return static::getContainer()->get($class);
    }
}
