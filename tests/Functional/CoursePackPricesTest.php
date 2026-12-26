<?php

namespace App\Tests\Functional;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CoursePriceAlerts;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CourseReceiptPriceCheck;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Un meme article vendu en paquets de contenus differents: ses prix se comparent au kilo, au litre ou a l'unite, jamais
 * au prix du paquet, et les deux contenus sont ecrits.
 *
 * Page Comparer: un graphique par unite.
 */
final class CoursePackPricesTest extends WebTestCase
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
        $this->user = (new User())->setUsername('paquets')->setPassword('test-password')->setEmail('paquets@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->f = new ReceiptReviewFixture($this->manager, $this->get(BankEncryptionService::class), $this->get(CourseCategorySeeder::class), $this->user);
        // Seuls les articles de chaque test comptent.
        foreach ($this->f->articles as $article) {
            $article->archive();
        }
        $this->client->loginUser($this->user);
    }

    public function testTheSamePricePerKiloInTwoPackSizesIsNoAlert(): void
    {
        $this->bag('CHIPS', 1.5, 3.0, 300);
        self::assertSame([], $this->alerts(), '1,50 € les 150 g et 3,00 € les 300 g: 10 € le kilo des deux cotes.');
        self::assertCount(0, $this->analytics()->priceChanges($this->user));
    }

    public function testABiggerPackAfterAMergeIsNoRise(): void
    {
        // Les deux premiers achats gardent les 150 g de la fiche reunie; le dernier suit les 300 g de la fiche.
        $product = $this->article('bag', 'CHIPS', $this->f->type('Chips', 'kg'), 300);
        foreach ([[40, 1.5, true], [20, 1.5, true], [3, 3.0, false]] as [$days, $price, $merged]) {
            $line = $this->f->receipt('auchan', new \DateTime('-' . $days . ' days'), [['CHIPS', 'bag', $price]])->getLines()->first();
            if ($merged) {
                $line->setKeptContent(150, 'g');
            }
        }
        $this->ready();
        self::assertSame([], $this->alerts());
        self::assertCount(0, $this->analytics()->priceChanges($this->user));
        self::assertCount(3, $this->analytics()->evolutionByChain($this->user, [$this->find($product)])['series'][0]['points']);
    }

    public function testARiseBetweenTwoPackSizesIsPerKiloAndWritesBothContents(): void
    {
        $this->bag('CHIPS', 1.5, 4.5, 300);
        $rise = array_column($this->alerts(), null, 'kind')['rise'];
        self::assertSame(50.0, $rise['percent']);
        self::assertStringContainsString('10,00 €', $rise['detail']);
        self::assertStringContainsString('15,00 €', $rise['detail']);
        self::assertStringContainsString('(prix ramené au kilo ; contenus : « 150 g » puis « 300 g »)', $rise['detail']);

        $table = $this->client->request('GET', '/courses/analytics')->text();
        self::assertStringContainsString('paquet de 150 g, Auchan Exempleville', $table);
        self::assertStringContainsString('paquet de 300 g, Auchan Exempleville', $table);
    }

    public function testPacksCountedInUnitsCompareByTheUnit(): void
    {
        $eggs = $this->article('eggs', 'OEUFS', $this->f->type('Œufs', 'unit', 'œuf'));
        foreach ([[40, 6, 1.8], [20, 6, 1.8], [3, 12, 4.8]] as [$days, $count, $price]) {
            $this->f->receipt('auchan', new \DateTime('-' . $days . ' days'), [['OEUFS', 'eggs', $price]])->getLines()->first()->setUnitCount($count);
        }
        $this->ready();
        $rise = array_column($this->alerts(), null, 'kind')['rise'];
        self::assertSame(33.3, $rise['percent']);
        self::assertStringContainsString('0,30 € / œuf → 0,40 € / œuf', $rise['detail']);
        self::assertStringContainsString('(prix ramené par œuf ; contenus : « 6 œufs » puis « 12 œufs »)', $rise['detail']);

        $chart = $this->analytics()->evolutionByChain($this->user, [$this->find($eggs)]);
        self::assertSame(['œuf', [0.3, 0.3, 0.4], 0], [$chart['unitLabel'], array_column($chart['series'][0]['points'], 'y'), $chart['skipped']]);
    }

    public function testAPackThatCannotBeBroughtBackIsNeitherComparedNorAlarming(): void
    {
        // Deux nombres d'unites connus, l'un d'eux sans unite de comparaison commune avec un achat au poids.
        $soap = $this->article('soap', 'SAVON', $this->f->type('Savon', 'kg'));
        $this->f->receipt('auchan', new \DateTime('-20 days'), [['SAVON', 'soap', 2.0]])->getLines()->first()->setContent(200, 'g');
        $this->f->receipt('kehl', new \DateTime('-10 days'), [['SAVON', 'soap', 2.0]])->getLines()->first()->setContent(500, 'ml');
        $this->f->receipt('rastatt', new \DateTime('-5 days'), [['SAVON', 'soap', 3.0]])->getLines()->first()->setContent(200, 'g');
        $this->ready();
        $latest = $this->analytics()->latestPricesByStore($this->user, $this->find($soap));
        self::assertSame(['Auchan Exempleville' => false, 'Kaufland Rastatt' => false, 'Kaufland Kehl' => true], array_column($latest, 'apart', 'storeName'));
        $page = $this->client->request('GET', '/courses/analytics?product=' . $soap->getPublicId())->text();
        self::assertStringContainsString('paquet de 200 g, soit 10,00 € / kg', $page);
        self::assertStringContainsString('1 achat hors du graphique : son prix ne se ramène pas au kilo', $page);
        self::assertStringContainsString('non comparé', $page);
    }

    public function testTheBasketTakesTheTwoShopsSharingTheMostArticles(): void
    {
        // Deux magasins ont chacun le plus d'articles vendus aussi ailleurs, mais aucun en commun.
        $type = $this->f->type('Conserves', 'kg');
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $key) {
            $this->article($key, 'CONSERVE ' . strtoupper($key), $type, 400);
        }
        $lines = static fn (string ...$keys): array => array_map(static fn (string $key): array => ['CONSERVE ' . strtoupper($key), $key, 1.0], $keys);
        foreach (['lidl', 'aldi'] as $key) {
            $this->f->stores[$key] = $this->store($key);
        }
        $this->f->receipt('auchan', new \DateTime('-9 days'), $lines('a', 'b', 'c'));
        $this->f->receipt('kehl', new \DateTime('-8 days'), $lines('d', 'e', 'f'));
        $this->f->receipt('rastatt', new \DateTime('-7 days'), $lines('a', 'b'));
        $this->f->receipt('lidl', new \DateTime('-6 days'), $lines('c', 'd'));
        $this->f->receipt('aldi', new \DateTime('-5 days'), $lines('e', 'f'));
        $this->ready();
        $basket = $this->analytics()->basketByStore($this->user);
        self::assertCount(2, $basket['stores']);
        self::assertCount(2, $basket['products'], 'Deux magasins qui ne partagent aucun article ne donnent pas un panier vide.');
        self::assertStringNotContainsString('Il faut au moins un article', $this->client->request('GET', '/courses/analytics')->text());
    }

    public function testTheBasketCountsTheSameQuantityAndWritesBothPacks(): void
    {
        $this->article('rice', 'RIZ', $this->f->type('Riz', 'kg'));
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['RIZ 500G', 'rice', 1.0]]);
        $this->f->receipt('kehl', new \DateTime('-8 days'), [['RIZ 1KG', 'rice', 1.8]]);
        $this->ready();
        $basket = $this->analytics()->basketByStore($this->user);
        self::assertEquals(['Auchan Exempleville' => 1.0, 'Kaufland Kehl' => 0.9], array_column($basket['stores'], 'total', 'storeName'));
        self::assertSame('500 g', $basket['products'][0]['size']);
        $page = $this->client->request('GET', '/courses/analytics')->text();
        self::assertStringContainsString('compté pour 500 g dans chaque magasin', $page);
        self::assertStringContainsString('paquet de 1 kg : 1,80 €, soit 1,80 € / kg', $page);
        self::assertStringContainsString('paquet de 500 g : 1,00 €, soit 2,00 € / kg', $page);
    }

    public function testTheStorePageAndTheReceiptNeverCompareTwoDifferentPacksAtThePackPrice(): void
    {
        $eggs = $this->article('eggs', 'OEUFS', $this->f->type('Œufs', 'unit', 'œuf'));
        $eggs->setUnitCount(6);
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['OEUFS', 'eggs', 1.8]]);
        $this->f->receipt('kehl', new \DateTime('-8 days'), [['OEUFS X12', 'eggs', 3.0]]);
        $this->ready();
        $row = array_column($this->analytics()->storeCatalog($this->user, $this->f->stores['auchan']), null, 'name')['OEUFS'] ?? $this->analytics()->storeCatalog($this->user, $this->f->stores['auchan'])[0];
        foreach ($this->analytics()->storeCatalog($this->user, $this->f->stores['auchan']) as $one) {
            $row = $one['product']->getId() === $eggs->getId() ? $one : $row;
        }
        self::assertSame(['0,25 € / œuf', ['6 œufs', '12 œufs']], [$row['elsewhere']['text'], $row['elsewhere']['sizes']]);
        self::assertStringContainsString('paquet de 6 œufs ici, de 12 œufs là-bas', $this->client->request('GET', '/courses/stores/' . $this->f->stores['auchan']->getPublicId())->text());

        // Le dernier achat portait 12 oeufs: une boite de 6 a 1,80 € se compare a lui par oeuf (0,30 € contre 0,25 €).
        $check = $this->get(CourseReceiptPriceCheck::class)->check($this->user, $this->find($eggs), 1.8, CourseProduct::UNIT_PIECE, 'OEUFS');
        self::assertSame([true, false, '0.25', 'œuf', 1.2], [$check['known'], $check['alert'], $check['last'] ?? null, $check['unit'] ?? null, $check['ratio'] ?? null]);
    }

    public function testComparerDrawsOneChartPerUnitAndSaysWhyATypeIsMissing(): void
    {
        $keys = [];
        foreach ([['Lentilles', 'kg', null, 'LENTILLES 500G'], ['Sirop', 'l', null, 'SIROP 1L'], ['Rouleaux', 'unit', 'rouleau', 'ROULEAUX'], ['Sel', 'kg', null, 'SEL']] as [$name, $unit, $label, $ticket]) {
            $type = $this->f->type($name, $unit, $label);
            $this->article($name, $ticket, $type);
            $this->f->receipt('auchan', new \DateTime('-9 days'), [[$ticket, $name, 2.0]]);
            $keys[] = $type;
        }
        $this->ready();
        $crawler = $this->client->request('GET', '/courses/analytics/compare?' . http_build_query(['k' => array_map(static fn (CourseProductGroup $type): string => 'g' . $type->getPublicId(), $keys)]), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Évolution du prix par kilo : Lentilles', 'Évolution du prix par litre : Sirop'], $crawler->filter('[data-compare-chart] h2')->each(static fn ($title): string => trim($title->text())));
        self::assertStringNotContainsString('Hors du graphique', $crawler->text());
        self::assertStringContainsString('Rouleaux', $crawler->filter('[data-compare-apart]')->text());
        self::assertStringContainsString('Sel', $crawler->filter('[data-compare-apart]')->text());
    }

    public function testEveryScreenComparesInTheUnitOfTheType(): void
    {
        // 0,80 € la tablette et 8,00 € le kilo ici; 0,60 € la tablette et 12,00 € le kilo ailleurs.
        $bar = $this->bars(3, 300, 0.60, 1, 50);
        $alert = $this->elsewhere();
        self::assertSame(25.0, $alert['percent'] ?? null);
        self::assertStringContainsString('0,60 € / tablette', $alert['detail']);
        self::assertStringContainsString('contre 0,80 € / tablette', $alert['detail']);
        self::assertStringContainsString('Contenus : « 1 tablette » et « 3 tablettes ».', $alert['detail']);

        $row = $this->row($bar);
        self::assertSame(['0,60 € / tablette', ['3 tablettes', '1 tablette'], 33.3], [$row['elsewhere']['text'], $row['elsewhere']['sizes'], $row['elsewhere']['percent']]);

        $own = CourseReceiptPriceCheck::own(null, null, 3.0, 300.0, 'g');
        $check = $this->get(CourseReceiptPriceCheck::class)->check($this->user, $this->find($bar), 4.8, CourseProduct::UNIT_PIECE, '', $own);
        self::assertSame(['0.80', 'tablette', 2.0], [$check['last'] ?? null, $check['unit'] ?? null, $check['ratio'] ?? null]);

        $page = $this->client->request('GET', '/courses/analytics?group=' . $this->find($bar)->getGroup()->getPublicId())->text();
        self::assertStringContainsString('0,80 € / tablette', $page);
        self::assertStringNotContainsString('€ / kg', $page);
    }

    public function testATypeComparedByTheUnitFallsBackToTheKiloWhenCountsAreUnknown(): void
    {
        $bar = $this->bars(null, 300, 0.30, null, 50);
        $alert = $this->elsewhere();
        self::assertSame(25.0, $alert['percent'] ?? null);
        self::assertStringContainsString('6,00 € / kg', $alert['detail']);
        self::assertSame('6,00 € / kg', $this->row($bar)['elsewhere']['text']);
    }

    public function testWithoutAUnitNameAnUnknownNumberCountsForOnePieceOnEveryScreen(): void
    {
        $bar = $this->bars(null, 300, 1.8, null, 50, null);
        $alert = $this->elsewhere();
        self::assertSame(25.0, $alert['percent'] ?? null);
        self::assertStringContainsString('1,80 € / pièce', $alert['detail']);
        self::assertSame('1,80 € / pièce', $this->row($bar)['elsewhere']['text']);
        self::assertSame(['Kaufland Kehl', 'Auchan Exempleville'], array_column($this->analytics()->latestPricesByStore($this->user, $this->find($bar)), 'storeName'));
        $basket = $this->analytics()->basketByStore($this->user);
        self::assertEquals(['Kaufland Kehl' => 1.8, 'Auchan Exempleville' => 2.4], array_column($basket['stores'], 'total', 'storeName'));
        $chart = $this->analytics()->evolutionByChain($this->user, [$this->find($bar)]);
        self::assertSame(['pièce', 0], [$chart['unitLabel'], $chart['skipped']]);
        $check = $this->get(CourseReceiptPriceCheck::class)->check($this->user, $this->find($bar), 4.8, CourseProduct::UNIT_PIECE, 'CHOCOLAT');
        self::assertSame(['pièce', 2.0], [$check['unit'] ?? null, $check['ratio'] ?? null]);
    }

    public function testAnUnknownNumberCountedForOnePieceIsSaidOnThePricesToCheck(): void
    {
        $this->bars(null, 300, 2.4, 6, 50, null);
        self::assertNull($this->elsewhere());
        $page = $this->client->request('GET', '/courses/complete/prices');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('nombre d\'unités utilisé : 1 pièce, faute de nombre connu', $page->filter('[data-price-gap]')->text());
    }

    public function testATooLargeGapByTheUnitIsCheckedWithTheNumbersOfUnitsUsed(): void
    {
        $this->bars(3, 300, 0.30, 1, 50);
        self::assertNull($this->elsewhere());
        $page = $this->client->request('GET', '/courses/complete/prices');
        self::assertResponseIsSuccessful();
        $gap = $page->filter('[data-price-gap]')->text();
        self::assertStringContainsString('0,80 € / tablette', $gap);
        self::assertStringContainsString('0,30 € / tablette', $gap);
        self::assertStringContainsString('nombre d\'unités utilisé : 3 tablettes, propre à cet achat', $gap);
    }

    public function testANumberOfUnitsReadOnTheTicketThatContradictsTheArticleAnnouncesNothing(): void
    {
        $eggs = $this->article('eggs', 'OEUFS', $this->f->type('Œufs', 'unit', 'œuf'))->setUnitCount(6);
        foreach ([40, 20, 3] as $days) {
            $this->f->receipt('auchan', new \DateTime('-' . $days . ' days'), [['OEUFS', 'eggs', 1.8]]);
        }
        $this->f->receipt('kehl', new \DateTime('-5 days'), [['OEUFS X12', 'eggs', 2.4]]);
        $this->ready();
        self::assertNull($this->elsewhere());
        $this->find($eggs)->setContentSource('user');
        $this->ready();
        self::assertSame(33.3, $this->elsewhere()['percent'] ?? null);
    }

    public function testAnOfferIsTheChainPriceOnTheArticleAsOnItsType(): void
    {
        $chips = $this->article('chips', 'CHIPS', $this->f->type('Chips', 'kg'), 200);
        $this->f->receipt('rastatt', new \DateTime('-30 days'), [['CHIPS', 'chips', 2.0]]);
        $this->f->receipt('kehl', new \DateTime('-2 days'), [['CHIPS', 'chips', 2.0]]);
        foreach (['rastatt' => 1.2, 'kehl' => 1.6] as $store => $price) {
            $this->manager->persist((new \App\Entity\CourseOffer())->setUser($this->user)->setProduct($chips)->setStore($this->f->stores[$store])->setUnitPrice($price)->setUnit('piece')->setStartsOn(new \DateTime('-' . ($store === 'kehl' ? 1 : 5) . ' days'))->setEndsOn(new \DateTime('+5 days')));
        }
        $this->ready();
        $data = $this->get(CourseCatalog::class)->clientData($this->user, true);
        $tile = array_values(array_filter($data['items'], static fn (array $item): bool => $item['name'] === 'Chips'))[0];
        self::assertCount(1, $tile['chains']);
        self::assertSame('6,00 € / kg', $tile['chains'][0]['t']);
        self::assertSame(['1,20 € / pièce', '6,00 € / kg'], [$tile['articles'][0]['chains'][0]['s'], $tile['articles'][0]['chains'][0]['t']]);
        $said = 'Offre jusqu\'au ' . (new \DateTime('+5 days'))->format('d/m/Y');
        self::assertSame([$said, $said], [$tile['chains'][0]['w'], $tile['articles'][0]['chains'][0]['w']]);
        $page = $this->client->request('GET', '/courses/analytics?group=' . $this->find($chips)->getGroup()->getPublicId());
        self::assertSame(['6,00 € / kg'], $page->filter('[data-type-price] [data-price]')->each(static fn (\Symfony\Component\DomCrawler\Crawler $price): string => $price->text()));
        self::assertStringContainsString('1,20', json_encode($this->get(\App\Service\Course\CourseArticlePicker::class)->data($this->user), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function testTheTileOfATypeSaysWhereItsPriceComesFromAndOfWhichArticle(): void
    {
        $type = $this->f->type('Chips', 'kg');
        $brand = $this->article('brand', 'CHIPS MARQUE', $type, 200);
        $plain = $this->article('plain', 'CHIPS SIMPLES', $type, 200);
        $this->f->receipt('kehl', $bought = new \DateTime('-2 days'), [['CHIPS MARQUE', 'brand', 2.0], ['CHIPS SIMPLES', 'plain', 1.0]]);
        $this->manager->persist((new \App\Entity\CourseOffer())->setUser($this->user)->setProduct($brand)->setStore($this->f->stores['kehl'])->setUnitPrice(1.6)->setUnit('piece')->setStartsOn(new \DateTime('-1 day'))->setEndsOn($until = new \DateTime('+5 days')));
        $this->ready();
        $tile = array_values(array_filter($this->get(CourseCatalog::class)->clientData($this->user, true)['items'], static fn (array $item): bool => $item['name'] === 'Chips'))[0];
        $articles = array_column($tile['articles'], null, 'id');
        // Le type garde son prix le plus bas, un ticket ici; la tuile de l'article en offre montre son offre.
        self::assertSame(['5,00 € / kg', 'Ticket du ' . $bought->format('d/m/Y') . ' · ' . $articles[$plain->getPublicId()]['name']], [$tile['chains'][0]['t'], $tile['chains'][0]['w']]);
        self::assertSame('Offre jusqu\'au ' . $until->format('d/m/Y'), $articles[$brand->getPublicId()]['chains'][0]['w']);
        self::assertSame('Ticket du ' . $bought->format('d/m/Y'), $articles[$plain->getPublicId()]['chains'][0]['w']);
    }

    /** Trois achats a 2,40 € au magasin d'habitude, un achat ailleurs a $price. */
    private function bars(?float $count, float $grams, float $price, ?float $otherCount, float $otherGrams, ?string $unitName = 'tablette'): CourseProduct
    {
        $bar = $this->article('bar', 'CHOCOLAT', $this->f->type('Chocolat', 'unit', $unitName));
        foreach ([40, 20, 3] as $days) {
            $this->f->receipt('auchan', new \DateTime('-' . $days . ' days'), [['CHOCOLAT', 'bar', 2.4]])->getLines()->first()->setKeptContent($grams, 'g')->setUnitCount($count);
        }
        $this->f->receipt('kehl', new \DateTime('-5 days'), [['CHOCOLAT', 'bar', $price]])->getLines()->first()->setKeptContent($otherGrams, 'g')->setUnitCount($otherCount);
        $this->ready();

        return $bar;
    }

    /** @return array<string, mixed>|null l'alerte « moins cher ailleurs » */
    private function elsewhere(): ?array
    {
        return array_column($this->get(CoursePriceAlerts::class)->forUser($this->user), null, 'kind')['elsewhere'] ?? null;
    }

    /** @return array<string, mixed> la ligne de l'article sur la page de son magasin d'habitude */
    private function row(CourseProduct $product): array
    {
        $store = $this->manager->find(\App\Entity\CourseStore::class, $this->f->stores['auchan']->getId());

        return array_values(array_filter($this->analytics()->storeCatalog($this->user, $store), static fn (array $row): bool => $row['product']->getId() === $product->getId()))[0];
    }

    /** Un article achete trois fois au meme magasin: deux paquets de 150 g, puis un paquet de $grams. */
    private function bag(string $label, float $before, float $after, float $grams): CourseProduct
    {
        $product = $this->article('bag', $label, $this->f->type('Chips', 'kg'), 150);
        $this->f->receipt('auchan', new \DateTime('-40 days'), [[$label, 'bag', $before]]);
        $this->f->receipt('auchan', new \DateTime('-20 days'), [[$label, 'bag', $before]]);
        $this->f->receipt('auchan', new \DateTime('-3 days'), [[$label, 'bag', $after]])->getLines()->first()->setContent($grams, 'g');
        $this->ready();

        return $product;
    }

    /** @return list<array<string, mixed>> hausses et baisses */
    private function alerts(): array
    {
        return array_values(array_filter($this->get(CoursePriceAlerts::class)->forUser($this->user), static fn (array $alert): bool => in_array($alert['kind'], ['rise', 'drop'], true)));
    }

    private function article(string $key, string $label, CourseProductGroup $type, ?float $grams = null): CourseProduct
    {
        return $this->f->articles[$key] = $this->f->article($label, $this->f->category('Épicerie salée'), $type, null, null, null, $grams, 'g');
    }

    private function store(string $name): \App\Entity\CourseStore
    {
        $store = (new \App\Entity\CourseStore())->setUser($this->user)->setEncryptedName((string) $this->get(BankEncryptionService::class)->encrypt($name))->setChain($name)->setCountry('FR')->setUsual(true);
        $this->manager->persist($store);

        return $store;
    }

    private function find(CourseProduct $product): CourseProduct
    {
        return $this->manager->find(CourseProduct::class, $product->getId());
    }

    private function analytics(): CourseProductPriceAnalyticsService
    {
        return $this->get(CourseProductPriceAnalyticsService::class);
    }

    private function ready(): void
    {
        $this->manager->flush();
        $this->get(\App\Service\Course\CoursePriceObservationWriter::class)->rebuild((int) $this->user->getId());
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
