<?php

namespace App\Tests\Functional;

use App\Entity\CourseCategory;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShopGesture;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CoursePriceSurveyBuilder;
use App\Service\Course\CourseRebuy;
use App\Tests\Support\RebuyFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « À racheter bientôt »: donnees du bloc, « Ne plus proposer », familles exclues, et la regle « habituel » commune.
 */
final class CourseRebuyTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private RebuyFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = (new User())->setUsername('racheter')->setPassword('test-password')->setEmail('racheter@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->fixture = new RebuyFixture($this->manager, static::getContainer()->get(BankEncryptionService::class), static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        $this->client->loginUser($this->user);
    }

    public function testThePageCarriesTheRhythmsAndSaysWhatIsNotCounted(): void
    {
        $rebuy = $this->config()['rebuy'];
        self::assertSame([0.8, 3, 1, 1], [$rebuy['from'], $rebuy['until'], $rebuy['receipts'], $rebuy['untyped']]);
        $rows = array_column($rebuy['rows'], null, 'key');
        $row = fn (string $name): ?array => $rows[$this->key($name)] ?? null;
        $day = static fn (int $ago): string => (new \DateTimeImmutable('today -' . $ago . ' days'))->format('Y-m-d');
        // Le ticket pas encore relu (hier) ne compte pas.
        self::assertEquals(['key' => $this->key('Lait'), 'every' => 9, 'last' => $day(11), 'qty' => 6, 'unit' => 'piece'], $row('Lait'));
        self::assertEquals(['key' => $this->key('Pommes'), 'every' => 7, 'last' => $day(8), 'qty' => 1.2, 'unit' => 'kg'], $row('Pommes'));
        self::assertSame([null, null], [$row('Beurre doux')['qty'], $row('Beurre doux')['unit']]);
        self::assertNull($row('Riz'));
        self::assertNull($row('Thé'));
        $due = array_filter($rows, static fn (array $one): bool => CourseRebuy::due((float) $one['every'], $one['last'], $day(0)));
        self::assertEqualsCanonicalizing(array_map($this->key(...), ['Café', 'Lait', 'Pommes', 'Beurre doux', 'Œufs', 'Savon', 'Farine']), array_keys($due));
        // La page Catalogue n'a pas ce bloc.
        self::assertNull($this->config('/courses/products')['rebuy']);
    }

    public function testWhatIsTickedInAnOpenListIsSentUntilTheListIsFinishedOrArchived(): void
    {
        self::assertSame([], $this->config()['rebuy']['ticked']);
        $list = (new CourseShoppingList())->setUser($this->user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($this->fixture->types['Lait'])->setChecked(true));
        // Une ligne qui porte un article compte pour son type; une ligne pas cochee ne compte pas.
        $list->addItem((new CourseShoppingListItem())->setProduct($this->fixture->articles['Savon'])->setChecked(true));
        $list->addItem((new CourseShoppingListItem())->setGroup($this->fixture->types['Café']));
        $this->manager->persist($list);
        // Une liste plus recente est affichee: l'autre reste ouverte, ses coches comptent toujours.
        $this->manager->persist((new CourseShoppingList())->setUser($this->user)->setName('Dimanche'));
        $this->manager->flush();
        $id = $list->getPublicId();
        // Le jour de la coche: celui du dernier geste « cocher », meme envoye plus tard; sans geste garde, celui de la
        // ligne.
        $item = $list->getItems()->first() ?: self::fail('Ligne absente.');
        foreach ([12 => 'check', 9 => 'check', 2 => 'qty'] as $ago => $op) {
            $this->manager->persist((new CourseShopGesture())->setUser($this->user)->setShoppingList($list)->setItemPublicId($item->getPublicId())->setOp($op)->setGestureId('test-' . $ago)->setMadeAtMs((int) strtotime('today -' . $ago . ' days noon') * 1000));
        }
        $this->manager->flush();
        $config = $this->config();
        self::assertSame(7, $config['rebuy']['tickDays']);
        self::assertEquals([$this->key('Lait') => date('Y-m-d', strtotime('today -9 days')), $this->key('Savon') => date('Y-m-d')], $config['rebuy']['ticked'][$id]['days']);
        $this->client->request('GET', '/courses/shop/lists/' . $id . '/state');
        $days = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['items'], 'tickedOn', 'key');
        self::assertSame([date('Y-m-d', strtotime('today -9 days')), null], [$days[$this->key('Lait')], $days[$this->key('Café')]]);
        // Apres une requete, la liste est relue: le gestionnaire a ete vide.
        $list = $this->manager->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $id]) ?? self::fail('Liste absente.');
        $list->markCompleted();
        $this->manager->flush();
        self::assertArrayNotHasKey($id, $this->config()['rebuy']['ticked']);
        $list = $this->manager->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $id]) ?? self::fail('Liste absente.');
        $list->reopen();
        $list->archive();
        $this->manager->flush();
        self::assertArrayNotHasKey($id, $this->config()['rebuy']['ticked']);
    }

    public function testAnArchivedReceiptNoLongerCounts(): void
    {
        $this->fixture->receipt('Riz', 20, 1, 'piece', true)->archive();
        $this->manager->flush();
        self::assertNotContains($this->key('Riz'), array_column($this->config()['rebuy']['rows'], 'key'));
        $this->fixture->receipt('Riz', 20, 1, 'piece', true);
        $this->manager->flush();
        self::assertContains($this->key('Riz'), array_column($this->config()['rebuy']['rows'], 'key'));
    }

    public function testATypeIsHiddenThenRestoredFromItsCard(): void
    {
        $key = $this->key('Lait');
        $url = '/courses/card/' . $key;
        $token = $this->config()['token'];
        $this->client->request('POST', $url . '/rebuy', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], '{"hidden":true}');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url . '/rebuy', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], '{"hidden":true}');
        self::assertResponseIsSuccessful();
        self::assertNotContains($key, array_column($this->config()['rebuy']['rows'], 'key'));

        $card = $this->client->request('GET', $url)->filter('[data-card-rebuy]');
        self::assertStringContainsString('Vous avez choisi le ' . date('d/m/Y') . ' de ne plus voir ce type proposé', $card->text());
        $form = $card->selectButton('Le proposer à nouveau')->form();
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertContains($key, array_column($this->config()['rebuy']['rows'], 'key'));
        $text = $this->client->request('GET', $url)->filter('[data-card-rebuy]')->text();
        self::assertStringContainsString('Acheté tous les 9 jours environ (3 jours d\'achat sur les 12 derniers mois).', $text);
        // Dernier achat il y a 11 jours, rythme de 9: du huitieme au vingt-septieme jour.
        self::assertStringContainsString(sprintf('du %s au %s', date('d/m/Y', strtotime('today -3 days')), date('d/m/Y', strtotime('today +16 days'))), $text);
        self::assertStringContainsString('il y en a 2', $this->client->request('GET', '/courses/card/' . $this->key('Riz'))->filter('[data-card-rebuy]')->text());
        // Un article sans type n'a pas ce choix.
        self::assertCount(0, $this->client->request('GET', '/courses/card/p' . $this->fixture->articles['Huile']->getPublicId())->filter('[data-card-rebuy]'));
    }

    public function testRenamingATypeKeepsTheChoice(): void
    {
        $this->fixture->types['Lait']->setRebuyHiddenAt(new \DateTime('2026-12-01'));
        $this->manager->flush();
        $this->client->request('POST', '/courses/card/' . $this->key('Lait') . '/settings', ['_token' => $this->config()['token'], 'name' => 'Lait de vache']);
        self::assertResponseIsSuccessful();
        $new = substr(json_decode((string) $this->client->getResponse()->getContent(), true)['key'], 1);
        self::assertNotSame($this->fixture->types['Lait']->getPublicId(), $new);
        $this->manager->clear();
        self::assertSame('2026-12-01', $this->manager->getRepository(CourseProductGroup::class)->findOneBy(['publicId' => $new])?->getRebuyHiddenAt()?->format('Y-m-d'));
    }

    public function testAFamilyIsExcludedFromTheSettings(): void
    {
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertCount(0, $crawler->filter('#racheter input[type=checkbox][checked]'));
        $hygiene = $this->fixture->articles['Savon']->getCategory();
        self::assertInstanceOf(CourseCategory::class, $hygiene);
        $crawler->filter('#racheter input[type=checkbox]')->each(static function ($box) use ($hygiene): void {
            if ($box->attr('value') === $hygiene->getPublicId()) {
                $box->getNode(0)->setAttribute('checked', 'checked');
            }
        });
        $this->client->submit($crawler->selectButton('Enregistrer les réglages')->form());
        self::assertResponseRedirects('/courses/settings');
        self::assertCount(1, $this->client->followRedirect()->filter('#racheter input[type=checkbox][checked]'));
        $keys = array_column($this->config()['rebuy']['rows'], 'key');
        self::assertNotContains($this->key('Savon'), $keys);
        self::assertContains($this->key('Lait'), $keys);
        self::assertStringContainsString('sa famille « Hygiène & Beauté » est exclue', $this->client->request('GET', '/courses/card/' . $this->key('Savon'))->filter('[data-card-rebuy]')->text());
        // Un envoi sans ces cases (page plus ancienne) ne remet rien a zero.
        $this->client->request('POST', '/courses/settings', ['_token' => $crawler->filter('form input[name="_token"]')->last()->attr('value')]);
        self::assertNotContains($this->key('Savon'), array_column($this->config()['rebuy']['rows'], 'key'));
    }

    public function testHabitualMeansTwoDifferentDaysEverywhere(): void
    {
        $items = array_column($this->config()['catalog']['items'], null, 'name');
        // The: deux lignes le meme jour. Riz: deux jours.
        self::assertSame([1, false, 2, true], [$items['Thé']['recent'], $items['Thé']['usual'], $items['Riz']['recent'], $items['Riz']['usual']]);
        $names = array_map(static fn (array $row): string => $row['entry']['name'], static::getContainer()->get(CoursePriceSurveyBuilder::class)->select($this->user, CoursePriceSurveyBuilder::SCOPE_USUAL));
        self::assertContains('Riz', $names);
        self::assertNotContains('Thé', $names);
        self::assertStringContainsString('achetés au moins 2 jours différents en 6 mois', $this->client->request('GET', '/courses/price-survey')->filter('form')->first()->text());
    }

    public function testTwoArticlesOfATypeBoughtTheSameDayMakeOneDay(): void
    {
        // Un second article du type The, achete le meme jour que le premier: toujours un seul jour d'achat pour le
        // type.
        $this->fixture->articles['Huile']->setGroup($this->fixture->types['Thé']);
        $this->manager->flush();
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        // Huile: il y a 30, 20 et 10 jours; The: il y a 10 jours.
        self::assertSame(3, $catalog->build($this->user)['entries'][$this->key('Thé')]['recent']);
    }

    private function key(string $name): string
    {
        return 'g' . $this->fixture->types[$name]->getPublicId();
    }

    /** @return array<string, mixed> */
    private function config(string $url = '/courses'): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return json_decode($crawler->filter('#course-shop-config')->text(null, false), true, 512, JSON_THROW_ON_ERROR);
    }
}
