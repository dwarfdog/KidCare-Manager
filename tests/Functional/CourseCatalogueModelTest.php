<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiChange;
use App\Entity\CourseCategory;
use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseProductGroup;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseSubcategorySeeder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use App\Tests\Support\Readable;

/**
 * Catalogue par type de produit: regles de la migration, contenu d'un article (nombre d'unites × contenu d'une unite)
 * et son nom, contenu propre a une ligne de ticket, famille reglee sur le type, « Supprimer » (archive ou efface) et
 * « Rétablir », aucune case pre-remplie d'une proposition de Claude, ordre de « Articles à compléter », ordre des
 * familles, commande d'alignement.
 *
 * Tout est invente.
 */
final class CourseCatalogueModelTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testTheMigrationMergesPerPieceIntoPerUnitAndLotsIntoUnitCounts(): void
    {
        [$user, $salty] = $this->fixture('migration');
        $store = $this->store($user, 'Lidl Exempleville');
        $group = $this->group($user, 'Agendas');
        $lot = $this->product($user, 'OEUFS LOT', $salty, $group);
        $counted = $this->product($user, 'OEUFS COMPTES', $salty, $group);
        $own = $this->product($user, 'SEUL', $salty, null);
        $proposed = $this->product($user, 'PROPOSE', $salty, null);
        $weighed = $this->product($user, 'FARINE', $salty, null)->setPackageQuantity(500)->setContentUnit('g');
        $this->receipt($user, $store, '2026-10-03', [['OEUFS LOT', $lot, 2.40]]);
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        // L'etat d'avant la migration, ecrit tel qu'il etait en base (le nom d'unite y etait encore lisible).
        $connection->executeStatement('ALTER TABLE course_product_group ADD COLUMN compare_label VARCHAR(40) DEFAULT NULL');
        $connection->executeStatement("UPDATE course_product_group SET compare_unit = 'piece', compare_label = 'vieux' WHERE id = ?", [$group->getId()]);
        $connection->executeStatement("UPDATE course_product SET package_quantity = 6, content_unit = 'piece' WHERE id = ?", [$lot->getId()]);
        $connection->executeStatement("UPDATE course_product SET package_quantity = 10, content_unit = 'piece', unit_count = 12 WHERE id = ?", [$counted->getId()]);
        $connection->executeStatement("UPDATE course_product SET compare_unit = 'piece' WHERE id = ?", [$own->getId()]);
        $connection->executeStatement("UPDATE course_product SET proposed_quantity = 4, proposed_unit = 'piece' WHERE id = ?", [$proposed->getId()]);
        $connection->executeStatement("UPDATE course_price_observation SET content_quantity = 8, content_unit = 'piece'");

        $state = static fn (): array => [
            $connection->fetchNumeric('SELECT compare_unit, compare_label FROM course_product_group WHERE id = ?', [$group->getId()]),
            $connection->fetchNumeric('SELECT unit_count + 0, package_quantity, content_unit FROM course_product WHERE id = ?', [$lot->getId()]),
            $connection->fetchNumeric('SELECT unit_count + 0, package_quantity, content_unit FROM course_product WHERE id = ?', [$counted->getId()]),
            $connection->fetchOne('SELECT compare_unit FROM course_product WHERE id = ?', [$own->getId()]),
            $connection->fetchNumeric('SELECT proposed_count + 0, proposed_quantity, proposed_unit FROM course_product WHERE id = ?', [$proposed->getId()]),
            $connection->fetchNumeric('SELECT package_quantity + 0, content_unit FROM course_product WHERE id = ?', [$weighed->getId()]),
            $connection->fetchNumeric('SELECT unit_count + 0, content_quantity, content_unit FROM course_price_observation'),
        ];
        // Les migrations ne sont pas chargees d'office (hors de l'autoload): la classe est lue depuis son fichier.
        require_once dirname(__DIR__, 2) . '/migrations/Version20261223090000.php';
        /** @var list<string> $fixes */
        $fixes = constant('DoctrineMigrations\\Version20261223090000::DATA_FIXES');
        self::assertCount(8, $fixes);
        foreach ($fixes as $sql) {
            $connection->executeStatement($sql);
        }
        $expected = [
            // « À la pièce » devient « à l'unité » sans nom d'unite.
            ['unit', null],
            // « Lot de 6 »: 6 unites, plus de contenu « piece ».
            [6, null, null],
            // Un nombre d'unites deja connu n'est pas ecrase.
            [12, null, null],
            'unit',
            [4, null, null],
            // Un contenu en poids n'est pas touche.
            [500, 'g'],
            [8, null, null],
        ];
        self::assertEquals($expected, $state());
        // Une seconde fois: plus rien a changer.
        foreach ($fixes as $sql) {
            self::assertSame(0, $connection->executeStatement($sql), $sql);
        }
        self::assertEquals($expected, $state());
    }

    public function testTheProductFormStoresTheCountAndTheTotalContentAndNamesTheArticle(): void
    {
        [$user, $salty, $dairy] = $this->fixture('formulaire');
        static::getContainer()->get(CourseSubcategorySeeder::class)->seed($user);
        $water = $this->group($user, 'Eau de source')->setCompare('l');
        $pack = $this->product($user, 'CRISTALINE PACK', $salty, $water)->setEncryptedBrand($this->encryption->encrypt('Cristaline'));
        $this->product($user, 'CRISTALINE 1.5L', $salty, $water)->setPackageQuantity(1.5)->setContentUnit('l');
        $lonely = $this->product($user, 'MIMOLETTE', $dairy, null);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/products/' . $pack->getPublicId() . '/edit';

        // Un article d'un type: ni famille ni unite de comparaison ici, elles se reglent sur la fiche du type.
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#course_product_category, #course_product_compareUnit, #course_product_packageQuantity'));
        self::assertStringContainsString('c\'est la famille du type « Eau de source », la même pour ses 2 articles', $crawler->filter('main')->text());
        self::assertStringContainsString('Les prix du type « Eau de source » se comparent au litre', $crawler->filter('main')->text());
        self::assertCount(2, $crawler->filter('a[href="/courses/card/g' . $water->getPublicId() . '"]'));
        self::assertSame(['À la pièce (paquet, boîte, bouteille)', 'Au poids (prix au kilo)', 'Au volume (prix au litre)'], $crawler->filter('#course_product_defaultUnit option')->each(static fn ($o): string => $o->text()));
        self::assertSame('Type de produit', trim($crawler->filter('label[for=course_product_usualName]')->text()));

        // Six bouteilles de 1,15 l: sont gardes le nombre et le contenu total.
        $form = $crawler->filter('form[name="course_product"]')->form();
        $form['course_product[unitCount]'] = '6';
        $form['course_product[unitQuantity]'] = '1,15';
        $form['course_product[contentUnit]'] = 'l';
        $form['course_product[precision]'] = '  pack de six ';
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/products');
        $saved = $this->reloadProduct($pack);
        self::assertSame([6.0, 6.9, 'l', 'user'], [$saved->getUnitCount(), $saved->getPackageQuantity(), $saved->getContentUnit(), $saved->getContentSource()]);
        $articles = static::getContainer()->get(CourseArticles::class);
        self::assertSame(['pack de six', '6 × 1,15 l', 'Cristaline · pack de six · 6 × 1,15 l'], [$articles->precision($saved), $articles->pack($saved), $articles->label($saved)]);
        self::assertNotSame('pack de six', $saved->getEncryptedPrecision(), 'La précision est chiffrée.');

        // Reouvrir et enregistrer sans rien toucher: les champs montrent 6 × 1,15 l, rien ne derive.
        $crawler = $this->client->request('GET', $url);
        self::assertSame(['6', '1,15'], [$crawler->filter('input[name="course_product[unitCount]"]')->attr('value'), $crawler->filter('input[name="course_product[unitQuantity]"]')->attr('value')]);
        $this->entityManager->getConnection()->executeStatement("UPDATE course_product SET content_source = 'claude' WHERE id = ?", [$pack->getId()]);
        $this->client->submit($crawler->filter('form[name="course_product"]')->form());
        $saved = $this->reloadProduct($pack);
        self::assertSame([6.0, 6.9, 'l', 'claude'], [$saved->getUnitCount(), $saved->getPackageQuantity(), $saved->getContentUnit(), $saved->getContentSource()], 'Un enregistrement sans changement ne touche ni au contenu ni à son origine.');

        // Un article sans type garde ici sa famille et sa sous-categorie, et son reglage se fait sur sa fiche.
        $crawler = $this->client->request('GET', '/courses/products/' . $lonely->getPublicId() . '/edit');
        self::assertCount(1, $crawler->filter('#course_product_category'));
        self::assertCount(1, $crawler->filter('#course_product_subcategory'));
        self::assertStringContainsString('Cet article n\'a pas de type de produit : il a son propre réglage', $crawler->filter('main')->text());
        $cheese = Readable::one(static::getContainer()->get(CourseSubcategoryRepository::class), 'name', 'Fromages');
        $form = $crawler->filter('form[name="course_product"]')->form();
        $form['course_product[subcategory]'] = $cheese->getPublicId();
        $this->client->submit($form);
        self::assertSame('Fromages', $this->reloadProduct($lonely)->getSubcategory()?->getName());

        // « Nouvel article de ce type »: le type est pose, et l'enregistrement ramene a la page d'origine.
        $back = '/courses/card/g' . $water->getPublicId();
        $crawler = $this->client->request('GET', '/courses/products/new', ['type' => $water->getPublicId(), 'back' => $back]);
        self::assertResponseIsSuccessful();
        self::assertSame('Eau de source', $crawler->filter('#course_product_usualName')->attr('value'));
        self::assertCount(0, $crawler->filter('#course_product_category'));
        // Le reglage du type est dit des la creation, et l'unite proposee pour le contenu le suit (ml pour un type au
        // litre).
        self::assertStringContainsString('Les prix du type « Eau de source » se comparent au litre', $crawler->filter('main')->text());
        self::assertSame('ml', $crawler->filter('select[name="course_product[contentUnit]"] option[selected]')->attr('value'));
        $form = $crawler->filter('form[name="course_product"]')->form();
        $form['course_product[name]'] = 'VOLVIC 1L';
        $form['course_product[brand]'] = 'Volvic';
        $form['course_product[unitQuantity]'] = '1';
        $form['course_product[contentUnit]'] = 'l';
        $this->client->submit($form);
        self::assertResponseRedirects($back);
        $this->entityManager->clear();
        $created = static::getContainer()->get(CourseProductRepository::class)->findOneBy(['barcode' => null, 'packageQuantity' => '1.000', 'contentUnit' => 'l']);
        self::assertNotNull($created);
        // Il a rejoint le type: sa famille est celle du type, pas une famille propre.
        self::assertSame([$water->getId(), 'Épicerie salée'], [$created->getGroup()?->getId(), $created->getCategory()?->getName()]);
        // Une adresse de retour exterieure est ignoree.
        $crawler = $this->client->request('GET', '/courses/products/new', ['back' => 'https://exemple.invalid/piege']);
        self::assertCount(0, $crawler->filter('input[name="back"]'));
    }

    public function testTheCardIsTheOnlyPlaceForTheComparisonAndTheFamily(): void
    {
        [$user, $salty, $dairy] = $this->fixture('fiche-type');
        static::getContainer()->get(CourseSubcategorySeeder::class)->seed($user);
        $store = $this->store($user, 'Lidl Exempleville');
        $eggs = $this->group($user, 'Œufs');
        $six = $this->product($user, 'OEUFS SOL', $salty, $eggs)->setUnitCount(12);
        $syrup = $this->product($user, 'SIROP MENTHE', $salty, $eggs)->setPackageQuantity(700)->setContentUnit('ml');
        $lonely = $this->product($user, 'AGENDA', $salty, null);
        $receipt = $this->receipt($user, $store, '2026-10-03', [['OEUFS SOL', $six, 3.00], ['AGENDA', $lonely, 7.99]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $key = 'g' . $eggs->getPublicId();

        $crawler = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $text = $crawler->text();
        self::assertStringContainsString('Prix et unités', $text);
        self::assertStringContainsString('Ce réglage n\'existe qu\'ici et vaut pour les 2 articles de ce type', $text);
        // Trois choix exactement; l'exemple part d'un vrai dernier prix.
        self::assertSame(['kg', 'l', 'unit'], $crawler->filter('input[name="compareUnit"]')->each(static fn ($o): string => (string) $o->attr('value')));
        self::assertStringContainsString('3,00 € les 12 pièces → 0,25 € / pièce', $text);
        // L'autre famille est signalee: un article au volume ne se ramenera pas au kilo.
        self::assertStringContainsString('1 article sur 2 a un contenu en volume (ml, l) : son prix ne se ramènera pas au kilo.', $text);
        self::assertStringNotContainsString('nom usuel', mb_strtolower($text));
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $post = function (string $url, array $fields) use ($token): array {
            $this->client->request('POST', $url, ['_token' => $token] + $fields, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

            return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
        };

        // A l'unite, avec le nom de l'unite: sur le type, pour tous ses articles, avec la marque de saisie manuelle.
        self::assertSame([200, ['ok' => true, 'key' => $key]], $post('/courses/card/' . $key . '/settings', ['compareUnit' => 'unit', 'compareLabel' => 'œuf']));
        $group = $this->reloadGroup($eggs);
        self::assertSame(['unit', 'œuf', true], [$group->getCompareUnit(), $group->getCompareLabel(), $group->isCompareByUser()]);
        $crawler = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('3,00 € les 12 œufs → 0,25 € / œuf', $crawler->text());
        self::assertSame('unit', $crawler->filter('input[name="compareUnit"][checked]')->attr('value'));
        // Un choix inconnu est refuse; « à la pièce » n'est pas un choix.
        self::assertSame(422, $post('/courses/card/' . $key . '/settings', ['compareUnit' => 'piece'])[0]);
        self::assertSame(422, $post('/courses/card/' . $key . '/settings', ['compareUnit' => ''])[0]);

        // Famille et sous-categorie: pour tous les articles du type; les tickets passes ne sont pas reecrits.
        $eggSub = Readable::one(static::getContainer()->get(CourseSubcategoryRepository::class), 'name', 'Œufs');
        self::assertSame(200, $post('/courses/card/' . $key . '/settings', ['category' => $dairy->getPublicId(), 'subcategory' => $eggSub->getPublicId()])[0]);
        foreach ([$six, $syrup] as $article) {
            $saved = $this->reloadProduct($article);
            self::assertSame(['Crèmerie & Produits laitiers', 'Œufs', true], [$saved->getCategory()?->getName(), $saved->getSubcategory()?->getName(), $saved->isCategoryByUser()]);
        }
        $this->entityManager->clear();
        $lines = static::getContainer()->get(CourseReceiptLineRepository::class)->findBy(['receipt' => $receipt->getId()]);
        self::assertSame(['Épicerie salée', 'Épicerie salée'], array_map(static fn (CourseReceiptLine $line): string => (string) $line->getCategory()?->getName(), $lines), 'Les lignes des tickets confirmés gardent leur famille.');
        // Une sous-categorie d'une autre famille n'est pas gardee.
        $pasta = Readable::one(static::getContainer()->get(CourseSubcategoryRepository::class), 'name', 'Pâtes, Riz & Féculents');
        self::assertSame(200, $post('/courses/card/' . $key . '/settings', ['category' => $dairy->getPublicId(), 'subcategory' => $pasta->getPublicId()])[0]);
        self::assertNull($this->reloadProduct($six)->getSubcategory());

        // Un article qui rejoint le type en prend la famille (ici depuis sa fiche: champ « Type de produit »).
        $lonelyKey = 'p' . $lonely->getPublicId();
        $crawler = $this->client->request('GET', '/courses/card/' . $lonelyKey, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('Article sans type de produit', $crawler->text());
        self::assertStringContainsString('Il n\'a pas de type de produit : ce réglage est le sien.', $crawler->text());
        // Sans type, il garde son propre reglage, dans le meme bloc.
        self::assertSame(200, $post('/courses/card/' . $lonelyKey . '/settings', ['compareUnit' => 'unit', 'compareLabel' => ''])[0]);
        $saved = $this->reloadProduct($lonely);
        self::assertSame(['unit', null], [$saved->getCompareUnit(), $saved->getCompareLabel()]);
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        $entry = $catalog->entry($this->user('fiche-type'), $lonelyKey);
        // Sans nom d'unite et sans nombre: un paquet compte pour une piece.
        self::assertSame(['unit', 'pièce', 7.99, 0], [$entry['unit'], $entry['unitLabel'], $entry['byStore'][(int) $store->getId()]['compare']['price'], $entry['missing']]);
        [$status, $answer] = $post('/courses/card/' . $lonelyKey . '/article/' . $lonely->getPublicId(), ['brand' => 'Oxford', 'precision' => 'semainier', 'unitCount' => '', 'unitQuantity' => '', 'contentUnit' => 'g', 'type' => 'œufs']);
        self::assertSame([200, $key], [$status, $answer['key']], 'La fiche de l\'article n\'existe plus : celle du type qu\'il a rejoint est montrée.');
        $saved = $this->reloadProduct($lonely);
        self::assertSame([$eggs->getId(), 'Crèmerie & Produits laitiers', null], [$saved->getGroup()?->getId(), $saved->getCategory()?->getName(), $saved->getCompareUnit()]);
        self::assertSame('Oxford · semainier', static::getContainer()->get(CourseArticles::class)->label($saved));
        // Un contenu qui n'est pas un nombre est refuse avec une phrase claire.
        [$status, $answer] = $post('/courses/card/' . $key . '/article/' . $six->getPublicId(), ['unitCount' => 'douze', 'unitQuantity' => '', 'contentUnit' => 'g']);
        self::assertSame(422, $status);
        self::assertStringContainsString('« douze »', $answer['error']);
        // Un nombre que l'arrondi au millieme ramene a zero est refuse aussi.
        [$status, $answer] = $post('/courses/card/' . $key . '/article/' . $six->getPublicId(), ['unitCount' => '', 'unitQuantity' => '0,0004', 'contentUnit' => 'g']);
        self::assertSame(422, $status);
        self::assertStringContainsString('« 0,0004 »', $answer['error']);
    }

    public function testALineContentOverridesTheArticleContentForThatPurchaseOnly(): void
    {
        [$user, , $dairy] = $this->fixture('ligne');
        $store = $this->store($user, 'Lidl Exempleville');
        $cheeses = $this->group($user, 'Mimolette')->setCompare('kg');
        $eggs = $this->group($user, 'Œufs')->setCompare('unit', 'œuf');
        $cheese = $this->product($user, 'MIMOLETTE', $dairy, $cheeses)->setPackageQuantity(200)->setContentUnit('g');
        $box = $this->product($user, 'OEUFS', $dairy, $eggs)->setUnitCount(6);
        $this->receipt($user, $store, '2026-10-03', [['MIMOLETTE', $cheese, 3.00]]);
        $second = $this->receipt($user, $store, '2026-10-10', [['MIMOLETTE 250G', $cheese, 4.62], ['OEUFS', $box, 3.00]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $entryOf = function (CourseProductGroup $group) use ($catalog): array {
            $this->entityManager->clear();
            $catalog->reset();

            return $catalog->entry($this->user('ligne'), 'g' . $group->getPublicId());
        };
        // Avant toute saisie: le libelle (250 g) passe devant l'article (200 g).
        self::assertSame(18.48, round($entryOf($cheeses)['byStore'][(int) $store->getId()]['compare']['price'], 2));

        // Sur la page du ticket confirme, sans le rouvrir: 385 g pour cette ligne.
        $crawler = $this->client->request('GET', '/courses/receipts/' . $second->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Contenu de cet achat', $crawler->filter('main')->text());
        $forms = $crawler->filter('form[action$="/content"]');
        self::assertCount(2, $forms);
        self::assertSame(['', ''], $forms->each(static fn ($form): string => (string) $form->filter('input[name="contentQuantity"]')->attr('value')), 'Aucune case n\'est pré-remplie.');
        $form = $forms->eq(0)->form();
        $form['contentQuantity'] = '385';
        $form['contentUnit'] = 'g';
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/receipts/' . $second->getPublicId());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('soit 12,00 € / kg', $crawler->filter('main')->text());

        $connection = $this->entityManager->getConnection();
        // Le releve des prix a suivi, et concorde toujours avec les tickets.
        self::assertEquals([385, 'g'], $connection->fetchNumeric("SELECT content_quantity + 0, content_unit FROM course_price_observation WHERE content_quantity IS NOT NULL"));
        self::assertSame([], static::getContainer()->get(CoursePriceObservationWriter::class)->drift((int) $user->getId()));
        // Ni l'article, ni les montants, ni la Banque ne changent.
        $this->entityManager->clear();
        $saved = static::getContainer()->get(CourseProductRepository::class)->find($cheese->getId());
        self::assertSame([200.0, 'g'], [$saved->getPackageQuantity(), $saved->getContentUnit()]);
        self::assertEquals(7.62, $connection->fetchOne('SELECT SUM(line_total) FROM course_receipt_line WHERE receipt_id = ?', [$second->getId()]));
        // Partout: le releve, le catalogue, l'historique de la fiche.
        $points = static::getContainer()->get(CoursePriceBook::class)->points($this->user('ligne'), [$saved]);
        self::assertSame([['article', 15.0], ['line', 12.0]], array_map(static fn (array $point): array => [$point['contentSource'], round((float) $point['referencePrice'], 2)], $points));
        $entry = $entryOf($cheeses);
        self::assertSame(12.0, round($entry['byStore'][(int) $store->getId()]['compare']['price'], 2));
        $history = $catalog->history($this->user('ligne'), $entry);
        self::assertSame([['385 g', 'line'], ['', 'article']], array_map(static fn (array $row): array => [$row['own'], $row['ownSource']], $history['rows']));
        $crawler = $this->client->request('GET', '/courses/card/g' . $cheeses->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('385 g (propre à cet achat)', $crawler->text());
        self::assertStringContainsString('12,00 € / kg', $crawler->text());

        // Un nombre de pieces pour cette ligne: douze oeufs au lieu des six de l'article.
        $crawler = $this->client->request('GET', '/courses/receipts/' . $second->getPublicId());
        $form = $crawler->filter('form[action$="/content"]')->eq(1)->form();
        $form['contentQuantity'] = '12';
        $form['contentUnit'] = 'piece';
        $this->client->submit($form);
        self::assertSame(0.25, round($entryOf($eggs)['byStore'][(int) $store->getId()]['compare']['price'], 2));
        self::assertSame(6.0, static::getContainer()->get(CourseProductRepository::class)->find($box->getId())->getUnitCount());
        self::assertSame([], static::getContainer()->get(CoursePriceObservationWriter::class)->drift((int) $user->getId()));

        // Une saisie qui n'est pas un nombre ne change rien; une case videe retire le contenu de la ligne.
        $crawler = $this->client->request('GET', '/courses/receipts/' . $second->getPublicId());
        $form = $crawler->filter('form[action$="/content"]')->eq(0)->form();
        self::assertSame('385', $form['contentQuantity']->getValue());
        $form['contentQuantity'] = 'beaucoup';
        $this->client->submit($form);
        self::assertSame(12.0, round($entryOf($cheeses)['byStore'][(int) $store->getId()]['compare']['price'], 2));
        $crawler = $this->client->request('GET', '/courses/receipts/' . $second->getPublicId());
        $form = $crawler->filter('form[action$="/content"]')->eq(0)->form();
        $form['contentQuantity'] = '';
        $this->client->submit($form);
        self::assertSame(18.48, round($entryOf($cheeses)['byStore'][(int) $store->getId()]['compare']['price'], 2), 'Sans contenu saisi, le libellé du ticket reprend la main.');
    }

    public function testTheReviewScreenTakesAnOptionalContentPerLine(): void
    {
        $user = (new User())->setUsername('relecture')->setPassword('test-password')->setEmail('relecture@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $dairy = (new CourseCategory())->setUser($user)->setName('Crèmerie')->setParentCategory($food)->setColor('#ea580c')->setIcon('tag');
        foreach ([$user, $account, $food, $dairy] as $entity) {
            $this->entityManager->persist($entity);
        }
        $store = $this->store($user, 'Fromagerie Exemple');
        $cheese = $this->product($user, 'COMTE', $dairy, null)->setCompareUnit('kg');
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setPurchaseDate(new \DateTime('2026-08-01'))->setTotalAmount(11.07);
        foreach ([['COMTE', 6.57], ['COMTE', 4.50]] as [$label, $amount]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($cheese)->setCategory($dairy)->setQuantity(1)->setUnit('piece')->setUnitPrice($amount)->setLineTotal($amount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/receipts/' . $receipt->getPublicId() . '/review';

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        // Facultatif, replie, vide: chaque ligne a sa case.
        self::assertSame(['', ''], $crawler->filter('input[name$="[contentQuantity]"]')->each(static fn ($input): string => (string) $input->attr('value')));
        self::assertStringContainsString('Poids, volume ou nombre de pièces de cet achat', $crawler->filter('main')->text());
        $line = static fn (string $amount, string $content, string $unit): array => ['rawLabel' => 'COMTE', 'kind' => 'product', 'product' => $cheese->getPublicId(), 'newProductName' => '', 'category' => $dairy->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => $amount, 'contentQuantity' => $content, 'contentUnit' => $unit];
        $payload = static fn (array $lines): array => [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'), 'purchaseDate' => '2026-08-01', 'store' => $store->getPublicId(), 'newStoreName' => '',
            'lines' => $lines, 'totalToPay' => '11.07', 'payments' => [['kind' => 'card', 'amount' => '11.07', 'account' => $account->getPublicId(), 'operation' => 'new']],
        ];
        // Un contenu qui n'est pas un nombre: refuse, et la saisie est rendue telle quelle.
        $crawler2 = $this->client->request('POST', $url, $payload([$line('6.57', 'lourd', 'g'), $line('4.50', '', 'g')]));
        self::assertStringContainsString('La ligne « COMTE », le contenu : « lourd » n\'est pas un nombre', $crawler2->filter('#review-refusal')->text());
        self::assertSame('lourd', $crawler2->filter('input[name="lines[0][contentQuantity]"]')->attr('value'));

        // 219 g pour la premiere ligne, rien pour la seconde.
        $this->client->request('POST', $url, $payload([$line('6.57', '219', 'g'), $line('4.50', '', 'g')]));
        self::assertResponseRedirects();
        $this->entityManager->clear();
        $lines = static::getContainer()->get(CourseReceiptLineRepository::class)->findBy(['receipt' => $receipt->getId()], ['id' => 'ASC']);
        self::assertSame([[219.0, 'g'], [null, null]], array_map(static fn (CourseReceiptLine $saved): array => [$saved->getContentQuantity(), $saved->getContentUnit()], $lines));
        $saved = static::getContainer()->get(CourseProductRepository::class)->find($cheese->getId());
        self::assertNull($saved->getPackageQuantity(), 'Le contenu saisi sur une ligne ne devient pas celui de l\'article.');
        $points = static::getContainer()->get(CoursePriceBook::class)->points($this->entityManager->getRepository(User::class)->find($user->getId()), [$saved]);
        self::assertSame([['line', 30.0], [null, null]], array_map(static fn (array $point): array => [$point['contentSource'], $point['referencePrice'] !== null ? round((float) $point['referencePrice'], 2) : null], $points));
    }

    public function testSupprimerArchivesABoughtArticleAndDeletesANeverBoughtOne(): void
    {
        [$user, $salty] = $this->fixture('supprimer');
        $store = $this->store($user, 'Lidl Exempleville');
        $sauces = $this->group($user, 'Sauce soja');
        $bought = $this->product($user, 'SAUCE ACHETEE', $salty, $sauces);
        $never = $this->product($user, 'SAUCE JAMAIS', $salty, $sauces);
        $single = $this->group($user, 'Vinaigre de riz');
        $alone = $this->product($user, 'VINAIGRE JAMAIS', $salty, $single);
        $free = $this->product($user, 'SANS TYPE JAMAIS', $salty, null);
        $this->receipt($user, $store, '2026-10-03', [['SAUCE ACHETEE', $bought, 2.00]]);
        $list = (new CourseShoppingList())->setUser($user)->setName('Courses');
        foreach ([[$sauces, $never], [$single, $alone], [null, $free]] as [$group, $product]) {
            $list->addItem((new CourseShoppingListItem())->setGroup($group)->setProduct($product)->setDesiredQuantity(1)->setUnit('piece'));
        }
        $this->entityManager->persist($list);
        // Tout ce qui tient a l'article jamais achete: un libelle appris, une offre, un rapprochement propose
        // (dans un sens et dans l'autre) et une ligne du journal de Claude.
        $this->entityManager->persist((new CourseProductAlias())->setUser($user)->setStore($store)->setProduct($never)->setNormalizedLabel('sauce jamais'));
        $this->entityManager->persist((new CourseOffer())->setUser($user)->setProduct($never)->setStore($store)->setUnitPrice(0.99)->setUnit('piece')->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+3 days')));
        $this->entityManager->persist((new CourseProductMergeSuggestion())->setUser($user)->setProduct($never)->setTarget($bought)->setEncryptedReason($this->encryption->encrypt('même produit') ?? ''));
        $this->entityManager->persist((new CourseProductMergeSuggestion())->setUser($user)->setProduct($bought)->setTarget($never)->setEncryptedReason($this->encryption->encrypt('même produit') ?? ''));
        $this->entityManager->persist((new CourseAiChange())->setUser($user)->setProduct($never)->setBatchId('lot-1')->setKind('fill')->setStatus(CourseAiChange::STATUS_APPLIED)->setEncryptedBefore($this->encryption->encrypt('{}') ?? '')->setEncryptedAfter($this->encryption->encrypt('{}') ?? ''));
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $products = static::getContainer()->get(CourseProductRepository::class);
        $attached = fn (): array => array_map(fn (string $sql): int => (int) $this->entityManager->getConnection()->fetchOne($sql, [$never->getId()]), [
            'alias' => 'SELECT COUNT(*) FROM course_product_alias WHERE product_id = ?',
            'offer' => 'SELECT COUNT(*) FROM course_offer WHERE product_id = ?',
            'suggestion' => 'SELECT COUNT(*) FROM course_product_merge_suggestion WHERE product_id = ?1 OR target_id = ?1',
            'journal' => 'SELECT COUNT(*) FROM course_ai_change WHERE product_id = ?',
        ]);
        self::assertSame(['alias' => 1, 'offer' => 1, 'suggestion' => 2, 'journal' => 1], $attached());

        // Un prix vu en rayon pour l'article jamais achete: il part avec lui.
        $crawler = $this->client->request('GET', '/courses');
        $token = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        $this->client->request('POST', '/courses/products/' . $never->getPublicId() . '/shelf-price', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode(['store' => $store->getPublicId(), 'price' => '1,10']));
        self::assertResponseIsSuccessful();
        $connection = $this->entityManager->getConnection();
        // Deux prix au releve: celui vu en rayon et celui de l'offre.
        self::assertSame(2, (int) $connection->fetchOne("SELECT COUNT(*) FROM course_price_observation WHERE product_id = ?", [$never->getId()]));

        // La liste detaillee dit ce qui va se passer, ligne par ligne.
        $crawler = $this->client->request('GET', '/courses/products/detail');
        self::assertResponseIsSuccessful();
        $boughtForm = $crawler->filter('form[action="/courses/products/' . $bought->getPublicId() . '/delete"]');
        $neverForm = $crawler->filter('form[action="/courses/products/' . $never->getPublicId() . '/delete"]');
        self::assertStringContainsString('apparaît sur 1 ligne de ticket : il est archivé, pas effacé', (string) $boughtForm->attr('data-confirm-text-value'));
        self::assertStringContainsString('n\'apparaît sur aucun ticket : il est effacé', (string) $neverForm->attr('data-confirm-text-value'));
        self::assertSame(['Archiver', 'Supprimer'], [$boughtForm->attr('data-confirm-confirm-text-value'), $neverForm->attr('data-confirm-confirm-text-value')]);
        self::assertStringContainsString('Dernier achat', $crawler->filter('thead')->text());

        // Jamais achete, depuis la fiche du type: efface avec ce qui tient a lui; la ligne de liste retombe sur le
        // type.
        $this->client->request('POST', '/courses/products/' . $never->getPublicId() . '/delete', ['_token' => $token], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['deleted', 'g' . $sauces->getPublicId(), false], [$answer['removed'], $answer['key'], $answer['gone']]);
        self::assertStringContainsString('supprimé définitivement', $answer['message']);
        $this->entityManager->clear();
        self::assertNull($products->find($never->getId()));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM course_price_observation WHERE product_id = ?", [$never->getId()]));
        self::assertSame(['alias' => 0, 'offer' => 0, 'suggestion' => 0, 'journal' => 0], $attached());
        self::assertEquals([$sauces->getId(), null, null], $connection->fetchNumeric('SELECT product_group_id, product_id, encrypted_label FROM course_shopping_list_item ORDER BY id LIMIT 1'));

        // Jamais achete et seul de son type: le type est archive, la ligne de liste devient un texte libre a son nom.
        $this->client->request('POST', '/courses/products/' . $alone->getPublicId() . '/delete', ['_token' => $token], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['deleted', null, true], [$answer['removed'], $answer['key'], $answer['gone']]);
        $this->entityManager->clear();
        self::assertTrue(static::getContainer()->get(CourseProductGroupRepository::class)->find($single->getId())->isArchived());
        $row = $connection->fetchNumeric('SELECT product_group_id, product_id, encrypted_label FROM course_shopping_list_item ORDER BY id LIMIT 1 OFFSET 1');
        self::assertSame([null, null, 'Vinaigre de riz'], [$row[0], $row[1], $this->encryption->decrypt((string) $row[2])]);
        // Jamais achete et sans type: la ligne garde le nom de l'article, en texte libre.
        $form = $this->client->request('GET', '/courses/products/' . $free->getPublicId() . '/edit')->filter('form[action$="/delete"]');
        self::assertStringContainsString('supprimé définitivement', $form->closest('div')->text());
        $this->client->submit($form->form());
        self::assertResponseRedirects('/courses/products/detail');
        self::assertStringContainsString('supprimé définitivement', $this->flashes($this->client->followRedirect()));
        $row = $connection->fetchNumeric('SELECT product_group_id, product_id, encrypted_label FROM course_shopping_list_item ORDER BY id LIMIT 1 OFFSET 2');
        self::assertSame([null, null, 'SANS TYPE JAMAIS'], [$row[0], $row[1], $this->encryption->decrypt((string) $row[2])]);

        // Achete: archive, ses lignes de ticket et son historique restent; dernier du type, le type est archive avec
        // lui.
        $crawler = $this->client->request('GET', '/courses/products/' . $bought->getPublicId() . '/edit');
        self::assertStringContainsString('Cet article apparaît sur 1 ligne de ticket : il sera archivé, pas effacé.', $crawler->filter('main')->text());
        self::assertStringContainsString('Le type « Sauce soja » n\'aura plus d\'article : il sera archivé avec lui.', $crawler->filter('main')->text());
        $this->client->submit($crawler->filter('form[action$="/delete"]')->form());
        self::assertStringContainsString('a été archivé', $this->flashes($this->client->followRedirect()));
        $this->entityManager->clear();
        self::assertTrue($products->find($bought->getId())->isArchived());
        self::assertTrue(static::getContainer()->get(CourseProductGroupRepository::class)->find($sauces->getId())->isArchived());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM course_receipt_line WHERE product_id = ?', [$bought->getId()]));
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM course_price_observation WHERE product_id = ? AND source = 'ticket'", [$bought->getId()]));

        // Les Archives le retablissent: son type revient avec lui.
        $crawler = $this->client->request('GET', '/archives');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Seul un article des Courses se rétablit d\'ici', $crawler->filter('main')->text());
        $restore = $crawler->filter('form[action="/courses/products/' . $bought->getPublicId() . '/restore"]');
        self::assertCount(1, $restore);
        $this->client->submit($restore->form());
        self::assertResponseRedirects('/archives');
        self::assertStringContainsString('est rétabli dans le catalogue, dans le type « Sauce soja »', $this->flashes($this->client->followRedirect()));
        $this->entityManager->clear();
        self::assertFalse($products->find($bought->getId())->isArchived());
        self::assertFalse(static::getContainer()->get(CourseProductGroupRepository::class)->find($sauces->getId())->isArchived());
        $this->client->request('GET', '/courses/card/g' . $sauces->getPublicId());
        self::assertResponseIsSuccessful();
    }

    public function testNoFieldIsPrefilledWithAClaudeProposal(): void
    {
        [$user, $salty] = $this->fixture('proposition');
        $store = $this->store($user, 'Lidl Exempleville');
        $rice = $this->group($user, 'Riz basmati')->setCompare('kg');
        $eggs = $this->group($user, 'Œufs')->setCompare('unit', 'œuf');
        $bag = $this->product($user, 'RIZ BASMATI', $salty, $rice)->proposeContent(250, 'g');
        $box = $this->product($user, 'OEUFS SOL', $salty, $eggs)->proposeCount(12);
        $this->receipt($user, $store, '2026-10-03', [['RIZ BASMATI', $bag, 2.00], ['OEUFS SOL', $box, 3.00]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $names = static fn (CourseProduct $product): array => array_map(static fn (string $field): string => 'rows[' . $product->getPublicId() . '][' . $field . ']', ['unitCount', 'unitQuantity']);

        // « Articles à compléter »: les cases sont vides, la proposition est ecrite a cote avec « Reprendre ».
        $crawler = $this->client->request('GET', '/courses/complete');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Articles à compléter (2)', $crawler->filter('h1')->text());
        foreach ([$bag, $box] as $product) {
            foreach ($names($product) as $name) {
                self::assertSame('', $crawler->filter('input[name="' . $name . '"]')->attr('value'), $name);
            }
        }
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('Proposé par Claude : 250 g (soit 8,00 € / kg)', $text);
        self::assertStringContainsString('Proposé par Claude : 12 œufs (soit 0,25 € / œuf)', $text);
        $buttons = $crawler->filter('button[data-action="course-content#take"]');
        // Meme jour d'achat: « Œufs » avant « Riz basmati », de A a Z.
        self::assertSame([['12', '', ''], ['', '250', 'g']], $buttons->each(static fn ($button): array => [(string) $button->attr('data-count'), (string) $button->attr('data-each'), (string) $button->attr('data-unit')]));
        self::assertSame(['Reprendre', 'Reprendre'], $buttons->each(static fn ($button): string => trim($button->text())));

        // Enregistrer sans rien reprendre: rien n'est ajoute, les propositions attendent toujours.
        $this->client->submit($crawler->selectButton('Enregistrer ce que j\'ai rempli')->form());
        self::assertStringContainsString('Rien à enregistrer', $this->flashes($this->client->followRedirect()));
        $saved = $this->reloadProduct($bag);
        self::assertSame([null, null, 250.0], [$saved->getPackageQuantity(), $saved->getContentSource(), $saved->getProposedContent()['quantity'] ?? null]);
        self::assertSame([null, 12.0], [$this->reloadProduct($box)->getUnitCount(), $this->reloadProduct($box)->getProposedCount()]);

        // La fiche et le formulaire du produit: memes cases vides, meme proposition a cote.
        $crawler = $this->client->request('GET', '/courses/card/g' . $rice->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(['', ''], [$crawler->filter('input[name="unitCount"]')->attr('value'), $crawler->filter('input[name="unitQuantity"]')->attr('value')]);
        self::assertStringContainsString('Proposé par Claude : 250 g (soit 8,00 € / kg)', $crawler->text());
        self::assertCount(1, $crawler->filter('button[data-action="course-content#take"][data-each="250"][data-unit="g"]'));
        $crawler = $this->client->request('GET', '/courses/products/' . $bag->getPublicId() . '/edit');
        self::assertSame(['', ''], [$crawler->filter('input[name="course_product[unitCount]"]')->attr('value'), $crawler->filter('input[name="course_product[unitQuantity]"]')->attr('value')]);
        self::assertStringContainsString('Proposé par Claude : 250 g', $crawler->filter('main')->text());
        // Enregistrer le formulaire sans reprendre la proposition ne l'applique pas.
        $this->client->submit($crawler->filter('form[name="course_product"]')->form());
        $saved = $this->reloadProduct($bag);
        self::assertSame([null, 250.0], [$saved->getPackageQuantity(), $saved->getProposedContent()['quantity'] ?? null]);

        // Saisir (ou reprendre, puis enregistrer): la valeur porte la marque de saisie manuelle, et la proposition est
        // close.
        $crawler = $this->client->request('GET', '/courses/complete');
        $form = $crawler->selectButton('Enregistrer ce que j\'ai rempli')->form();
        $form[$names($bag)[1]] = '250';
        $form[$names($box)[0]] = '12';
        $this->client->submit($form);
        self::assertStringContainsString('2 articles complétés.', $this->flashes($this->client->followRedirect()));
        $saved = $this->reloadProduct($bag);
        self::assertSame([250.0, 'g', 'user', null], [$saved->getPackageQuantity(), $saved->getContentUnit(), $saved->getContentSource(), $saved->getProposedContent()]);
        $saved = $this->reloadProduct($box);
        self::assertSame([12.0, null], [$saved->getUnitCount(), $saved->getProposedCount()]);
    }

    public function testArticlesToCompleteAreListedLastBoughtFirstAcrossPages(): void
    {
        [$user, $salty] = $this->fixture('ordre');
        $store = $this->store($user, 'Lidl Exempleville');
        $group = $this->group($user, 'Farines')->setCompare('kg');
        // 41 articles sans contenu, achetes un jour different chacun; un quarante-deuxieme seulement vu en rayon.
        $articles = [];
        for ($index = 1; $index <= 41; ++$index) {
            $articles[$index] = $this->product($user, sprintf('FARINE %02d', $index), $salty, $group);
            // Les dates ne suivent pas l'ordre des noms.
            $day = ($index * 7) % 41 + 1;
            $this->receipt($user, $store, (new \DateTimeImmutable('2026-09-01'))->modify('+' . $day . ' days')->format('Y-m-d'), [[sprintf('FARINE %02d', $index), $articles[$index], 1.00 + $index / 100]]);
        }
        $seen = $this->product($user, 'FARINE VUE EN RAYON', $salty, $group);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses');
        $token = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        $this->client->request('POST', '/courses/products/' . $seen->getPublicId() . '/shelf-price', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode(['store' => $store->getPublicId(), 'price' => '1,10']));
        self::assertResponseIsSuccessful();

        $dates = static fn ($crawler): array => $crawler->filter('tbody tr')->each(static fn ($row): string => trim(str_replace('Dernier achat :', '', $row->filter('td')->eq(2)->text())));
        $crawler = $this->client->request('GET', '/courses/complete');
        self::assertStringContainsString('Articles à compléter (42)', $crawler->filter('h1')->text());
        self::assertStringContainsString('Dernier achat', $crawler->filter('thead')->text());
        $first = $dates($crawler);
        self::assertCount(40, $first);
        // Le plus recent en tete, puis de plus en plus ancien.
        self::assertSame('12/10/2026', $first[0]);
        $sorted = $first;
        usort($sorted, static fn (string $a, string $b): int => \DateTimeImmutable::createFromFormat('d/m/Y', $b) <=> \DateTimeImmutable::createFromFormat('d/m/Y', $a));
        self::assertSame($sorted, $first);
        // La seconde page continue le meme ordre: le plus ancien achat, puis l'article jamais achete.
        $second = $dates($this->client->request('GET', '/courses/complete', ['page' => 2]));
        self::assertSame(['02/09/2026', 'jamais acheté'], $second);
    }

    public function testFamiliesAndSubcategoriesComeInTheSameOrderEverywhere(): void
    {
        [$user] = $this->fixture('ordre-familles');
        static::getContainer()->get(CourseSubcategorySeeder::class)->seed($user);
        $this->entityManager->flush();
        $families = array_map(static fn (CourseCategory $category): string => $category->getName(), static::getContainer()->get(CourseCategoryRepository::class)->findActiveForUser($user));
        self::assertSame('Autres', end($families));
        self::assertSame(['Animalerie', 'Bébé', 'Boissons'], array_slice($families, 0, 3));
        self::assertLessThan(array_search('Épicerie sucrée', $families, true), array_search('Épicerie salée', $families, true));
        self::assertLessThan(array_search('Fruits & Légumes', $families, true), array_search('Épicerie sucrée', $families, true), 'Les accents ne comptent pas dans l\'ordre.');
        // Dans chaque famille, les sous-categories de A a Z, « Divers » en dernier, quelle que soit leur position
        // enregistree.
        $this->entityManager->getConnection()->executeStatement('UPDATE course_subcategory SET position = 99 - position');
        $this->entityManager->clear();
        $byFamily = [];
        foreach (static::getContainer()->get(CourseSubcategoryRepository::class)->findActiveForUser($this->user('ordre-familles')) as $sub) {
            $byFamily[(string) $sub->getCategory()?->getName()][] = $sub->getName();
        }
        self::assertSame(array_values(array_diff($families, ['Autres'])), array_values(array_diff(array_keys($byFamily), ['Autres'])), 'Les sous-catégories suivent l\'ordre des familles.');
        self::assertSame(['Crème & Beurre', 'Fromages', 'Lait', 'Œufs', 'Yaourts & Desserts lactés', 'Divers'], $byFamily['Crèmerie & Produits laitiers']);
        foreach ($byFamily as $family => $subs) {
            self::assertSame('Divers', end($subs), $family);
        }
        // Le catalogue envoye a l'ecran des courses garde cet ordre, sans tri par nombre de produits.
        $user = $this->user('ordre-familles');
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        foreach (['Viandes & Poissons' => 3, 'Autres' => 2, 'Épicerie salée' => 1, 'Boissons' => 1] as $family => $count) {
            for ($index = 1; $index <= $count; ++$index) {
                $this->product($user, $family . ' ' . $index, Readable::one($categories, 'name', $family, ['user' => $user]), null);
            }
        }
        $this->entityManager->flush();
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        self::assertSame(['Boissons', 'Épicerie salée', 'Viandes & Poissons', 'Autres'], array_column($catalog->clientData($user)['families'], 'name'));
        // La page des familles s'affiche dans le meme ordre.
        $this->client->loginUser($user);
        $text = $this->client->request('GET', '/courses/categories')->filter('main')->text();
        self::assertResponseIsSuccessful();
        self::assertLessThan(mb_strpos($text, 'Boissons'), mb_strpos($text, 'Animalerie'));
        self::assertLessThan(mb_strpos($text, 'Viandes & Poissons'), mb_strpos($text, 'Épicerie salée'));
        // Le nombre d'une famille: ses types de produit, et a part les articles qui n'ont pas de type.
        $drinks = $this->group($user, 'Limonade');
        $family = Readable::one($this->entityManager->getRepository(CourseCategory::class), 'name', 'Animalerie', ['user' => $user]);
        $this->product($user, 'COMPTE A', $family, $drinks);
        $this->product($user, 'COMPTE B', $family, $drinks);
        $this->product($user, 'COMPTE SEUL', $family, null);
        $this->entityManager->flush();
        $text = preg_replace('/\s+/', ' ', $this->client->request('GET', '/courses/categories')->filter('main')->text());
        self::assertStringContainsString('1 type de produit et 1 article sans type · Banque', $text);
    }

    /**
     * Articles, types, magasins, enseignes: le meme ordre dans chaque liste, sans tenir compte des accents ni des
     * majuscules; les categories de la Banque ont l'ordre de la Banque.
     */
    public function testEveryListOfNamesFollowsTheSameOrder(): void
    {
        [$user, $salty] = $this->fixture('ordre-noms');
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        $family = static fn (string $name): CourseCategory => Readable::one($categories, 'name', $name, ['user' => $user]) ?? throw new \LogicException($name);
        foreach (['Voitures', 'Vélo', 'À classer', 'Épargne retraite', 'Zoo', 'Divers'] as $name) {
            $this->entityManager->persist((new BankCategory())->setUser($user)->setName($name)->setType(BankCategory::TYPE_EXPENSE));
        }
        $stores = [];
        foreach (['Super U', 'dm', 'Écomarché', 'bofrost*', 'Auchan'] as $name) {
            $stores[] = $this->store($user, $name)->setChain($name);
        }
        $names = ['Zèbre', 'eau', 'Œufs', 'Agneau', 'Épinards', 'Eau gazeuse'];
        $products = array_map(fn (string $name): CourseProduct => $this->product($user, $name, $salty, null), $names);
        $list = (new CourseShoppingList())->setUser($user)->setName('Liste');
        foreach ([...$products, $this->product($user, 'Sel', $family('Autres'), null), $this->product($user, 'Jus', $family('Boissons'), null), $this->product($user, 'Steak', $family('Viandes & Poissons'), null)] as $product) {
            $list->addItem((new CourseShoppingListItem())->setProduct($product)->setDesiredQuantity(1)->setUnit(CourseProduct::UNIT_PIECE));
        }
        $this->entityManager->persist($list);
        foreach ($stores as $store) {
            $this->receipt($user, $store, '2026-12-10', array_map(static fn (CourseProduct $product, string $name): array => [$name, $product, 2.0], $products, $names));
        }
        $this->entityManager->flush();
        static::getContainer()->get(CoursePriceBook::class);
        static::getContainer()->get(CourseCatalog::class)->reset();
        $sortedNames = ['Agneau', 'eau', 'Eau gazeuse', 'Épinards', 'Œufs', 'Zèbre'];
        $sortedStores = ['Auchan', 'bofrost*', 'dm', 'Écomarché', 'Super U'];
        $only = static fn (array $all, array $wanted): array => array_values(array_filter(array_map('trim', $all), static fn (string $one): bool => in_array($one, $wanted, true)));

        $analytics = static::getContainer()->get(\App\Service\Course\CourseProductPriceAnalyticsService::class);
        self::assertSame($sortedNames, array_column($analytics->storeCatalog($user, $stores[0]), 'name'), 'Page d\'un magasin');
        self::assertSame($sortedStores, array_column($analytics->labelsByChain($user, $products[0]), 'chain'), 'Libellés selon l\'enseigne');
        $items = static::getContainer()->get(\App\Service\Course\CourseShoppingListOptimizer::class)->plan($user, $list)['items'];
        self::assertSame(['Jus', ...$sortedNames, 'Steak', 'Sel'], array_column($items, 'name'), 'Liste de courses: les familles, puis les noms');

        $this->client->loginUser($user);
        $options = function (string $url, string $select) : array {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);

            return $crawler->filter($select . ' option')->each(static fn ($node): string => trim($node->text()));
        };
        self::assertSame($sortedNames, $only($options('/courses/offers', 'select[name="product"]'), $sortedNames), 'Offres: articles');
        self::assertSame($sortedStores, $only($options('/courses/offers', 'select[name="store"]'), $sortedStores), 'Offres: magasins');
        self::assertSame($sortedStores, $only($options('/courses/card/p' . $products[0]->getPublicId(), 'select[name="store"]'), $sortedStores), 'Fiche: prix vu en rayon');
        // Les categories de la Banque suivent l'ordre des listes de la Banque (BankChoiceProvider): « Divers » a sa
        // place alphabetique.
        $bank = ['À classer', 'Alimentation', 'Divers', 'Épargne retraite', 'Vélo', 'Voitures', 'Zoo'];
        self::assertSame($bank, $only($options('/courses/categories/' . $salty->getPublicId() . '/edit', 'select'), $bank), 'Famille: catégorie de la Banque');
        $compare = $this->client->request('GET', '/courses/analytics/compare', ['k' => ['p' . $products[0]->getPublicId()]], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame($sortedStores, $only($compare->filter('tbody th')->each(static fn ($node): string => (string) preg_replace('/^\S{2} (?=\S)|\s*\(pas d\'habitude\)$/u', '', trim($node->text()))), $sortedStores), 'Comparer: enseignes');

        // Aucun tri de noms ecrit a la main dans les Courses: tout passe par CourseOrder (BankNaturalSorter garde les
        // accents).
        $root = dirname(__DIR__, 2) . '/src/';
        $scripts = dirname(__DIR__, 2) . '/assets/';
        foreach ([...glob($scripts . 'alpine/shop/*.js') ?: [], ...glob($scripts . 'alpine/course_*.js') ?: [], ...glob($scripts . 'controllers/course_*.js') ?: []] as $file) {
            self::assertDoesNotMatchRegularExpression('/localeCompare\([^,()]*\)/', (string) file_get_contents($file), basename($file) . ' : comparer les noms en français');
        }
        foreach ([...glob($root . 'Service/Course/*.php') ?: [], ...glob($root . 'Service/Course/*/*.php') ?: [], ...glob($root . 'Controller/*Course*.php') ?: [], ...glob($root . 'Repository/Course*.php') ?: [], ...glob($root . 'Command/Course*.php') ?: [], ...glob($root . 'Twig/Course*.php') ?: []] as $file) {
            self::assertDoesNotMatchRegularExpression('/\bu?a?sort\(\$(?:names|found)\)|\[\'name\'\]\] <=>/', (string) file_get_contents($file), basename($file) . ' : trier les noms avec CourseOrder');
            if (basename($file) !== 'CourseOrder.php') {
                self::assertDoesNotMatchRegularExpression('/strcasecmp|strnat|SORT_NATURAL|BankNaturalSorter|strcmp\(\$a->getName|\[\'name\'\]\)?\] <=>/', (string) file_get_contents($file), basename($file));
            }
        }
    }

    public function testTheCommandAlignsEachTypeOnTheFamilyOfMostOfItsArticles(): void
    {
        [$user, $salty, $dairy] = $this->fixture('aligner');
        static::getContainer()->get(CourseSubcategorySeeder::class)->seed($user);
        $subs = static::getContainer()->get(CourseSubcategoryRepository::class);
        $cheese = Readable::one($subs, 'name', 'Fromages');
        $milkSub = Readable::one($subs, 'name', 'Lait');
        $store = $this->store($user, 'Lidl Exempleville');
        // Majorite: deux articles en cremerie, un en epicerie salee.
        $mimolette = $this->group($user, 'Mimolette');
        $a = $this->product($user, 'MIMO A', $dairy, $mimolette)->setSubcategory($cheese);
        $b = $this->product($user, 'MIMO B', $dairy, $mimolette);
        $c = $this->product($user, 'MIMO C', $salty, $mimolette);
        // Egalite: l'article le plus achete l'emporte.
        $milk = $this->group($user, 'Lait');
        $d = $this->product($user, 'LAIT D', $salty, $milk);
        $e = $this->product($user, 'LAIT E', $dairy, $milk)->setSubcategory($milkSub);
        $this->receipt($user, $store, '2026-10-03', [['LAIT E', $e, 1.00], ['MIMO C', $c, 3.00]]);
        $this->receipt($user, $store, '2026-10-10', [['LAIT E', $e, 1.00]]);
        $this->receipt($user, $store, '2026-10-17', [['LAIT D', $d, 1.00]]);
        // Deja d'accord, ou seul: rien a faire.
        $alone = $this->product($user, 'SEUL', $salty, $this->group($user, 'Seul'));
        $this->entityManager->flush();
        $state = fn (): array => array_map(fn (CourseProduct $product): array => [$this->reloadProduct($product)->getCategory()?->getName(), $this->reloadProduct($product)->getSubcategory()?->getName()], ['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'e' => $e, 'alone' => $alone]);
        $before = $state();

        $tester = new CommandTester((new Application(static::getContainer()->get('kernel')))->find('app:courses:normalise-types'));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('2 type(s) de produit : 2 article(s) changent de famille, 1 de sous-catégorie seulement. Rien n\'a été écrit', preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame($before, $state(), 'Un essai à blanc n\'écrit rien.');

        self::assertSame(0, $tester->execute([]));
        $dairyRow = ['Crèmerie & Produits laitiers', 'Fromages'];
        $milkRow = ['Crèmerie & Produits laitiers', 'Lait'];
        self::assertSame(['a' => $dairyRow, 'b' => $dairyRow, 'c' => $dairyRow, 'd' => $milkRow, 'e' => $milkRow, 'alone' => ['Épicerie salée', null]], $state());
        // Les tickets confirmes ne sont pas reecrits.
        self::assertSame(2, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM course_receipt_line WHERE category_id = ?', [$salty->getId()]));
        // Une seconde fois: plus rien a aligner.
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Rien à aligner', $tester->getDisplay());

        // La regle elle-meme: majorite, puis l'article le plus achete, puis le plus ancien.
        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        [$category, $sub] = CourseProductOrganizer::majority([$products->find($a->getId()), $products->find($alone->getId())], []);
        self::assertSame(['Crèmerie & Produits laitiers', 'Fromages'], [$category?->getName(), $sub?->getName()]);
        self::assertSame([null, null], CourseProductOrganizer::majority([], []));
    }

    private function user(string $username): ?User
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    private function reloadProduct(CourseProduct $product): CourseProduct
    {
        $this->entityManager->clear();

        return static::getContainer()->get(CourseProductRepository::class)->find($product->getId());
    }

    private function reloadGroup(CourseProductGroup $group): CourseProductGroup
    {
        $this->entityManager->clear();

        return static::getContainer()->get(CourseProductGroupRepository::class)->find($group->getId());
    }

    /** Messages affiches apres une action, tous niveaux confondus. */
    private function flashes(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }

    /**
     * @return array{0: User, 1: CourseCategory, 2: CourseCategory} le compte, « Épicerie salée », « Crèmerie & Produits laitiers »
     */
    private function fixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$user, $account, $food] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);
        $this->entityManager->flush();
        $categories = static::getContainer()->get(CourseCategoryRepository::class);

        return [$user, Readable::one($categories, 'name', 'Épicerie salée', ['user' => $user]), Readable::one($categories, 'name', 'Crèmerie & Produits laitiers', ['user' => $user])];
    }

    private function store(User $user, string $name): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain('Lidl')->setCountry('FR');
        $this->entityManager->persist($store);

        return $store;
    }

    private function group(User $user, string $name): CourseProductGroup
    {
        $group = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '');
        $this->entityManager->persist($group);

        return $group;
    }

    private function product(User $user, string $name, CourseCategory $category, ?CourseProductGroup $group): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group);
        $this->entityManager->persist($product);

        return $product;
    }

    /** @param list<array{0: string, 1: CourseProduct, 2: float}> $lines */
    private function receipt(User $user, CourseStore $store, string $date, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $product, $amount]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($amount)->setLineTotal($amount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);

        return $receipt;
    }
}
