<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseChainRepository;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseShoppingListRepository;
use App\Repository\CourseStoreRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseStoreDeduplicator;
use App\Service\Course\CourseStoreManager;
use App\Service\Course\CourseStoreMatcher;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\CourseUnits;
use App\Service\Course\External\CourseChainLogoService;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Preparation des courses par nom usuel: prix ramenes a une unite de comparaison, liste chiffree dans
 * chaque magasin, fiche d'un produit, photos, articles a completer, rangement du catalogue par Claude
 * (service remplace par une reponse connue), magasins en double, logos et prix du jour.
 * Tout est invente: aucun extrait d'un vrai ticket.
 */
final class CourseShopTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        FakeOpenServicesHttpClient::$responses = [];
        FakeOpenServicesHttpClient::$requests = [];
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testComparisonUnitsBringEveryPriceToTheSameUnit(): void
    {
        $content = static fn (float $quantity, string $unit): array => ['quantity' => $quantity, 'unit' => $unit];
        // Un fromage de 250 g a 3,00 € la piece et le meme vendu au poids se lisent tous deux au kilo.
        self::assertSame(12.0, CourseUnits::compare(3.00, 'piece', $content(250, 'g'), null, 'kg')['price']);
        self::assertSame(11.5, CourseUnits::compare(11.50, 'kg', null, null, 'kg')['price']);
        // Sans contenance, le prix ne peut pas etre ramene au kilo: il n'est pas invente.
        self::assertNull(CourseUnits::compare(3.00, 'piece', null, null, 'kg'));
        // Un liquide ne se compare pas au kilo.
        self::assertNull(CourseUnits::compare(1.00, 'piece', $content(1, 'l'), null, 'kg'));
        // A l'unite comptee: six œufs, ou un "lot de 40" qui dit deja le nombre.
        self::assertSame(['price' => 0.3, 'unit' => 'unit', 'label' => 'œuf', 'exact' => true], CourseUnits::compare(1.80, 'piece', null, 6.0, 'unit', 'œuf'));
        self::assertSame(0.5, CourseUnits::compare(20.00, 'piece', $content(40, 'piece'), null, 'unit', 'couche')['price']);
        self::assertNull(CourseUnits::compare(1.80, 'piece', null, null, 'unit', 'œuf'));
        // Sans unite choisie: au kilo si la contenance le permet, sinon tel que vendu.
        self::assertSame(['price' => 2.0, 'unit' => 'kg', 'label' => 'kg', 'exact' => false], CourseUnits::compare(1.00, 'piece', $content(500, 'g'), null, null));
        self::assertSame('piece', CourseUnits::compare(1.00, 'piece', null, null, null)['unit']);
        self::assertSame('0,30 € / œuf', CourseUnits::price(0.3, 'œuf'));
        self::assertSame('0,009 € / lingette', CourseUnits::price(0.009, 'lingette'));

        // Enseignes: un Drive compte avec son enseigne; les accents, tirets et espaces ne comptent pas.
        self::assertSame('Auchan', CourseChains::canonical('Auchan Drive'));
        self::assertSame(CourseChains::key('AUCHAN'), CourseChains::key('AuchanDrive'));
        self::assertSame('Exempleville-sur-Mer', CourseChains::commune('Super U Exempleville-sur-Mer', 'Super U'));
        self::assertTrue(CourseChains::sameShop('Super U Exempleville', 'Super U', 'Super U Exémpleville', 'Super U'));
        self::assertTrue(CourseChains::sameShop('AuchanDrive Exempleville', 'Auchan', 'Auchan Drive Exempleville-Sur-Mer', 'Auchan Drive'));
        // L'hypermarche et son Drive restent deux magasins, comme deux communes differentes.
        self::assertFalse(CourseChains::sameShop('Auchan Exempleville', 'Auchan', 'Auchan Drive Exempleville', 'Auchan Drive'));
        self::assertFalse(CourseChains::sameShop('Lidl Exempleville', 'Lidl', 'Lidl Autreville', 'Lidl'));
    }

    public function testAListByUsualNameIsCostedInEachShopAndBothWays(): void
    {
        [$user, $pasta, $eggs, $articles, $stores] = $this->catalogueFixture('liste');
        $this->client->loginUser($user);

        // Le catalogue: deux enseignes pour trois magasins (le Drive compte avec Auchan), prix au kilo.
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $entry = $catalog->entry($user, 'g' . $pasta->getPublicId());
        self::assertNotNull($entry);
        self::assertSame(['kg', 'kg', 1], [$entry['unit'], $entry['unitLabel'], $entry['missing']]);
        $prices = [];
        foreach ($catalog->chainPrices($user, $entry) as $row) {
            $prices[$row['chain']['name']] = [$row['text'], $row['comparable']];
        }
        // Lidl: 0,89 € les 500 g; Auchan: le paquet d'un kilo a 2,10 € (l'article du Drive, sans contenance, ne se compare pas).
        self::assertSame(['Lidl' => ['1,78 € / kg', true], 'Auchan' => ['2,10 € / kg', true]], $prices);
        $eggEntry = $catalog->entry($user, 'g' . $eggs->getPublicId());
        self::assertSame(['0,25 € / œuf', '0,30 € / œuf'], array_column($catalog->chainPrices($user, $eggEntry), 'text'));

        // L'ecran de preparation porte le catalogue et les deux lectures.
        $crawler = $this->client->request('GET', '/courses');
        self::assertResponseIsSuccessful();
        $config = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Coquillettes', 'Œufs'], array_column($config['catalog']['items'], 'name'));
        self::assertNull($config['state']);
        $token = $config['token'];
        $post = function (string $url, array $body) use ($token): array {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode($body));

            return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
        };

        // Sans jeton, rien ne passe.
        $this->client->request('POST', '/courses/shop/add', [], [], ['CONTENT_TYPE' => 'application/json'], '{"key":"x"}');
        self::assertResponseStatusCodeSame(403);

        // Premier ajout: la liste se cree. Deux paquets de coquillettes, une boite d'œufs, un article libre.
        $state = $post('/courses/shop/add', ['key' => 'g' . $pasta->getPublicId(), 'quantity' => 2]);
        self::assertResponseIsSuccessful();
        $listId = $state['list']['id'];
        $state = $post('/courses/shop/add', ['list' => $listId, 'key' => 'g' . $eggs->getPublicId()]);
        $state = $post('/courses/shop/add', ['list' => $listId, 'label' => 'Bougies d\'anniversaire']);
        self::assertSame(3, $state['count']);
        $byName = array_column($state['items'], null, 'name');
        $ids = [];
        foreach ($stores as $name => $store) {
            $ids[$name] = $store->getPublicId();
        }
        // A la piece: 2 x 0,89 € chez Lidl, 2 x 2,10 € chez Auchan, 2 x 0,79 € au Drive.
        self::assertSame(1.78, $byName['Coquillettes']['prices'][$ids['Lidl Exempleville']]['total']);
        self::assertSame(4.2, $byName['Coquillettes']['prices'][$ids['Auchan Exempleville']]['total']);
        self::assertSame(1.58, $byName['Coquillettes']['prices'][$ids['Auchan Drive Exempleville']]['total']);
        // Le second Lidl n'a aucun ticket: il reprend le prix de l'enseigne, et le dit.
        self::assertSame('Lidl Exempleville', $byName['Coquillettes']['prices'][$ids['Lidl Autreville']]['borrowed']);
        self::assertTrue($byName['Bougies d\'anniversaire']['free']);
        self::assertSame([], $byName['Bougies d\'anniversaire']['prices']);
        // Lecture "un seul magasin": les deux Lidl au meme total ne font qu'une ligne; l'article libre manque partout.
        $single = array_column($state['single'], null, 'name');
        self::assertArrayNotHasKey('Lidl Autreville', $single);
        self::assertSame([3.58, 2, ['Bougies d\'anniversaire']], [$single['Lidl Exempleville']['total'], $single['Lidl Exempleville']['covered'], $single['Lidl Exempleville']['missing']]);
        // Parcours en un magasin: le plus complet puis le moins cher, Lidl (3,58 €). En deux magasins, sur les memes
        // articles: coquillettes au Drive (1,58 €), œufs chez Lidl (1,80 €), soit 0,20 € de moins. Pas de troisieme magasin utile.
        self::assertSame([1, 2], array_column($state['routes'], 'count'));
        self::assertSame(['Lidl Exempleville', 3.58, null], [$state['routes'][0]['stores'][0]['name'], $state['routes'][0]['total'], $state['routes'][0]['gain']]);
        self::assertSame([3.38, 0.2, 0.2, 0], [$state['routes'][1]['total'], $state['routes'][1]['gain'], $state['routes'][1]['saving'], $state['routes'][1]['extra']]);
        self::assertSame([$ids['Auchan Drive Exempleville'], $ids['Lidl Exempleville']], [$state['routes'][1]['assign'][$byName['Coquillettes']['id']], $state['routes'][1]['assign'][$byName['Œufs']['id']]]);
        self::assertSame(['Bougies d\'anniversaire'], $state['routes'][1]['missing']);
        self::assertSame(['Bougies d\'anniversaire'], $state['unpriced']);
        // 0,20 € de gain ne justifie pas un second magasin (reglage: 3,00 €): le parcours conseille reste en un magasin.
        self::assertSame([1, 2, 3.0], [$state['advised'], $state['maxStores'], (float) $state['minGain']]);
        // Des que le gain minimal est abaisse, le second magasin est conseille; jamais plus que le nombre de magasins des reglages.
        $tune = static function (callable $change) use ($user): void {
            // Le noyau a redemarre entre deux requetes: les reglages se changent par le gestionnaire en cours.
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $change(static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($manager->getRepository(\App\Entity\User::class)->find($user->getId())));
            $manager->flush();
        };
        $tune(static fn (\App\Entity\CourseSettings $settings) => $settings->setRouteMinGain(0.2));
        self::assertSame(2, $post('/courses/shop/lists/' . $listId, [])['advised']);
        $tune(static fn (\App\Entity\CourseSettings $settings) => $settings->setRouteMaxStores(1));
        self::assertSame(1, $post('/courses/shop/lists/' . $listId, [])['advised']);
        $tune(static fn (\App\Entity\CourseSettings $settings) => $settings->setRouteMaxStores(2)->setRouteMinGain(3));

        // Le meme produit ajoute deux fois augmente la quantite; au kilo, le Drive (contenance inconnue) n'est plus chiffre.
        $state = $post('/courses/shop/add', ['list' => $listId, 'key' => 'g' . $pasta->getPublicId()]);
        $line = array_column($state['items'], null, 'name')['Coquillettes'];
        self::assertSame(3.0, (float) $line['qty']);
        $state = $post('/courses/shop/lists/' . $listId . '/items/' . $line['id'], ['unit' => 'kg', 'quantity' => 1]);
        $line = array_column($state['items'], null, 'name')['Coquillettes'];
        self::assertSame([1.78, 2.1], [$line['prices'][$ids['Lidl Exempleville']]['total'], $line['prices'][$ids['Auchan Exempleville']]['total']]);
        self::assertArrayNotHasKey($ids['Auchan Drive Exempleville'], $line['prices']);
        $state = $post('/courses/shop/lists/' . $listId . '/items/' . $line['id'], ['article' => $articles['panzani']->getPublicId()]);
        $line = array_column($state['items'], null, 'name')['Coquillettes'];
        // Restreinte a l'article Panzani, la ligne n'a de prix que dans l'enseigne ou il a ete achete: le Drive reprend celui de l'hypermarche, en le disant.
        $where = array_keys($line['prices']);
        sort($where);
        $expected = [$ids['Auchan Exempleville'], $ids['Auchan Drive Exempleville']];
        sort($expected);
        self::assertSame($expected, $where);
        self::assertNull($line['prices'][$ids['Auchan Exempleville']]['borrowed']);
        self::assertSame('Auchan Exempleville', $line['prices'][$ids['Auchan Drive Exempleville']]['borrowed']);
        self::assertSame('Panzani 1 kg', $line['detail']);

        // En magasin: cocher, puis retirer les articles pris, terminer.
        $state = $post('/courses/shop/lists/' . $listId . '/items/' . $line['id'], ['checked' => true]);
        self::assertSame(1, $state['checked']);
        $state = $post('/courses/shop/lists/' . $listId, ['removeChecked' => true, 'name' => 'Courses du samedi', 'completed' => true]);
        self::assertSame([2, 'Courses du samedi', true], [$state['count'], $state['list']['name'], $state['list']['completed']]);
        // Une liste terminee n'est plus "la liste en cours": l'accueil en proposera une nouvelle.
        $crawler = $this->client->request('GET', '/courses');
        self::assertNull(json_decode($crawler->filter('#course-shop-config')->text(), true)['state']);
        $this->client->request('GET', '/courses/shopping-lists/' . $listId);
        self::assertResponseIsSuccessful();
        // La recherche des prix du jour est reservee au mode avance des reglages; activee, elle ne part pas sans cle Claude.
        self::assertFalse($config['dayPrices']);
        $state = $post('/courses/shop/lists/' . $listId . '/prices', ['stores' => [$ids['Lidl Exempleville']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('mode avancé', $state['error']);
        $tune(static fn (\App\Entity\CourseSettings $settings) => $settings->setDayPricesEnabled(true));
        $state = $post('/courses/shop/lists/' . $listId . '/prices', ['stores' => [$ids['Lidl Exempleville']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('configurée', $state['error']);
    }

    public function testTheCardShowsPricesAndTakesContentsPicturesAndSettings(): void
    {
        [$user, $pasta, , $articles] = $this->catalogueFixture('fiche');
        static::getContainer()->get(CourseSubcategorySeeder::class)->seed($user);
        $this->client->loginUser($user);
        $key = 'g' . $pasta->getPublicId();

        // La meme adresse rend la fiche seule pour la fenetre, ou une page complete.
        $crawler = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('nav')->count());
        $text = $crawler->text();
        self::assertStringContainsString('1,78 € / kg', $text);
        self::assertStringContainsString('COQUILLETTES 500G', $text);
        self::assertStringContainsString('Il manque la contenance', $text);
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        $page = $this->client->request('GET', '/courses/card/' . $key);
        self::assertGreaterThan(0, $page->filter('nav')->count());

        // La page "Articles a completer" liste l'article sans contenance; une fois saisie, son prix se compare.
        $crawler = $this->client->request('GET', '/courses/complete');
        self::assertStringContainsString('Articles à compléter (1)', $crawler->filter('h1')->text());
        $this->client->request('POST', '/courses/complete', ['_token' => $token, 'rows' => [$articles['drive']->getPublicId() => ['quantity' => '500', 'unit' => 'g']]], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(['ok' => true, 'saved' => 1], json_decode((string) $this->client->getResponse()->getContent(), true));
        $products = static::getContainer()->get(CourseProductRepository::class);
        $drive = $products->find($articles['drive']->getId());
        self::assertSame([500.0, 'g', 'user'], [$drive->getPackageQuantity(), $drive->getContentUnit(), $drive->getContentSource()]);
        $crawler = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        // 0,79 € les 500 g: 1,58 € le kilo, le moins cher de l'enseigne Auchan.
        self::assertStringContainsString('1,58 € / kg', $crawler->text());
        self::assertStringNotContainsString('Il manque la contenance', $crawler->text());

        // Photo envoyee par l'utilisateur: reduite, gardee dans la base, servie a son seul proprietaire.
        $path = tempnam(sys_get_temp_dir(), 'photo');
        $image = imagecreatetruecolor(1200, 800);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 120, 40));
        imagepng($image, $path);
        $this->client->request('POST', '/courses/card/' . $key . '/picture', ['_token' => $token], ['picture' => new UploadedFile($path, 'photo.png', 'image/png', null, true)], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(['ok' => true, 'key' => $key], json_decode((string) $this->client->getResponse()->getContent(), true));
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        $ref = $groups->find($pasta->getId())->getPictureRef();
        self::assertNotNull($ref);
        $this->client->request('GET', '/courses/pictures/' . $ref);
        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $this->client->getResponse()->headers->get('Content-Type'));
        [$width, $height] = getimagesizefromstring((string) $this->client->getResponse()->getContent());
        self::assertSame([480, 320], [$width, $height]);
        $crawler = $this->client->request('GET', '/courses');
        $items = array_column(json_decode($crawler->filter('#course-shop-config')->text(), true)['catalog']['items'], null, 'name');
        self::assertSame('/courses/pictures/' . $ref, $items['Coquillettes']['image']);
        // Un fichier qui n'est pas une image est refuse avec une phrase claire.
        file_put_contents($path, 'pas une image');
        $this->client->request('POST', '/courses/card/' . $key . '/picture', ['_token' => $token], ['picture' => new UploadedFile($path, 'note.txt', 'text/plain', null, true)], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(422);
        // Un autre compte ne voit ni l'image ni la fiche.
        $other = (new User())->setUsername('autre')->setPassword('test-password')->setEmail('autre@example.test')->setEmailVerified(true);
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $this->client->loginUser($other);
        $this->client->request('GET', '/courses/pictures/' . $ref);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/courses/card/' . $key);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser(static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => 'fiche']));
        // Nouvelle session, nouveau jeton: il est relu dans la fiche.
        $token = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])->filter('input[name="_token"]')->first()->attr('value');

        // Sous-categorie, unite de comparaison, puis un nouveau nom usuel: la fiche change d'adresse.
        $subs = static::getContainer()->get(CourseSubcategoryRepository::class);
        $sub = $subs->findOneBy(['name' => 'Pâtes, Riz & Féculents']);
        self::assertNotNull($sub);
        $this->client->request('POST', '/courses/card/' . $key . '/settings', ['_token' => $token, 'name' => 'Coquillettes', 'subcategory' => $sub->getPublicId(), 'compareUnit' => 'piece', 'compareLabel' => ''], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(['ok' => true, 'key' => $key], json_decode((string) $this->client->getResponse()->getContent(), true));
        $group = $groups->find($pasta->getId());
        self::assertSame(['piece', true], [$group->getCompareUnit(), $group->isCompareByUser()]);
        self::assertSame('Pâtes, Riz & Féculents', $products->find($articles['lidl']->getId())->getSubcategory()?->getName());
        $this->client->request('POST', '/courses/card/' . $key . '/settings', ['_token' => $token, 'name' => 'Pâtes coquillettes'], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotSame($key, $answer['key']);
        $this->client->request('GET', '/courses/card/' . $answer['key'], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSelectorTextContains('h2', 'Pâtes coquillettes');
        // L'ancien nom n'existe plus; la photo et l'unite ont suivi.
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        self::assertTrue($groups->find($pasta->getId())->isArchived());
        $renamed = $groups->findOneForUserByPublicId($this->client->getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => 'fiche']), substr($answer['key'], 1));
        self::assertSame([$ref, 'piece'], [$renamed->getPictureRef(), $renamed->getCompareUnit()]);

        // Les pages du catalogue et des familles s'affichent avec ces donnees.
        foreach (['/courses/products', '/courses/categories', '/courses/analytics', '/courses/analytics/compare?k[]=' . $answer['key'], '/courses/stores', '/courses/dashboard', '/courses/products/detail'] as $url) {
            // La comparaison n'est servie qu'aux appels de fond (sinon, retour a la page).
            str_contains($url, '/compare') ? $this->client->xmlHttpRequest('GET', $url) : $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
    }

    public function testTheTidyPassHarmonisesNamesFilesSubcategoriesAndCompletesSureContents(): void
    {
        [$user] = $this->fixture('rangement');
        $salty = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $small = $this->group($user, 'Coquillettes 500 g');
        $large = $this->group($user, 'Coquillettes Panzani 1 kg');
        $rice = $this->group($user, 'Riz basmati 1 kg');
        $chosen = $this->group($user, 'Sel fin')->setCompare('piece')->setCompareByUser(true);
        $a = $this->product($user, 'COQUILLETTES 500G', $salty, $small)->setPackageQuantity(500)->setContentUnit('g');
        $b = $this->product($user, 'PANZANI COQUIL.', $salty, $large);
        $c = $this->product($user, 'RIZ BASMATI', $salty, $rice);
        $d = $this->product($user, 'SEL FIN', $salty, $chosen);
        $e = $this->product($user, 'ART 0815', $salty, null);
        $this->receipt($user, $lidl, '2026-10-03', [['COQUILLETTES 500G', $a, 0.89], ['PANZANI COQUIL.', $b, 2.10], ['RIZ BASMATI', $c, 1.99], ['SEL FIN', $d, 0.45], ['ART 0815', $e, 3.00]]);
        // Une ligne de liste et rien d'autre ne doit se perdre quand deux noms n'en font plus qu'un.
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($large)->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            self::assertSame('record_groups', $tool);
            $groups = json_decode(substr($instruction, (int) strpos($instruction, '[{"id"')), true, 512, JSON_THROW_ON_ERROR);
            $answers = [
                'Coquillettes 500 g' => ['Coquillettes', 'kg', null, [500, 'g', null, 'high']],
                'Coquillettes Panzani 1 kg' => ['coquillettes', 'kg', null, [1, 'kg', null, 'high']],
                // Contenance probable mais pas sûre: elle n'est pas enregistree.
                'Riz basmati 1 kg' => ['Riz basmati', 'kg', null, [1, 'kg', null, 'medium']],
                'Sel fin' => ['Sel fin', 'kg', null, [null, null, null, 'low']],
                'ART 0815' => [null, 'piece', null, [null, null, null, 'low']],
            ];
            $rows = [];
            foreach ($groups as $group) {
                [$name, $unit, $label, $article] = $answers[$group['name']];
                $rows[] = ['id' => $group['id'], 'usual_name' => $name, 'subcategory' => str_contains((string) $name, 'el fin') ? 'Huiles, Vinaigres & Épices' : 'Pâtes, Riz & Féculents', 'compare_unit' => $unit, 'unit_label' => $label,
                    'articles' => [['id' => $group['articles'][0]['id'], 'content_quantity' => $article[0], 'content_unit' => $article[1], 'unit_count' => $article[2], 'confidence' => $article[3]]]];
            }

            return ['groups' => $rows];
        };
        $journal = [];
        $summary = static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user, null, null, static function (string $line) use (&$journal): void {
            $journal[] = trim($line);
        });

        // Une demande pour la seule famille qui a des produits; rien de personnel n'y figure.
        self::assertCount(1, FakeProductAiClient::$asked);
        $sent = FakeProductAiClient::$asked[0]['instruction'];
        self::assertSame(0, FakeProductAiClient::$asked[0]['webSearches']);
        self::assertStringContainsString('Family: Épicerie salée', $sent);
        self::assertStringContainsString('"label":"PANZANI COQUIL."', $sent);
        self::assertStringContainsString('"chain":"Lidl"', $sent);
        self::assertStringNotContainsString('rangement', $sent);
        self::assertStringNotContainsString('Exempleville', $sent);
        self::assertStringNotContainsString('Compte courant', $sent);

        // Renommer un nom usuel existant et en reunir deux attendent l'accord de l'utilisateur.
        self::assertSame([1, 5, 5, 3, 5, 1], [$summary['families'], $summary['groups'], $summary['articles'], $summary['awaiting'], $summary['filed'], $summary['contents']]);
        self::assertContains('à valider : renommer Coquillettes 500 g -> Coquillettes', $journal);
        self::assertContains('à valider : réunir Coquillettes Panzani 1 kg -> Coquillettes', $journal);
        self::assertContains('contenance : PANZANI COQUIL. -> 1 kg', $journal);

        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        $name = fn (?CourseProductGroup $group): ?string => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null;
        // Rien n'a bouge du cote des noms tant que l'utilisateur n'a rien dit.
        self::assertSame(['Coquillettes 500 g', 'Coquillettes Panzani 1 kg'], [$name($products->find($a->getId())->getGroup()), $name($products->find($b->getId())->getGroup())]);
        $this->client->loginUser($this->entityManager->getRepository(User::class)->findOneBy(['username' => 'rangement']));
        $page = $this->client->request('GET', '/courses/journal');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Renommer le nom usuel « Coquillettes 500 g » en « Coquillettes »', $page->filter('#journal-attente')->closest('section')->text());
        self::assertStringContainsString('Réunir le nom usuel « Coquillettes Panzani 1 kg » avec « Coquillettes 500 g »', $page->filter('#journal-attente')->closest('section')->text());
        // Tout le lot est accepte d'un geste (rien de coche).
        $form = $page->filter('#journal-attente')->closest('section')->filter('form')->first();
        $this->client->request('POST', '/courses/journal/decide', ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'batch' => $form->filter('input[name="batch"]')->attr('value'), 'action' => 'accept']);
        self::assertResponseRedirects('/courses/journal');
        $this->entityManager->clear();
        $pastaA = $products->find($a->getId());
        $pastaB = $products->find($b->getId());
        // Deux tailles, un seul nom usuel, compare au kilo; la contenance sûre est posee, et dite deduite.
        self::assertSame($pastaA->getGroup(), $pastaB->getGroup());
        self::assertSame(['Coquillettes', 'kg'], [$name($pastaA->getGroup()), $pastaA->getGroup()->getCompareUnit()]);
        self::assertSame([1.0, 'kg', 'claude'], [$pastaB->getPackageQuantity(), $pastaB->getContentUnit(), $pastaB->getContentSource()]);
        self::assertSame('Pâtes, Riz & Féculents', $pastaB->getSubcategory()?->getName());
        self::assertTrue(static::getContainer()->get(CourseProductGroupRepository::class)->find($large->getId())->isArchived());
        // La ligne de la liste designe le nom garde.
        $kept = static::getContainer()->get(CourseShoppingListRepository::class)->find($list->getId());
        self::assertSame('Coquillettes', $name($kept->getItems()->first()->getGroup()));
        // Une contenance moyennement sûre attend l'utilisateur; un choix de l'utilisateur n'est pas remplace.
        $riceProduct = $products->find($c->getId());
        self::assertSame(['Riz basmati', null], [$name($riceProduct->getGroup()), $riceProduct->getPackageQuantity()]);
        self::assertSame('piece', $products->find($d->getId())->getGroup()->getCompareUnit());
        self::assertSame('Huiles, Vinaigres & Épices', $products->find($d->getId())->getSubcategory()?->getName());
        // L'article que personne ne sait nommer reste sans nom usuel, mais il est range.
        self::assertNull($products->find($e->getId())->getGroup());
        self::assertSame('Pâtes, Riz & Féculents', $products->find($e->getId())->getSubcategory()?->getName());

        $usage = static::getContainer()->get(CourseAiUsageRepository::class)->findOneBy(['purpose' => CourseAiUsage::PURPOSE_TIDY]);
        self::assertSame([CourseAiUsage::STATUS_OK, 5], [$usage->getStatus(), $usage->getProducts()]);
        // Le riz, compare au kilo sans contenance connue, attend dans "Articles a completer".
        $this->client->loginUser($this->entityManager->getRepository(User::class)->findOneBy(['username' => 'rangement']));
        $crawler = $this->client->request('GET', '/courses/complete');
        self::assertStringContainsString('Articles à compléter (1)', $crawler->filter('h1')->text());
        self::assertStringContainsString('RIZ BASMATI', $crawler->filter('tbody')->text());
    }

    public function testShopsWrittenTwiceAreMergedAndLogosAreFetched(): void
    {
        [$user] = $this->fixture('magasins');
        $other = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Autres']);
        $superA = $this->store($user, 'Super U Exempleville', 'Super U', 'FR');
        $superB = $this->store($user, 'Super U Exémpleville', 'Super U', 'FR');
        $drive = $this->store($user, 'Auchan Drive Exempleville-Sur-Mer', 'Auchan Drive', 'FR');
        $driveAgain = $this->store($user, 'AuchanDrive Exempleville', 'Auchan', 'FR');
        $hyper = $this->store($user, 'Auchan Exempleville', 'Auchan', 'FR');
        $thing = $this->product($user, 'ARTICLE', $other, null);
        $this->receipt($user, $superA, '2026-10-01', [['ARTICLE', $thing, 1.00]]);
        $this->receipt($user, $superB, '2026-10-02', [['ARTICLE', $thing, 1.10]]);
        $this->receipt($user, $drive, '2026-10-03', [['ARTICLE', $thing, 1.20]]);
        $this->receipt($user, $drive, '2026-10-04', [['ARTICLE', $thing, 1.20]]);
        $this->receipt($user, $driveAgain, '2026-10-05', [['ARTICLE', $thing, 1.30]]);
        $this->receipt($user, $hyper, '2026-10-06', [['ARTICLE', $thing, 1.40]]);
        $this->entityManager->flush();

        $deduplicator = static::getContainer()->get(CourseStoreDeduplicator::class);
        $plan = $deduplicator->plan($user);
        self::assertSame([['Super U Exempleville', ['Super U Exémpleville']], ['Auchan Drive Exempleville-Sur-Mer', ['AuchanDrive Exempleville']]], array_map(static fn (array $group): array => [$group['keepName'], array_column($group['drops'], 'name')], $plan['sure']));
        self::assertSame([], $plan['proposed']);

        // La page des magasins le signale et reunit d'un bouton.
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/stores');
        self::assertStringContainsString('semblent enregistrés deux fois', $crawler->text());
        $this->client->submit($crawler->filter('form[action$="/courses/stores/tidy"]')->form());
        self::assertResponseRedirects('/courses/stores');
        // Apres une page, les services sont neufs: l'utilisateur est relu chez eux.
        $stores = static::getContainer()->get(CourseStoreRepository::class);
        $user = static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => 'magasins']);
        $deduplicator = static::getContainer()->get(CourseStoreDeduplicator::class);
        $names = array_map(fn (CourseStore $store): string => $this->encryption->decrypt($store->getEncryptedName()), $stores->findActiveForUser($user));
        sort($names);
        self::assertSame(['Auchan Drive Exempleville-Sur-Mer', 'Auchan Exempleville', 'Super U Exempleville'], $names);
        self::assertSame(3, static::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseReceipt::class)->count(['store' => $stores->find($drive->getId())]));
        self::assertSame([], $deduplicator->plan($user)['sure']);

        // A l'import, un en-tete ecrit autrement retrouve son magasin; le Drive et l'hypermarche ne se confondent pas.
        $matcher = static::getContainer()->get(CourseStoreMatcher::class);
        self::assertSame($superA->getId(), $matcher->matchExact($user, 'SUPER U EXEMPLEVILLE')?->getId());
        self::assertSame($superA->getId(), $matcher->matchExact($user, 'Super U Exémpleville')?->getId());
        self::assertSame($drive->getId(), $matcher->matchExact($user, 'Auchan Drive Exempleville')?->getId());
        self::assertSame($hyper->getId(), $matcher->matchExact($user, 'Auchan Exempleville')?->getId());

        // Logos: une fiche d'enseigne pour "Auchan" (Drive compris) et "Super U"; seul le nom de l'enseigne part.
        $logo = imagecreatetruecolor(320, 120);
        imagefill($logo, 0, 0, (int) imagecolorallocate($logo, 220, 30, 30));
        ob_start();
        imagepng($logo);
        $png = (string) ob_get_clean();
        FakeOpenServicesHttpClient::$responses = [
            'search=Auchan' => ['search' => [['id' => 'Q1', 'label' => 'Auchan', 'description' => 'ville imaginaire'], ['id' => 'Q2', 'label' => 'Auchan', 'description' => 'enseigne française de grande distribution']]],
            'ids=Q1%7CQ2' => ['entities' => ['Q1' => ['claims' => ['P154' => [['mainsnak' => ['datavalue' => ['value' => 'Blason.svg']]]]]], 'Q2' => ['claims' => ['P154' => [['mainsnak' => ['datavalue' => ['value' => 'Logo Auchan.svg']]]]]]]],
            'Special:FilePath/Logo_Auchan.svg' => ['__raw' => $png],
            'search=Super' => ['search' => []],
        ];
        $result = static::getContainer()->get(CourseChainLogoService::class)->fetchMissing($user);
        self::assertSame(['found' => ['Auchan'], 'missing' => ['Super U']], $result);
        $chains = static::getContainer()->get(CourseChainRepository::class)->mapForUser($user);
        self::assertSame(['auchan', 'superu'], array_keys($chains));
        self::assertNotNull($chains['auchan']->getPictureRef());
        self::assertNull($chains['superu']->getPictureRef());
        foreach (FakeOpenServicesHttpClient::$requests as $url) {
            self::assertStringNotContainsString('Exempleville', urldecode($url));
            self::assertStringNotContainsString('magasins', urldecode($url));
        }
        $this->client->request('GET', '/courses/pictures/' . $chains['auchan']->getPictureRef());
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(160, getimagesizefromstring((string) $this->client->getResponse()->getContent())[0]);
        // Deja cherche sans succes: pas de nouvelle demande, sauf a le redemander.
        FakeOpenServicesHttpClient::$requests = [];
        static::getContainer()->get(CourseChainLogoService::class)->fetchMissing($user);
        self::assertSame([], FakeOpenServicesHttpClient::$requests);
        $crawler = $this->client->request('GET', '/courses/stores');
        self::assertSame(2, $crawler->filter('img[alt="Logo Auchan"]')->count() + $crawler->filter('td img.course-logo')->count() - 1);
    }

    public function testDayPricesAreSearchedPerShopAndShownWithTheirSource(): void
    {
        [$user, $pasta, $eggs, , $stores] = $this->catalogueFixture('prix');
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($pasta)->setDesiredQuantity(1)->setUnit('piece'));
        $list->addItem((new CourseShoppingListItem())->setGroup($eggs)->setDesiredQuantity(1)->setUnit('piece'));
        $list->addItem((new CourseShoppingListItem())->setEncryptedLabel($this->encryption->encrypt('Bougies'))->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            self::assertSame('record_prices', $tool);
            $row = static fn (string $id, bool $found, ?float $price, ?string $url, string $confidence): array => ['id' => $id, 'found' => $found, 'label' => $found ? 'Coquillettes Combino 500 g' : null, 'price' => $price, 'price_unit' => 'piece', 'content_quantity' => $found ? 500 : null, 'content_unit' => $found ? 'g' : null, 'unit_count' => null, 'discounted' => false, 'source_url' => $url, 'confidence' => $confidence, 'note' => null];

            // Un prix avec sa page; un prix sans page d'origine, qui ne doit pas etre garde.
            return ['prices' => [$row('i1', true, 0.75, 'https://www.lidl.example/coquillettes', 'high'), $row('i2', true, 1.50, null, 'high')]];
        };
        $finder = static::getContainer()->get(CourseDayPriceFinder::class);
        $lines = [];
        $summary = $finder->refresh($user, $list, [$stores['Lidl Autreville']->getPublicId()], null, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        self::assertSame([2, 1, 1, 1], [$summary['items'], $summary['stores'], $summary['found'], $summary['calls']]);

        // Ce qui part: l'enseigne, la commune et le pays du magasin, les noms usuels; ni compte, ni article libre.
        $sent = FakeProductAiClient::$asked[0]['instruction'];
        self::assertStringContainsString('"chain":"Lidl"', $sent);
        self::assertStringContainsString('"town":"Autreville"', $sent);
        self::assertStringContainsString('"usual_name":"Coquillettes"', $sent);
        self::assertStringNotContainsString('Bougies', $sent);
        self::assertStringNotContainsString('prix@', $sent);
        self::assertGreaterThan(0, FakeProductAiClient::$asked[0]['webSearches']);

        $saved = static::getContainer()->get(CoursePriceObservationRepository::class)->findBySource($user, CoursePriceObservation::SOURCE_WEB);
        self::assertCount(1, $saved);
        self::assertSame([0.75, 'https://www.lidl.example/coquillettes', $stores['Lidl Autreville'], CoursePriceObservation::SOURCE_WEB], [$saved[0]->getUnitPrice(), $saved[0]->getSourceUrl(), $saved[0]->getStore(), $saved[0]->getSource()]);
        self::assertSame(CourseAiUsage::PURPOSE_PRICES, static::getContainer()->get(CourseAiUsageRepository::class)->findOneBy(['user' => $user])->getPurpose());

        // Le prix du jour (0,75 € les 500 g, soit 1,50 € le kilo) passe devant le ticket de l'enseigne, avec sa source.
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        $entry = $catalog->entry($user, 'g' . $pasta->getPublicId());
        $row = $catalog->chainPrices($user, $entry)[0];
        self::assertSame(['Lidl', '1,50 € / kg', 'web', 'https://www.lidl.example/coquillettes'], [$row['chain']['name'], $row['text'], $row['source'], $row['url']]);
        // Une seconde recherche remplace le prix du jour au lieu d'en empiler un autre.
        $finder->refresh($user, $list, [$stores['Lidl Autreville']->getPublicId()]);
        self::assertCount(1, static::getContainer()->get(CoursePriceObservationRepository::class)->findBySource($user, CoursePriceObservation::SOURCE_WEB));
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/card/g' . $pasta->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('trouvé sur le web', $crawler->text());
    }

    public function testARenamedOrMergedNameKeepsItsListLinesAndAnArchivedListIsClosed(): void
    {
        [$user, $pasta, $eggs, $articles, $stores] = $this->catalogueFixture('suivi');
        $dairy = $articles['eggs6']->getCategory();
        self::assertNotNull($dairy);
        $bioGroup = $this->group($user, 'Œufs bio');
        $bio = $this->product($user, 'OEUFS BIO X6', $dairy, $bioGroup)->setUnitCount(6)->setEncryptedBrand($this->encryption->encrypt('Ferme Exemple'));
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $pastaLine = (new CourseShoppingListItem())->setGroup($pasta)->setDesiredQuantity(1)->setUnit('piece');
        $bioLine = (new CourseShoppingListItem())->setGroup($bioGroup)->setDesiredQuantity(1)->setUnit('piece');
        $list->addItem($pastaLine);
        $list->addItem($bioLine);
        $day = (new CoursePriceObservation())->setUser($user)->setGroup($pasta)->setStore($stores['Lidl Autreville'])->setSource(CoursePriceObservation::SOURCE_WEB)->setSourceLabel('Coquillettes 500 g')->setUnitPrice(0.75)->setUnit('piece')->setContent(500, 'g')->setSourceUrl('https://www.lidl.example/coquillettes')->setConfidence('high')->setObservedOn(new \DateTime('today'));
        $stores['Lidl Autreville']->setUsual(true);
        $this->entityManager->persist($list);
        $this->entityManager->persist($day);
        $this->entityManager->flush();
        $listId = $list->getPublicId();

        // Deux fiches du meme article reunies: la ligne de liste qui designait le nom usuel devenu vide suit la fiche gardee.
        $articles['eggs6']->setEncryptedBrand(null);
        static::getContainer()->get(CourseProductManager::class)->merge($user, $bio, $articles['eggs6']);
        $this->entityManager->flush();
        $this->entityManager->refresh($bioLine);
        $this->entityManager->refresh($bioGroup);
        self::assertSame($eggs->getPublicId(), $bioLine->getGroup()?->getPublicId());
        self::assertTrue($bioGroup->isArchived());
        self::assertTrue($bio->isArchived());
        self::assertSame('Ferme Exemple', $this->encryption->decrypt((string) $articles['eggs6']->getEncryptedBrand()));

        // Deux magasins reunis: le magasin garde reste « habituel », et le prix du jour releve dans l'autre le suit.
        // L'ordre des rayons appris sous l'autre nom suit aussi, sauf pour une famille deja classee dans le magasin garde.
        $salty = $articles['lidl']->getCategory();
        $left = [
            (new \App\Entity\CourseStoreAisle())->setUser($user)->setStore($stores['Lidl Autreville'])->setCategory($salty)->countPass($list, 0),
            (new \App\Entity\CourseStoreAisle())->setUser($user)->setStore($stores['Lidl Autreville'])->setCategory($dairy)->countPass($list, 1),
        ];
        $keptAisle = (new \App\Entity\CourseStoreAisle())->setUser($user)->setStore($stores['Lidl Exempleville'])->setCategory($dairy)->countPass($list, 0);
        foreach ([...$left, $keptAisle] as $aisle) {
            $this->entityManager->persist($aisle);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CourseStoreManager::class)->merge($user, $stores['Lidl Autreville'], $stores['Lidl Exempleville']);
        $this->entityManager->flush();
        $this->entityManager->refresh($day);
        $aisles = $this->entityManager->getRepository(\App\Entity\CourseStoreAisle::class)->createQueryBuilder('a')->select('IDENTITY(a.store) AS store', 'IDENTITY(a.category) AS category', 'a.id AS id')->orderBy('a.id')->getQuery()->getArrayResult();
        self::assertSame([[(int) $stores['Lidl Exempleville']->getId(), (int) $salty?->getId(), $left[0]->getId()], [(int) $stores['Lidl Exempleville']->getId(), (int) $dairy->getId(), $keptAisle->getId()]], array_map(static fn (array $row): array => [(int) $row['store'], (int) $row['category'], $row['id']], $aisles));
        self::assertTrue($stores['Lidl Exempleville']->isUsual());
        self::assertSame($stores['Lidl Exempleville']->getPublicId(), $day->getStore()?->getPublicId());

        // Un nom usuel renomme: la ligne de la liste en cours et le prix du jour suivent le nouveau nom.
        $this->client->loginUser($user);
        $key = 'g' . $pasta->getPublicId();
        $xhr = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $token = $this->client->request('GET', '/courses/card/' . $key, [], [], $xhr)->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/courses/card/' . $key . '/settings', ['_token' => $token, 'name' => 'Pâtes coquillettes'], [], $xhr);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotSame($key, $answer['key']);
        $state = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true)['state'];
        $lines = array_column($state['items'], null, 'name');
        self::assertArrayHasKey('Pâtes coquillettes', $lines);
        self::assertNotSame([], $lines['Pâtes coquillettes']['prices']);
        self::assertArrayHasKey('Œufs', $lines);
        self::assertNotSame([], $lines['Œufs']['prices']);
        $saved = static::getContainer()->get(CoursePriceObservationRepository::class)->findBySource($user, CoursePriceObservation::SOURCE_WEB);
        self::assertSame(substr($answer['key'], 1), $saved[0]->getGroup()?->getPublicId());

        // Une majuscule corrigee: meme fiche, meme adresse, et le nom s'ecrit comme demande.
        $this->client->request('POST', '/courses/card/' . $answer['key'] . '/settings', ['_token' => $token, 'name' => 'Pâtes Coquillettes'], [], $xhr);
        self::assertSame(['ok' => true, 'key' => $answer['key']], json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->client->request('GET', '/courses/card/' . $answer['key'], [], [], $xhr);
        self::assertSelectorTextContains('h2', 'Pâtes Coquillettes');

        // La liste s'archive depuis l'ecran des listes; archivee, elle n'accepte plus rien.
        $crawler = $this->client->request('GET', '/courses/shopping-lists');
        $form = $crawler->filter('form[action$="/shopping-lists/' . $listId . '/archive"]');
        self::assertCount(1, $form);
        $this->client->request('POST', '/courses/shopping-lists/' . $listId . '/archive', ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/courses/shopping-lists');
        $shopToken = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true)['token'];
        foreach ([['/courses/shop/add', ['list' => $listId, 'label' => 'Pain']], ['/courses/shop/lists/' . $listId, ['name' => 'Autre nom']]] as [$url, $body]) {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $shopToken], (string) json_encode($body));
            self::assertResponseStatusCodeSame(422, $url);
            self::assertStringContainsString('archivée', (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? ''));
        }
    }

    public function testAnArticleThatChangesOrLosesItsUsualNameTakesItsListLinesWithIt(): void
    {
        [$user, $pasta, $eggs, $articles] = $this->catalogueFixture('heritage');
        $dairy = $articles['eggs6']->getCategory();
        self::assertNotNull($dairy);
        $butterGroup = $this->group($user, 'Beurre doux')->setCompare('kg');
        $butter = $this->product($user, 'BEURRE DOUX 250G', $dairy, $butterGroup);
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $butterLine = (new CourseShoppingListItem())->setGroup($butterGroup)->setDesiredQuantity(1)->setUnit('piece');
        // « Des coquillettes, celles du drive »: le nom usuel et l'article.
        $pinned = (new CourseShoppingListItem())->setGroup($pasta)->setProduct($articles['drive'])->setDesiredQuantity(1)->setUnit('piece');
        $list->addItem($butterLine);
        $list->addItem($pinned);
        $this->entityManager->persist($list);
        $this->entityManager->flush();
        $organizer = static::getContainer()->get(\App\Service\Course\CourseProductOrganizer::class);

        // Le seul article d'un nom usuel en recoit un autre (formulaire du produit): la ligne de liste suit
        // le nouveau nom, qui garde l'unite de comparaison, au lieu de rester sur un nom archive.
        $renamed = $organizer->assign($user, $butter, 'Beurre');
        $this->entityManager->flush();
        $organizer->organize($user);
        $this->entityManager->refresh($butterLine);
        self::assertNotNull($renamed);
        self::assertTrue($butterGroup->isArchived());
        self::assertSame($renamed->getPublicId(), $butterLine->getGroup()?->getPublicId());
        self::assertSame('kg', $renamed->getCompareUnit());

        // Il n'a plus de nom usuel du tout: la ligne designe l'article lui-meme.
        $organizer->assign($user, $butter, '');
        $this->entityManager->flush();
        $organizer->organize($user);
        $this->entityManager->refresh($butterLine);
        self::assertTrue($renamed->isArchived());
        self::assertNull($butterLine->getGroup());
        self::assertSame($butter->getPublicId(), $butterLine->getProduct()?->getPublicId());

        // Une fiche reprise par une fiche d'un autre nom usuel: la ligne « ce nom, cet article » designe
        // la fiche gardee ET son nom usuel, pas l'ancien nom avec un article qui n'en est pas.
        static::getContainer()->get(CourseProductManager::class)->merge($user, $articles['drive'], $articles['eggs12']);
        $this->entityManager->flush();
        $this->entityManager->refresh($pinned);
        self::assertSame($articles['eggs12']->getPublicId(), $pinned->getProduct()?->getPublicId());
        self::assertSame($eggs->getPublicId(), $pinned->getGroup()?->getPublicId());
        self::assertFalse($pasta->isArchived());

        // Une proposition de reunion dont une fiche a ete archivee entre-temps: rien n'est reuni, et elle
        // n'est pas notee « acceptee ».
        $suggestion = (new \App\Entity\CourseProductMergeSuggestion())->setUser($user)->setProduct($articles['lidl'])->setTarget($articles['panzani'])->setEncryptedReason($this->encryption->encrypt('Même marque') ?? '');
        $this->entityManager->persist($suggestion);
        $articles['lidl']->archive();
        $this->entityManager->flush();
        self::assertFalse($organizer->accept($user, $suggestion));
        self::assertSame(\App\Entity\CourseProductMergeSuggestion::STATUS_REFUSED, $suggestion->getStatus());
        self::assertFalse($articles['panzani']->isArchived());
    }

    /**
     * « Magasins du secteur »: une adresse ouverte depuis ailleurs (lien recu, page prechargee) n'interroge
     * pas l'exterieur et ne memorise rien; la recherche lancee depuis l'ecran, si.
     */
    public function testANearbySearchOnlyRunsAndRemembersWhenAskedFromItsOwnScreen(): void
    {
        [$user] = $this->fixture('secteur');
        $this->client->loginUser($user);
        FakeOpenServicesHttpClient::$responses = ['overpass-api.de' => ['elements' => [['type' => 'node', 'id' => 42, 'lat' => 48.801, 'lon' => 7.701, 'tags' => ['name' => 'Magasin Exemple', 'shop' => 'supermarket']]]]];
        $settings = function () use ($user): array {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $manager->clear();
            $found = static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($manager->getRepository(User::class)->find($user->getId()));

            return [array_column($found->getSearchPlaces(), 'label'), $found->getSearchRadiusKm()];
        };
        [, $radius] = $settings();
        $wanted = ['lat' => '48.8', 'lon' => '7.7', 'label' => 'Exempleville, Bas-Rhin', 'radius' => (string) ($radius + 3)];

        $crawler = $this->client->request('GET', '/courses/stores/nearby', $wanted);
        self::assertResponseIsSuccessful();
        self::assertSame([], FakeOpenServicesHttpClient::$requests);
        self::assertSame([[], $radius], $settings());
        self::assertStringNotContainsString('Magasin Exemple', $crawler->filter('main')->text());

        $token = $crawler->filter('form[method="get"] input[name="_token"]')->attr('value');
        $crawler = $this->client->request('GET', '/courses/stores/nearby', $wanted + ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, FakeOpenServicesHttpClient::$requests);
        self::assertStringContainsString('Magasin Exemple', $crawler->filter('main')->text());
        self::assertSame([['Exempleville'], $radius + 3], $settings());

        // L'ajout d'un magasin ne renvoie que vers une page de cette application.
        $add = $crawler->filter('form[action$="/stores/nearby/add"]')->first()->form();
        foreach (["/\t/ailleurs.example", '//ailleurs.example', 'https://ailleurs.example/courses/'] as $back) {
            $this->client->request('POST', '/courses/stores/nearby/add', ['back' => $back] + $add->getPhpValues());
            self::assertResponseRedirects('/courses/stores/nearby', null, 'retour refusé : ' . json_encode($back));
        }
    }

    public function testWithoutASessionABackgroundRequestIsToldSoAndAStaleTokenIsRenewed(): void
    {
        [$user, $pasta] = $this->catalogueFixture('session');
        $background = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $body = (string) json_encode(['key' => 'g' . $pasta->getPublicId()]);

        // Session expiree: le geste recoit 401 en JSON (et non la page de connexion a la place des donnees).
        $this->client->request('POST', '/courses/shop/add', [], [], $background, $body);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['sessionExpired']);
        $this->client->request('GET', '/courses/shop/token', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(401);
        // Une page, elle, renvoie toujours vers la connexion.
        $this->client->request('GET', '/courses');
        self::assertResponseRedirects('/login');

        // Session renouvelee: le jeton de la page n'a plus cours. Le serveur le dit, donne un jeton neuf, et le geste passe.
        $this->client->loginUser($user);
        $this->client->request('POST', '/courses/shop/add', [], [], $background + ['HTTP_X_CSRF_TOKEN' => 'jeton-perime'], $body);
        self::assertResponseStatusCodeSame(403);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($answer['stale']);
        self::assertStringContainsString('rechargez', $answer['error']);
        $this->client->request('GET', '/courses/shop/token', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        $this->client->request('POST', '/courses/shop/add', [], [], $background + ['HTTP_X_CSRF_TOKEN' => $token], $body);
        self::assertResponseIsSuccessful();
        self::assertSame(1, json_decode((string) $this->client->getResponse()->getContent(), true)['count']);
    }

    public function testARememberedUserWhosePageIsStaleGetsANewTokenNotTheLoginPage(): void
    {
        [$user, $pasta] = $this->catalogueFixture('souvenir');
        $user->setPassword(static::getContainer()->get(\Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface::class)->hashPassword($user, 'mot-de-passe-test'));
        $this->entityManager->flush();
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('input[name="_username"]')->closest('form')->form(['_username' => 'souvenir', '_password' => 'mot-de-passe-test', '_remember_me' => true]));
        self::assertResponseRedirects();
        $jar = $this->client->getCookieJar();
        self::assertNotNull($jar->get('REMEMBERME'));
        $session = $jar->get('MOCKSESSID');
        self::assertNotNull($session);

        // La page de la liste est ouverte, puis la session s'eteint: seul « se souvenir de moi » demeure.
        $jar->expire('MOCKSESSID');
        $background = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $body = (string) json_encode(['key' => 'g' . $pasta->getPublicId()]);
        $this->client->request('POST', '/courses/shop/add', [], [], $background + ['HTTP_X_CSRF_TOKEN' => 'jeton-de-la-page-ouverte'], $body);
        // Ni 401 ni page de connexion: l'utilisateur est reconnu, c'est le jeton qui n'a plus cours.
        self::assertResponseStatusCodeSame(403);
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['stale']);
        self::assertNotSame($session->getValue(), $jar->get('MOCKSESSID')?->getValue());
        $this->client->request('GET', '/courses/shop/token', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        $this->client->request('POST', '/courses/shop/add', [], [], $background + ['HTTP_X_CSRF_TOKEN' => $token], $body);
        self::assertResponseIsSuccessful();
        self::assertSame(1, json_decode((string) $this->client->getResponse()->getContent(), true)['count']);
    }

    public function testAlertsFlagRisesSmallerPacksAndCheaperShopsOnHabitualProductsOnly(): void
    {
        [$user] = $this->fixture('alertes');
        $salty = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
        self::assertNotNull($salty);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $auchan = $this->store($user, 'Auchan Exempleville', 'Auchan', 'FR');
        $coffee = $this->product($user, 'Café', $salty, null);
        $chocolate = $this->product($user, 'Chocolat', $salty, null);
        $milk = $this->product($user, 'Lait', $salty, null);
        $rice = $this->product($user, 'Riz', $salty, null);
        $bread = $this->product($user, 'Pain', $salty, null);
        $sweets = $this->product($user, 'Haribo', $salty, null);
        $day = static fn (int $ago): string => (new \DateTimeImmutable('today'))->modify('-' . $ago . ' days')->format('Y-m-d');
        // Cafe: meme article chez Lidl, 2,00 € puis 2,30 € (+ 15 %). Chocolat: 200 g puis 180 g au meme prix.
        // Riz: achete deux fois au meme prix. Pain: achete une seule fois, donc pas un habituel.
        $this->receipt($user, $lidl, $day(80), [['CAFE MOULU 250G', $coffee, 2.00], ['CHOCOLAT NOIR 200G', $chocolate, 1.50], ['RIZ 1KG', $rice, 1.80]]);
        $this->receipt($user, $lidl, $day(10), [['CAFE MOULU 250G', $coffee, 2.30], ['CHOCOLAT NOIR 180G', $chocolate, 1.50], ['RIZ 1KG', $rice, 1.80], ['PAIN', $bread, 9.00]]);
        // Lait: 1,00 € chez Lidl, puis achete 1,20 € chez Auchan: le meme article est moins cher chez Lidl.
        // Haribo: deux paquets differents sous le meme produit, sans contenance lisible: ils ne se comparent pas.
        $this->receipt($user, $lidl, $day(20), [['LAIT UHT 1L', $milk, 1.00], ['HARIBO', $sweets, 1.60]]);
        $this->receipt($user, $auchan, $day(5), [['LAIT UHT 1L', $milk, 1.20], ['HARIBO MAXI', $sweets, 5.99]]);
        $this->entityManager->flush();

        $alerts = static::getContainer()->get(\App\Service\Course\CoursePriceAlerts::class)->forUser($user);
        $seen = [];
        foreach ($alerts as $alert) {
            $seen[$alert['name']][$alert['kind']] = $alert;
        }
        ksort($seen);
        self::assertSame(['Café', 'Chocolat', 'Lait'], array_keys($seen));
        self::assertSame(['rise'], array_keys($seen['Café']));
        self::assertSame(15.0, $seen['Café']['rise']['percent']);
        self::assertSame('Café : + 15 %', $seen['Café']['rise']['title']);
        self::assertStringContainsString('2,00 € → 2,30 € chez Lidl Exempleville', $seen['Café']['rise']['detail']);
        // Le paquet reduit se dit, et la hausse au kilo qui va avec aussi (7,50 € puis 8,33 € le kilo).
        self::assertSame('Chocolat : le paquet est passé de 200 g à 180 g', $seen['Chocolat']['shrink']['title']);
        self::assertStringStartsWith('Au même prix, 1,50 €', $seen['Chocolat']['shrink']['detail']);
        self::assertSame(11.1, $seen['Chocolat']['rise']['percent']);
        // Moins cher ailleurs: 1,00 € le litre chez Lidl contre 1,20 € la ou il vient d'etre achete. Avoir change de
        // magasin n'est pas une hausse: une seule alerte.
        self::assertSame(['elsewhere'], array_keys($seen['Lait']));
        self::assertStringContainsString('1,00 € / l (ticket du', $seen['Lait']['elsewhere']['detail']);
        self::assertSame(16.7, $seen['Lait']['elsewhere']['percent']);
        self::assertSame('Lait : 17 % de moins chez Lidl Exempleville', $seen['Lait']['elsewhere']['title']);
        // Les plus forts ecarts d'abord.
        self::assertSame(['Lait', 'Café'], [$alerts[0]['name'], $alerts[1]['name']]);

        // L'encart est sur « Mes courses » (trois alertes au plus) et sur « Comparer » (toutes).
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses');
        self::assertResponseIsSuccessful();
        // L'encart est dans la pastille « alertes de prix » de la ligne « À voir ».
        self::assertSame(3, $crawler->filter('#course-alerts-panel li')->count());
        self::assertStringContainsString('Les 4 alertes', $crawler->filter('#course-alerts-panel')->text());
        $crawler = $this->client->request('GET', '/courses/analytics');
        self::assertResponseIsSuccessful();
        self::assertSame(4, $crawler->filter('#alertes li')->count());
        self::assertStringContainsString('Lait : 17 % de moins chez Lidl Exempleville', $crawler->filter('#alertes')->text());
    }

    public function testAPriceReadFarFromTheLastKnownPriceIsFlaggedAtReview(): void
    {
        [$user] = $this->fixture('prixlu');
        $salty = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
        self::assertNotNull($salty);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $ham = $this->product($user, 'Jambon', $salty, null);
        $cheese = $this->product($user, 'Comté', $salty, null);
        $old = $this->product($user, 'Moutarde', $salty, null);
        $day = static fn (int $ago): string => (new \DateTimeImmutable('today'))->modify('-' . $ago . ' days')->format('Y-m-d');
        $receipt = $this->receipt($user, $lidl, $day(20), [['JAMBON SUP', $ham, 1.42]]);
        // Un prix plus vieux que le delai des reglages ne sert pas de repere.
        $this->receipt($user, $lidl, $day(400), [['MOUTARDE', $old, 1.00]]);
        $this->entityManager->flush();

        $check = static::getContainer()->get(\App\Service\Course\CourseReceiptPriceCheck::class);
        // « 3 x 1,41 » lu comme un prix a l'unite: pres de trois fois le dernier prix connu.
        $high = $check->check($user, $ham, 4.23, 'piece', 'JAMBON SUP');
        self::assertSame([true, true, 'high', 2.98, '1.42', $day(20), 'Lidl Exempleville', 'ticket'], [$high['known'], $high['alert'], $high['kind'], $high['ratio'], $high['last'], $high['lastDate'], $high['lastStore'], $high['lastSource']]);
        self::assertSame([true, 'low'], [$check->check($user, $ham, 0.60, 'piece')['alert'], $check->check($user, $ham, 0.60, 'piece')['kind']]);
        // Une hausse ordinaire n'est pas signalee; un produit sans prix connu, ou vendu dans une autre unite, non plus.
        self::assertSame([true, false], [$check->check($user, $ham, 1.99, 'piece')['known'], $check->check($user, $ham, 1.99, 'piece')['alert']]);
        self::assertSame(['known' => false, 'alert' => false], $check->check($user, $cheese, 25.0, 'kg'));
        self::assertSame(['known' => false, 'alert' => false], $check->check($user, $ham, 14.2, 'kg'));
        self::assertSame(['known' => false, 'alert' => false], $check->check($user, $old, 5.0, 'piece'));

        // Les deux routes de l'ecran de relecture: elles n'ecrivent rien, et ne repondent que pour ses propres tickets.
        $this->client->loginUser($user);
        $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/price-check', ['product' => $ham->getPublicId(), 'unitPrice' => '4,23', 'unit' => 'piece']);
        self::assertResponseIsSuccessful();
        // Un ticket confirme est deja dans le releve des prix: il ne se compare pas a lui-meme.
        self::assertSame(['known' => false, 'alert' => false], json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/image/1');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/courses/receipts/01ARZ3NDEKTSV4RRFFQ69G5FAV/price-check');
        self::assertResponseStatusCodeSame(404);
        // La correction d'un ticket s'affiche avec ou sans image.
        $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
    }

    public function testAnOldPriceDoesNotWinAWebPromotionIsShortAndGapsCompareTheSameArticle(): void
    {
        [$user] = $this->fixture('prixjustes');
        $salty = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
        self::assertNotNull($salty);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $auchan = $this->store($user, 'Auchan Exempleville', 'Auchan', 'FR');
        $norma = $this->store($user, 'Norma Exempelstadt', 'Norma', 'DE');
        $flour = $this->group($user, 'Farine')->setCompare('kg');
        $cheap = $this->product($user, 'FARINE T45 1KG', $salty, $flour);
        $dear = $this->product($user, 'FARINE FLUIDE 1KG', $salty, $flour);
        $sweets = $this->product($user, 'Bonbons', $salty, null);
        $bread = $this->product($user, 'Pain', $salty, null);
        $milk = $this->product($user, 'Lait', $salty, null);
        $socks = $this->product($user, 'Chaussettes', $salty, null);
        $day = static fn (int $ago): string => (new \DateTimeImmutable('today'))->modify('-' . $ago . ' days')->format('Y-m-d');
        // Farine: 0,50 € chez Lidl il y a plus d'un an, 0,80 € chez Auchan la semaine derniere.
        $this->receipt($user, $lidl, $day(400), [['FARINE T45 1KG', $cheap, 0.50]]);
        $this->receipt($user, $auchan, $day(5), [['FARINE FLUIDE 1KG', $dear, 0.80]]);
        // Bonbons: deux paquets differents ranges sous le meme produit. Pain: deux enseignes, aucune contenance. Lait: meme article.
        $this->receipt($user, $lidl, $day(60), [['HARIBO 100G', $sweets, 1.00], ['PAIN', $bread, 1.00], ['LAIT', $milk, 1.00]]);
        $this->receipt($user, $auchan, $day(30), [['PAIN', $bread, 1.50]]);
        $this->receipt($user, $lidl, $day(10), [['HARIBO 1KG', $sweets, 6.00], ['LAIT', $milk, 1.10], ['SOCKEN', $socks, 3.99], ['SOCKEN', $socks, 4.99]]);
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($flour)->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        // Le prix ancien reste lisible et signale, mais ce n'est pas lui « le moins cher ».
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $entry = $catalog->entry($user, 'g' . $flour->getPublicId());
        self::assertNotNull($entry);
        $rows = [];
        foreach ($catalog->chainPrices($user, $entry) as $row) {
            $rows[] = [$row['chain']['name'], $row['text'], $row['old']];
        }
        self::assertSame([['Auchan', '0,80 € / kg', false], ['Lidl', '0,50 € / kg', true]], $rows);
        self::assertSame(CourseChains::fold('Auchan'), $entry['best']);
        $plan = static::getContainer()->get(\App\Service\Course\CourseShoppingListOptimizer::class)->plan($user, $list);
        self::assertSame((int) $auchan->getId(), $plan['items'][0]['best']);
        self::assertSame([[(int) $auchan->getId()]], array_map(static fn (array $route): array => array_column($route['stores'], 'storeId'), $plan['routes']));
        // Le prix ancien ne chiffre rien: Lidl n'a pas de total, et son prix reste lisible « a verifier ».
        self::assertSame([(int) $auchan->getId() => 0.8], array_column($plan['single'], 'total', 'storeId'));
        self::assertSame([(int) $lidl->getId()], array_keys($plan['items'][0]['olds']));
        self::assertSame([], $plan['stale']);

        // Une promotion vue sur le web il y a dix jours n'a plus cours: Norma reste sans prix.
        $promo = (new CoursePriceObservation())->setUser($user)->setGroup($flour)->setStore($norma)->setSource(CoursePriceObservation::SOURCE_WEB)->setSourceLabel('Mehl 1 kg')->setUnitPrice(0.39)->setUnit('piece')->setContent(1, 'kg')->setConfidence('high')->setDiscounted(true)->setObservedOn(new \DateTime($day(10)));
        $this->entityManager->persist($promo);
        $this->entityManager->flush();
        $catalog->reset();
        self::assertArrayNotHasKey((int) $norma->getId(), $catalog->entry($user, 'g' . $flour->getPublicId())['byStore']);
        // Vue avant-hier, elle vaut une semaine a compter de son releve, et elle est alors la moins chere.
        $promo->setObservedOn(new \DateTime($day(2)));
        $this->entityManager->flush();
        $catalog->reset();
        $entry = $catalog->entry($user, 'g' . $flour->getPublicId());
        self::assertSame(CourseChains::fold('Norma'), $entry['best']);
        self::assertSame((new \DateTimeImmutable($day(2)))->modify('+' . \App\Service\Course\CoursePriceBook::WEB_PROMO_DAYS . ' days')->format('Y-m-d'), $entry['byStore'][(int) $norma->getId()]['until']->format('Y-m-d'));
        // Le meme prix du jour, hors promotion, reste retenu comme un prix normal.
        $promo->setDiscounted(false)->setObservedOn(new \DateTime($day(10)));
        $this->entityManager->flush();
        $catalog->reset();
        self::assertNull($catalog->entry($user, 'g' . $flour->getPublicId())['byStore'][(int) $norma->getId()]['until']);

        // Ecarts de prix: les bonbons se comparent au kilo (10 € puis 6 €), pas a la piece (1 € puis 6 €);
        // le lait, meme enseigne et meme libelle, tel que vendu; le pain (deux enseignes, pas de contenance) n'a pas d'ecart,
        // ni les chaussettes (deux lignes du meme ticket).
        $changes = [];
        foreach (static::getContainer()->get(\App\Service\Course\CourseProductPriceAnalyticsService::class)->priceChanges($user) as $change) {
            $changes[$change['name']] = [$change['basis'], $change['unit'], $change['first'], $change['last'], $change['percent']];
        }
        ksort($changes);
        self::assertSame(['Bonbons' => ['reference', 'kg', 10.0, 6.0, -40.0], 'Lait' => ['article', 'piece', 1.0, 1.1, 10.0]], $changes);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/analytics');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('Bonbons', $text);
        self::assertStringNotContainsString('500,0 %', $text);
    }

    public function testGesturesMadeWithoutNetworkAreReplayedOnceTheLatestWinsAndAislesAreLearned(): void
    {
        [$user, $pasta, $eggs, , $stores] = $this->catalogueFixture('horsligne');
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses');
        $config = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $config['aisles']);
        $token = $config['token'];
        $post = function (string $url, array $body) use ($token): array {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode($body));

            return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
        };
        $lidl = $stores['Lidl Exempleville']->getPublicId();
        $at = static fn (int $seconds): string => gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.000Z';

        $state = $post('/courses/shop/add', ['key' => 'g' . $pasta->getPublicId()]);
        $listId = $state['list']['id'];
        $sync = '/courses/shop/lists/' . $listId . '/sync';
        self::assertSame(1, $state['version']);
        $pastaLine = $state['items'][0]['id'];
        $salty = $state['items'][0]['familyId'];
        self::assertNotNull($salty);

        // Un lot de gestes faits sans reseau: un ajout (identifiant provisoire), sa coche en magasin, une quantite,
        // une ligne inconnue et un geste incompris.
        $batch = ['base' => $state['version'], 'gestures' => [
            ['id' => 'g-1', 'at' => $at(-50), 'op' => 'add', 'tempId' => 'tmp-1', 'key' => 'g' . $eggs->getPublicId(), 'quantity' => 2],
            ['id' => 'g-2', 'at' => $at(-40), 'op' => 'check', 'item' => 'tmp-1', 'store' => $lidl],
            ['id' => 'g-3', 'at' => $at(-30), 'op' => 'qty', 'item' => $pastaLine, 'quantity' => 3],
            ['id' => 'g-4', 'at' => $at(-20), 'op' => 'check', 'item' => '01INCONNU00000000000000000'],
            ['id' => 'g-5', 'at' => $at(-10), 'op' => 'danse'],
        ]];
        $result = $post($sync, $batch);
        self::assertResponseIsSuccessful();
        self::assertSame(['g-1', 'g-2', 'g-3'], $result['applied']);
        self::assertSame([['g-4', 'missing'], ['g-5', 'invalid']], array_map(static fn (array $row): array => [$row['id'], $row['reason']], $result['rejected']));
        $eggLine = $result['idMap']['tmp-1'];
        $byId = array_column($result['state']['items'], null, 'id');
        self::assertTrue($byId[$eggLine]['checked']);
        self::assertEquals(2, $byId[$eggLine]['qty']);
        self::assertEquals(3, $byId[$pastaLine]['qty']);
        $dairy = $byId[$eggLine]['familyId'];
        self::assertGreaterThan($state['version'], $result['state']['version']);

        // Le meme lot renvoye apres une coupure: rien n'est refait, l'identifiant provisoire mene a la meme ligne.
        $again = $post($sync, $batch);
        self::assertSame(['g-1', 'g-2', 'g-3'], $again['applied']);
        self::assertSame($eggLine, $again['idMap']['tmp-1']);
        self::assertCount(2, $again['state']['items']);
        self::assertEquals(2, array_column($again['state']['items'], null, 'id')[$eggLine]['qty']);
        self::assertSame($result['state']['version'], $again['state']['version']);

        // La quantite change en ligne depuis un autre appareil. Un geste plus ancien, envoye apres, est refuse; une
        // coche de la meme heure, que rien n'a contredite, passe.
        $post('/courses/shop/lists/' . $listId . '/items/' . $pastaLine, ['quantity' => 5]);
        $late = $post($sync, ['gestures' => [
            ['id' => 'g-6', 'at' => $at(-3600), 'op' => 'qty', 'item' => $pastaLine, 'quantity' => 9],
            ['id' => 'g-7', 'at' => $at(-3600), 'op' => 'check', 'item' => $pastaLine, 'store' => $lidl],
        ]]);
        self::assertSame(['g-7'], $late['applied']);
        self::assertSame([['g-6', 'conflict']], array_map(static fn (array $row): array => [$row['id'], $row['reason']], $late['rejected']));
        $byId = array_column($late['state']['items'], null, 'id');
        self::assertEquals(5, $byId[$pastaLine]['qty']);
        self::assertTrue($byId[$pastaLine]['checked']);

        // Une ligne retiree ailleurs, puis decochee sans reseau: le geste est ignore, et l'ecran saura pourquoi.
        $post('/courses/shop/lists/' . $listId . '/items/' . $eggLine, ['remove' => true]);
        $gone = $post($sync, ['gestures' => [['id' => 'g-8', 'at' => $at(0), 'op' => 'uncheck', 'item' => $eggLine]]]);
        self::assertSame([], $gone['applied']);
        self::assertSame('missing', $gone['rejected'][0]['reason']);
        self::assertStringContainsString('retiré', $gone['rejected'][0]['message']);

        // Rayons: un seul passage chez Lidl (œufs puis coquillettes) n'apprend encore rien.
        self::assertSame([], $gone['state']['aisles']);
        // Second passage, sur une nouvelle liste, dans le meme ordre: l'ordre du magasin est appris.
        $post('/courses/shop/lists/' . $listId, ['completed' => true]);
        $second = $post('/courses/shop/add', ['key' => 'g' . $eggs->getPublicId()]);
        self::assertNotSame($listId, $second['list']['id']);
        $second = $post('/courses/shop/add', ['list' => $second['list']['id'], 'key' => 'g' . $pasta->getPublicId()]);
        $lines = array_column($second['items'], 'id', 'familyId');
        $items = '/courses/shop/lists/' . $second['list']['id'] . '/items/';
        $state = $post($items . $lines[$dairy], ['checked' => true, 'store' => $lidl, 'at' => $at(0)]);
        // Une seule famille a deux passages: elle seule est rangee.
        self::assertSame([$lidl => [$dairy]], $state['aisles']);
        $state = $post($items . $lines[$salty], ['checked' => true, 'store' => $lidl, 'at' => $at(0)]);
        self::assertSame([$lidl => [$dairy, $salty]], $state['aisles']);
        // Decocher puis recocher pendant le meme passage ne compte pas deux fois.
        $post($items . $lines[$salty], ['checked' => false]);
        $state = $post($items . $lines[$salty], ['checked' => true, 'store' => $lidl]);
        self::assertSame([$lidl => [$dairy, $salty]], $state['aisles']);
        self::assertSame(2, static::getContainer()->get(\App\Repository\CourseStoreAisleRepository::class)->findOneBy(['store' => $stores['Lidl Exempleville']->getId(), 'passes' => 2]) !== null ? 2 : 0);
        // Une coche faite ailleurs qu'en magasin (sans « store ») n'apprend rien; un magasin d'un autre compte non plus.
        self::assertCount(2, static::getContainer()->get(\App\Repository\CourseStoreAisleRepository::class)->findAll());
    }

    public function testAShelfPriceCountsLikeATicketPriceAndAPromotionBecomesAnOffer(): void
    {
        [$user, $pasta, , $articles, $stores] = $this->catalogueFixture('rayon');
        [$other] = $this->fixture('rayon-autre');
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses');
        $token = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        $post = function (string $url, array $body, ?string $with = null) use ($token): array {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $with ?? $token], (string) json_encode($body));

            return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true) ?? []];
        };
        $book = static::getContainer()->get(\App\Service\Course\CoursePriceBook::class);
        $latest = function (CourseProduct $product, CourseStore $store) use ($book, $user): ?array {
            $book->reset();
            $this->entityManager->clear();
            $fresh = $this->entityManager->getRepository(User::class)->find($user->getId());

            return $book->latest($fresh)['products'][(int) $product->getId()][(int) $store->getId()] ?? null;
        };
        $lidl = $stores['Lidl Exempleville'];
        $auchan = $stores['Auchan Exempleville'];
        $url = '/courses/products/' . $articles['lidl']->getPublicId() . '/shelf-price';
        $bank = (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_transaction');

        // Sans jeton, sans magasin, sans prix: rien n'est ecrit.
        self::assertSame(403, $post($url, ['store' => $auchan->getPublicId(), 'price' => '0,75'], 'jeton-faux')[0]);
        self::assertSame(422, $post($url, ['price' => '0,75'])[0]);
        self::assertSame(422, $post($url, ['store' => $auchan->getPublicId(), 'price' => 'cher'])[0]);
        self::assertNull($latest($articles['lidl'], $auchan));

        // Vu chez Auchan, ou cet article n'a jamais ete achete: il y a maintenant un prix, date d'aujourd'hui.
        [$status, $done] = $post($url, ['store' => $auchan->getPublicId(), 'price' => '0,75', 'unit' => 'piece']);
        self::assertSame([200, true, 'shelf'], [$status, $done['ok'], $done['kind']]);
        $price = $latest($articles['lidl'], $auchan);
        self::assertSame(['shelf', 0.75, date('Y-m-d')], [$price['source'], $price['unitPrice'], $price['date']->format('Y-m-d')]);
        // Ramene au kilo comme un prix de ticket (paquet de 500 g).
        self::assertSame(1.5, $price['referencePrice']);
        // Une seconde saisie le meme jour corrige la premiere.
        $post($url, ['store' => $auchan->getPublicId(), 'price' => 0.8]);
        self::assertSame(0.8, $latest($articles['lidl'], $auchan)['unitPrice']);
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne("SELECT COUNT(*) FROM course_price_observation WHERE source = 'shelf'"));

        // Chez Lidl, plus recent que le ticket d'octobre: il passe devant. Ce n'est pas un achat.
        $post($url, ['store' => $lidl->getPublicId(), 'price' => 0.99]);
        self::assertSame(['shelf', 0.99], [$latest($articles['lidl'], $lidl)['source'], $latest($articles['lidl'], $lidl)['unitPrice']]);
        $fresh = $this->entityManager->getRepository(User::class)->find($user->getId());
        self::assertCount(5, $book->points($fresh));
        // Un ticket du meme jour dans le meme magasin passe devant le prix vu en rayon.
        $this->receipt($fresh, $this->entityManager->getRepository(CourseStore::class)->find($lidl->getId()), date('Y-m-d'), [['COQUILLETTES 500G', $this->entityManager->getRepository(CourseProduct::class)->find($articles['lidl']->getId()), 0.95]]);
        $this->entityManager->flush();
        self::assertSame(['ticket', 0.95], [$latest($articles['lidl'], $lidl)['source'], $latest($articles['lidl'], $lidl)['unitPrice']]);

        // Promotion: rangee avec les offres, jusqu'a la date donnee; une date passee est refusee.
        self::assertSame(422, $post($url, ['store' => $auchan->getPublicId(), 'price' => 0.5, 'promo' => true, 'until' => '2020-01-01'])[0]);
        $until = date('Y-m-d', strtotime('+3 days'));
        [$status, $promo] = $post($url, ['store' => $auchan->getPublicId(), 'price' => 0.5, 'promo' => true, 'until' => $until]);
        self::assertSame([200, 'offer', $until], [$status, $promo['kind'], $promo['until']]);
        $offer = $latest($articles['lidl'], $auchan);
        self::assertSame(['offer', 0.5, $until], [$offer['source'], $offer['unitPrice'], $offer['until']->format('Y-m-d')]);
        // Sans date: sept jours.
        [, $week] = $post('/courses/products/' . $articles['panzani']->getPublicId() . '/shelf-price', ['store' => $lidl->getPublicId(), 'price' => 1.5, 'promo' => true]);
        self::assertSame(date('Y-m-d', strtotime('+7 days')), $week['until']);

        // La fiche montre la saisie et permet de la retirer; celle d'un autre compte n'existe pas.
        $this->client->request('GET', '/courses/card/g' . $pasta->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Prix vus en rayon', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('J\'ai vu son prix en rayon', (string) $this->client->getResponse()->getContent());
        $ids = $this->entityManager->getConnection()->fetchFirstColumn("SELECT id FROM course_price_observation WHERE source = 'shelf' ORDER BY id");
        self::assertCount(2, $ids);
        self::assertSame(200, $post('/courses/shelf-prices/' . $ids[0] . '/remove', [])[0]);
        self::assertSame(404, $post('/courses/shelf-prices/' . $ids[0] . '/remove', [])[0]);
        $this->client->loginUser($this->entityManager->getRepository(User::class)->find($other->getId()));
        $this->client->request('GET', '/courses/shop/token', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $otherToken = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        self::assertSame(404, $post('/courses/shelf-prices/' . $ids[1] . '/remove', [], $otherToken)[0]);
        self::assertSame(404, $post($url, ['store' => $auchan->getPublicId(), 'price' => 1], $otherToken)[0]);
        // Rien dans la Banque.
        self::assertSame($bank, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_transaction'));
    }

    /**
     * Deux noms usuels dans deux enseignes: "Coquillettes" (au kilo; un article sans contenance au Drive)
     * et "Œufs" (a l'unite), et quatre magasins dont un Lidl sans aucun ticket.
     *
     * @return array{0: User, 1: CourseProductGroup, 2: CourseProductGroup, 3: array<string, CourseProduct>, 4: array<string, CourseStore>}
     */
    private function catalogueFixture(string $username): array
    {
        [$user] = $this->fixture($username);
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        $salty = $categories->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
        $dairy = $categories->findOneBy(['user' => $user, 'name' => 'Crèmerie & Produits laitiers']);
        $stores = [
            'Lidl Exempleville' => $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR'),
            'Lidl Autreville' => $this->store($user, 'Lidl Autreville', 'Lidl', 'FR'),
            'Auchan Exempleville' => $this->store($user, 'Auchan Exempleville', 'Auchan', 'FR'),
            'Auchan Drive Exempleville' => $this->store($user, 'Auchan Drive Exempleville', 'Auchan Drive', 'FR'),
        ];
        $pasta = $this->group($user, 'Coquillettes')->setCompare('kg');
        $eggs = $this->group($user, 'Œufs')->setCompare('unit', 'œuf');
        $articles = [
            'lidl' => $this->product($user, 'COQUILLETTES 500G', $salty, $pasta)->setEncryptedBrand($this->encryption->encrypt('Combino'))->setPackageQuantity(500)->setContentUnit('g'),
            'panzani' => $this->product($user, 'PANZANI COQUIL.', $salty, $pasta)->setEncryptedBrand($this->encryption->encrypt('Panzani'))->setPackageQuantity(1)->setContentUnit('kg'),
            'drive' => $this->product($user, 'COQUILLETTES AUCHAN', $salty, $pasta)->setEncryptedBrand($this->encryption->encrypt('Auchan')),
            'eggs6' => $this->product($user, 'OEUFS SOL', $dairy, $eggs)->setUnitCount(6),
            'eggs12' => $this->product($user, 'OEUFS PLEIN AIR', $dairy, $eggs)->setUnitCount(12),
        ];
        $this->receipt($user, $stores['Lidl Exempleville'], '2026-10-03', [['COQUILLETTES 500G', $articles['lidl'], 0.89], ['OEUFS SOL', $articles['eggs6'], 1.80]]);
        $this->receipt($user, $stores['Auchan Exempleville'], '2026-10-10', [['PANZANI COQUIL.', $articles['panzani'], 2.10], ['OEUFS PLEIN AIR', $articles['eggs12'], 3.00]]);
        $this->receipt($user, $stores['Auchan Drive Exempleville'], '2026-10-17', [['COQUILLETTES AUCHAN', $articles['drive'], 0.79]]);
        $this->entityManager->flush();

        return [$user, $pasta, $eggs, $articles, $stores];
    }

    /** @return array{0: User, 1: BankAccount} */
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
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();

        return [$user, $account];
    }

    private function store(User $user, string $name, string $chain, string $country): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain($chain)->setCountry($country);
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
