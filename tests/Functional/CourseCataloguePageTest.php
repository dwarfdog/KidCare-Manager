<?php

namespace App\Tests\Functional;

use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use App\Tests\Support\Readable;

/**
 * Catalogue par type ou au detail, recherche (ce que chaque liste donne a chercher) et retour a la liste apres une
 * modification: l'adresse de retour garde ses filtres et designe le produit touche.
 *
 * Tout est invente.
 */
final class CourseCataloguePageTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private CatalogueFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('catalogue')->setEmail('catalogue@example.test')->setEmailVerified(true)->setPassword('x');
        $this->entityManager->persist($this->user);
        $this->entityManager->flush();
        $this->fixture = new CatalogueFixture($this->entityManager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $this->user, 60);
        $this->client->loginUser($this->user);
    }

    public function testTheCatalogueCarriesEachArticleWithItsOwnPricesAndSearchTexts(): void
    {
        $crawler = $this->client->request('GET', '/courses/products');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('types de produit pour 71 articles', $crawler->filter('main, body')->text());
        self::assertStringNotContainsString('usuel', $crawler->filter('h1')->closest('div')->text());
        $items = array_column($this->config($crawler)['catalog']['items'], null, 'name');
        $articles = array_column($items['Mimolette']['articles'], null, 'label');
        // Le prix de cet article dans chaque enseigne: tel que vendu, puis ramene au kilo.
        self::assertSame([['Lidl', '3,20 € / pièce', '16,00 € / kg'], ['Auchan', '3,60 € / pièce', '18,00 € / kg']], array_map(static fn (array $chain): array => [ucfirst($chain['k']), $chain['s'], $chain['t']], $articles['MIMOLETTE VIEILLE']['chains']));
        self::assertSame([['Auchan', '2,10 € / pièce', '14,00 € / kg']], array_map(static fn (array $chain): array => [ucfirst($chain['k']), $chain['s'], $chain['t']], $articles['MIMO RAP 150']['chains']));
        self::assertTrue($items['Farine de blé']['articles'][0]['missing']);
        // Nom allemand et code-barres se cherchent aussi.
        self::assertStringContainsString('Fettarme Vollmilch', implode(' ', $items['Lait demi-écrémé']['aliases']));
        self::assertStringContainsString('3017620422003', implode(' ', $items['Pâte à tartiner']['aliases']));

        // « Mes courses » ne s'alourdit pas: les prix par article restent au catalogue.
        $items = array_column($this->config($this->client->request('GET', '/courses'))['catalog']['items'], null, 'name');
        self::assertArrayNotHasKey('chains', $items['Mimolette']['articles'][0]);
        self::assertArrayNotHasKey('extra', $items['Mimolette']['articles'][0]);
    }

    public function testFamiliesAndSubcategoriesAreInAlphabeticalOrderWithCatchAllsLast(): void
    {
        $families = $this->config($this->client->request('GET', '/courses/products'))['catalog']['families'];
        self::assertSame('Autres', $families[array_key_last($families)]['name']);
        $dairy = array_column($families, null, 'name')['Crèmerie & Produits laitiers'];
        self::assertSame(['Crème & Beurre', 'Fromages', 'Lait'], array_column($dairy['subs'], 'name'));
    }

    public function testTheDetailedListCarriesEveryProductAndRendersTheAskedPage(): void
    {
        $crawler = $this->client->request('GET', '/courses/products/detail?page=2');
        self::assertResponseIsSuccessful();
        $index = json_decode($crawler->filter('[data-course-detail-target="index"]')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(71, $index);
        self::assertCount(21, $crawler->filter('tbody tr'));
        $row = array_column($index, null, 'name')['MIMO RAP 150'];
        self::assertSame(['Mimolette', 'Président · râpée', 'Crèmerie & Produits laitiers', '150 g', 1], [$row['type'], $row['marks'], $row['family'], $row['pack'], $row['purchases']]);
        // Sans JavaScript, la recherche du serveur regarde les memes textes.
        self::assertCount(1, $this->client->request('GET', '/courses/products/detail?q=vollmilch')->filter('tbody tr'));
    }

    public function testEditingFromAListReturnsToItsFiltersOnTheProduct(): void
    {
        $product = $this->fixture->articles['mimolette'];
        $key = 'g' . $this->fixture->types['Mimolette']->getPublicId();
        $list = '/courses/products/detail?q=mimo&page=1';
        $crawler = $this->client->request('GET', '/courses/products/' . $product->getPublicId() . '/edit?back=' . rawurlencode($list));
        // « Annuler » ramene aussi au produit.
        self::assertSame($list . '&focus=' . $product->getPublicId() . '.' . $key, $crawler->selectLink('Annuler')->attr('href'));
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        self::assertResponseRedirects($list . '&focus=' . $product->getPublicId() . '.' . $key);

        // Un « focus » deja dans l'adresse est remplace, pas ajoute; une fiche n'est pas une liste: son adresse reste
        // telle quelle.
        $this->client->submit($this->client->request('GET', '/courses/products/' . $product->getPublicId() . '/edit?back=' . rawurlencode('/courses/products?focus=ancien'))->selectButton('Enregistrer')->form());
        self::assertResponseRedirects('/courses/products?focus=' . $product->getPublicId() . '.' . $key);
        $this->client->submit($this->client->request('GET', '/courses/products/' . $product->getPublicId() . '/edit?back=/courses/card/' . $key)->selectButton('Enregistrer')->form());
        self::assertResponseRedirects('/courses/card/' . $key);
        // Une adresse d'ailleurs n'est jamais suivie.
        $this->client->submit($this->client->request('GET', '/courses/products/' . $product->getPublicId() . '/edit?back=//ailleurs.test/courses/products')->selectButton('Enregistrer')->form());
        self::assertResponseRedirects('/courses/products');
    }

    public function testCreatingMergingAndDeletingReturnToTheList(): void
    {
        $crawler = $this->client->request('GET', '/courses/products/new?back=' . rawurlencode('/courses/products/detail?cat=Autres'));
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['course_product[name]'] = 'NOUVEAU PRODUIT';
        $this->client->submit($form);
        $created = null;
        foreach (static::getContainer()->get(CourseProductRepository::class)->findBy([], ['id' => 'DESC'], 1) as $product) {
            $created = $product->getPublicId();
        }
        self::assertResponseRedirects('/courses/products/detail?cat=Autres&focus=' . $created . '.p' . $created);

        // Fusion: retour sur le produit garde; sans adresse de retour, la page de ses prix.
        [$source, $target] = [$this->fixture->articles['mimolette-rapee'], $this->fixture->articles['mimolette']];
        $page = $this->client->request('GET', '/courses/products/' . $source->getPublicId() . '/edit?back=' . rawurlencode('/courses/products/detail?q=mimo'));
        self::assertStringContainsString('Isigny', (string) $page->filter('#merge-target option[value="' . $target->getPublicId() . '"]')->attr('data-search'));
        $form = $page->filter('form[action$="/merge"]')->form();
        $form['target'] = $target->getPublicId();
        $this->client->submit($form);
        // Deux contenus differents: la page revient avec la demande de confirmation, et garde l'adresse de retour.
        $confirm = $this->client->followRedirect();
        $form = $confirm->filter('form[action$="/merge"]')->form();
        $this->client->submit($form, ['confirm_contents' => $target->getPublicId()]);
        self::assertResponseRedirects('/courses/products/detail?q=mimo&focus=' . $target->getPublicId() . '.g' . $this->fixture->types['Mimolette']->getPublicId());

        // Suppression depuis la liste: l'adresse designe le produit parti et la fiche ou il etait (la page va au
        // suivant).
        $gone = $this->fixture->articles['emmental'];
        $key = 'g' . $this->fixture->types['Emmental']->getPublicId();
        $delete = $this->client->request('GET', '/courses/products/detail?q=emmental')->filter('form[action="/courses/products/' . $gone->getPublicId() . '/delete"]')->form();
        $this->client->submit($delete);
        self::assertResponseRedirects('/courses/products/detail?q=emmental&focus=' . $gone->getPublicId() . '.' . $key);
        self::assertSame(1, $this->entityManager->getRepository(CourseReceiptLine::class)->count(['product' => $gone->getId()]));
    }

    public function testCompletingKeepsPageSearchAndSortAndServesRowsOfOtherPages(): void
    {
        $crawler = $this->client->request('GET', '/courses/complete');
        $index = json_decode($crawler->filter('[data-row-search-target="index"]')->text(), true, 512, JSON_THROW_ON_ERROR);
        $flour = $this->fixture->articles['farine']->getPublicId();
        self::assertContains($flour, array_column($index, 'key'));
        $rows = $this->client->xmlHttpRequest('GET', '/courses/complete?ids=' . $flour . ',inconnu');
        self::assertCount(1, $rows->filter('tr'));
        self::assertSame($flour, $rows->filter('tr')->attr('data-row-key'));
        $this->client->request('POST', '/courses/complete?page=1&q=farine&tri=0-asc', ['_token' => (string) $crawler->filter('form[method="post"] input[name="_token"]')->attr('value'), 'rows' => [$flour => ['unitCount' => '1', 'unitQuantity' => '1000', 'contentUnit' => 'g']]]);
        self::assertResponseRedirects('/courses/complete?page=1&q=farine&tri=0-asc');

        $receipts = $this->client->request('GET', '/courses/receipts');
        $tickets = json_decode($receipts->filter('[data-row-search-target="index"]')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(3, $tickets);
        self::assertCount(1, $this->client->xmlHttpRequest('GET', '/courses/receipts?ids=' . $tickets[0]['key'])->filter('tr'));
    }

    public function testPricesFarFromTheirTypeAreListedCorrectedOrConfirmed(): void
    {
        $url = '/courses/complete/prices';
        self::assertCount(0, $this->client->request('GET', $url)->filter('[data-row-key]'));
        self::assertStringNotContainsString('prix à vérifier', $this->client->request('GET', '/courses/products')->text());

        // 2,10 € pour 15 g au lieu de 150: 140 € le kilo a cote de 16. Deux articles: les deux sont listes.
        $id = $this->fixture->articles['mimolette-rapee']->getPublicId();
        $other = $this->fixture->articles['mimolette']->getPublicId();
        $this->content($id, 15);
        self::assertStringContainsString('2 prix à vérifier', $this->client->request('GET', '/courses/products')->text());
        $crawler = $this->client->request('GET', $url);
        self::assertSame([$id, $other], array_values(array_intersect($crawler->filter('[data-row-key]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-key')), [$id, $other])));
        $row = $crawler->filter('[data-row-key="' . $id . '"]');
        self::assertStringContainsString("140,00 € / kg, alors que l'autre article de ce type est à 16,00 € / kg : le contenu enregistré (15 g) est peut-être faux.", $row->text());
        // Rien n'est prerempli.
        self::assertSame('', (string) $row->filter('input[name$="[unitQuantity]"]')->attr('value'));
        self::assertStringContainsString('Prix à vérifier 2', $this->client->request('GET', '/courses/complete')->filter('nav[aria-label="Listes à compléter ou à vérifier"]')->text());

        // Un contenu corrige mais encore faux: la ligne reste. Le bon contenu: les deux partent d'elles-memes.
        $token = (string) $crawler->filter('#price-right input[name="_token"]')->attr('value');
        $fix = fn (string $each) => $this->client->request('POST', $url, ['_token' => $token, 'rows' => [$id => ['unitCount' => '', 'unitQuantity' => $each, 'contentUnit' => 'g'], $other => ['unitCount' => '', 'unitQuantity' => '', 'contentUnit' => 'g']]]);
        $fix('16');
        self::assertResponseRedirects($url);
        self::assertCount(2, $this->client->followRedirect()->filter('[data-row-key]'));
        $fix('150');
        self::assertCount(0, $this->client->followRedirect()->filter('[data-row-key]'));

        // « Ce prix est juste »: cette ligne seule part; un contenu change la ramene.
        $this->content($id, 15);
        $this->client->xmlHttpRequest('POST', $url . '/' . $id . '/right', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        $this->client->xmlHttpRequest('POST', $url . '/' . $id . '/right', ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertSame([$other], $this->client->request('GET', $url)->filter('[data-row-key]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-key')));
        $fix('14');
        self::assertCount(2, $this->client->followRedirect()->filter('[data-row-key]'));

        // L'article d'un autre compte ne se confirme pas.
        $stranger = (new User())->setUsername('etranger')->setEmail('etranger@example.test')->setEmailVerified(true)->setPassword('x');
        $this->entityManager->persist($stranger);
        $this->entityManager->flush();
        $this->client->loginUser($stranger);
        self::assertCount(0, $this->client->request('GET', $url)->filter('[data-row-key]'));
    }

    public function testAConfirmedPriceComesBackAfterAVeryDifferentPurchaseOrAnotherType(): void
    {
        $url = '/courses/complete/prices';
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $article = $this->fixture->articles['mimolette'];
        $id = $article->getPublicId();
        $token = (string) $this->client->request('GET', '/courses/complete')->filter('form[method="post"] input[name="_token"]')->attr('value');
        $listed = fn (): array => $this->client->request('GET', $url)->filter('[data-row-key]')->each(static fn (Crawler $row): string => (string) $row->attr('data-row-key'));
        $confirm = function () use ($url, $id, $token, $manager): void {
            $this->client->xmlHttpRequest('POST', $url . '/' . $id . '/right', ['_token' => $token]);
            self::assertResponseIsSuccessful();
            // Confirme il y a une heure, apres tous les tickets deja entres; a minuit au plus tot: un ticket dont
            // l'achat est d'aujourd'hui (buy()) ne peut pas avoir ete confirme hier.
            $manager->getConnection()->executeStatement('UPDATE course_receipt SET confirmed_at = ?', [date('Y-m-d H:i:s', max(strtotime('-2 hours'), strtotime('today')))]);
            $manager->getConnection()->executeStatement('UPDATE course_product SET price_checked_at = ? WHERE public_id = ?', [date('Y-m-d H:i:s', max(strtotime('-1 hour'), strtotime('today'))), $id]);
        };
        $confirm();
        self::assertSame([], $listed());
        // Un achat en promotion, puis un achat ordinaire au meme ordre de prix: rien.
        $this->buy($id, 20.0, 19.0);
        $this->buy($id, 4.0);
        self::assertSame([], $listed());
        // 12,80 € les 200 g: 64 € le kilo, contre 16 confirmes.
        $this->buy($id, 12.8);
        self::assertSame([$id], $listed());
        self::assertStringContainsString('Validé à 16,00 € / kg le ' . date('d/m/Y') . ', acheté depuis à 64,00 € / kg', $this->client->request('GET', $url)->filter('[data-row-key="' . $id . '"]')->text());
        // Confirme de nouveau: c'est ce dernier prix qui vaut.
        $confirm();
        self::assertNotContains($id, $listed());

        // Range dans un autre type: la confirmation tombe.
        $crawler = $this->client->request('GET', '/courses/products/' . $id . '/edit');
        $form = $crawler->selectButton('Enregistrer')->form();
        $this->client->submit($form);
        self::assertNotNull($this->checkedAt($id));
        $form['course_product[usualName]'] = 'Emmental';
        $this->client->submit($form);
        self::assertNull($this->checkedAt($id));
    }

    public function testVariantsOfOneProductAreShownTogetherEachWithItsOwnPrices(): void
    {
        $articles = array_map(static fn (\App\Entity\CourseProduct $product): string => $product->getPublicId(), $this->fixture->addVariants());
        $variants = [$articles['gourde-fraise'], $articles['gourde-cassis'], $articles['gourde-pomme']];
        $title = "P'tit Déli · 120 g";
        $text = '3 déclinaisons : fraise, framboise-cassis, pomme';

        // La fiche du type: un titre, les trois declinaisons, puis l'autre marque, hors du groupe.
        $type = $this->fixture->articles['gourde-pomme']->getGroup();
        $card = $this->client->request('GET', '/courses/card/g' . $type->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertSame([$title . ' — ' . $text], $card->filter('[data-variant-head]')->each(static fn (Crawler $head): string => $head->text()));
        self::assertSame($variants, $card->filter('[data-variant]')->each(static fn (Crawler $row): string => (string) $row->attr('data-variant')));
        $strawberry = $card->filter('[data-variant="' . $articles['gourde-fraise'] . '"]')->text();
        self::assertStringContainsString('Lidl : 1,20 € / pièce · 10,00 € / kg, acheté le ', $strawberry);
        self::assertStringContainsString('payé 0,75 € / pièce en promotion', $strawberry);
        self::assertStringContainsString('Auchan : 1,35 € / pièce · 11,25 € / kg', $strawberry);
        self::assertStringNotContainsString(' payé ', $card->filter('[data-variant="' . $articles['gourde-cassis'] . '"]')->text());
        self::assertCount(1, $card->filter('form[action$="/article/' . $articles['gourde-andros'] . '"]'));
        self::assertCount(0, $card->filter('[data-variant="' . $articles['gourde-andros'] . '"]'));
        // Un type sans declinaison: aucun titre ni declinaison.
        self::assertCount(0, $this->client->request('GET', '/courses/card/g' . $this->fixture->articles['mimolette']->getGroup()->getPublicId())->filter('[data-variant-head], [data-variant]'));

        // La vue detaillee: les memes lignes a la suite sous le titre, aussi quand un seul gout repond a la recherche.
        $table = $this->client->request('GET', '/courses/products/detail?q=gourde');
        $lines = static fn (Crawler $page): array => $page->filter('tbody[data-course-detail-target="body"] > tr')->each(static fn (Crawler $row): string => $row->attr('data-row-key') ?? $row->text());
        self::assertSame([$articles['gourde-andros'], $title . ' — ' . $text, ...$variants], $lines($table));
        self::assertSame([$title . ' — ' . $text, $articles['gourde-cassis']], $lines($this->client->request('GET', '/courses/products/detail?q=cassis')));
        $index = array_column(json_decode($table->filter('[data-course-detail-target="index"]')->text(), true, 512, JSON_THROW_ON_ERROR), null, 'id');
        self::assertSame($title, $index[$articles['gourde-pomme']]['variant']['title']);
        self::assertArrayNotHasKey('variant', $index[$articles['gourde-andros']]);

        // Le catalogue envoye au navigateur: les groupes en plus, sur les seuls types qui en ont; chaque article y
        // reste.
        foreach (['/courses/products', '/courses'] as $url) {
            $items = array_column($this->config($this->client->request('GET', $url))['catalog']['items'], null, 'name');
            self::assertCount(4, $items['Gourdes de fruits']['articles']);
            self::assertSame([$variants], array_column($items['Gourdes de fruits']['variants'], 'ids'));
            self::assertArrayNotHasKey('variants', $items['Mimolette']);
        }
    }

    private function checkedAt(string $publicId): mixed
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT price_checked_at FROM course_product WHERE public_id = ?', [$publicId]) ?: null;
    }

    /** Un ticket d'aujourd'hui, confirme maintenant, avec ce seul article. */
    private function buy(string $publicId, float $price, float $discount = 0.0): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $product = $manager->getRepository(\App\Entity\CourseProduct::class)->findOneBy(['publicId' => $publicId]);
        $store = Readable::one($manager->getRepository(\App\Entity\CourseStore::class), 'chain', 'Lidl');
        $receipt = (new \App\Entity\CourseReceipt())->setUser($product->getUser())->setStore($store)->setSourceFormat(\App\Entity\CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('today'))->setTotalAmount($price - $discount);
        $receipt->addLine((new CourseReceiptLine())->setUser($product->getUser())->setEncryptedRawLabel((string) $encryption->encrypt('MIMOLETTE VIEILLE'))->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit('piece')->setUnitPrice($price)->setLineTotal($price)->setDiscountAmount($discount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipt->markConfirmed();
        $manager->persist($receipt);
        $manager->flush();
    }

    private function content(string $publicId, float $grams): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $product = $manager->getRepository(\App\Entity\CourseProduct::class)->findOneBy(['publicId' => $publicId]);
        $product->setPackageQuantity($grams)->setContentUnit('g');
        $manager->flush();
    }

    public function testRowsOfAnotherAccountAreNeverServed(): void
    {
        $receipt = json_decode($this->client->request('GET', '/courses/receipts')->filter('[data-row-search-target="index"]')->text(), true)[0]['key'];
        $flour = $this->fixture->articles['farine']->getPublicId();
        $other = (new User())->setUsername('autre')->setEmail('autre@example.test')->setEmailVerified(true)->setPassword('x');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);
        self::assertCount(0, $this->client->xmlHttpRequest('GET', '/courses/receipts?ids=' . $receipt)->filter('tr'));
        self::assertCount(0, $this->client->xmlHttpRequest('GET', '/courses/complete?ids=' . $flour)->filter('tr'));
        self::assertSame([], static::getContainer()->get(CourseCatalog::class)->searchIndex($other));
    }

    /** @return array<string, mixed> */
    private function config(Crawler $crawler): array
    {
        return json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
    }
}
