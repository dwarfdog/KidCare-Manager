<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseDayPrice;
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
use App\Repository\CourseDayPriceRepository;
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
use App\Service\Course\CourseStoreDeduplicator;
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
        // Lecture "au moins cher": coquillettes au Drive (1,58 €), œufs chez Lidl (1,80 €; Auchan 3,00 €).
        self::assertSame(3.38, $state['split']['total']);
        self::assertSame(['Bougies d\'anniversaire'], $state['split']['unpriced']);
        self::assertSame(0.2, $state['split']['saving']);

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
        // La recherche des prix du jour ne part pas sans cle Claude.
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

        // L'ecran "A completer" liste l'article sans contenance; une fois saisie, son prix se compare.
        $crawler = $this->client->request('GET', '/courses/complete');
        self::assertStringContainsString('Articles à compléter (1)', $crawler->filter('h1')->text());
        $this->client->request('POST', '/courses/complete', ['_token' => $token, 'rows' => [$articles['drive']->getPublicId() => ['quantity' => '500', 'unit' => 'g']]], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(['ok' => true, 'saved' => 1], json_decode((string) $this->client->getResponse()->getContent(), true));
        $products = static::getContainer()->get(CourseProductRepository::class);
        $drive = $products->find($articles['drive']->getId());
        self::assertSame([500.0, 'g', 'user'], [$drive->getPackageQuantity(), $drive->getContentUnit(), $drive->getContentSource()]);
        $crawler = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        // 0,79 € les 500 g: 1,58 € le kilo, desormais le moins cher de l'enseigne Auchan.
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
            $this->client->request('GET', $url);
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

        self::assertSame([1, 5, 5, 2, 1, 5, 1], [$summary['families'], $summary['groups'], $summary['articles'], $summary['renamed'], $summary['merged'], $summary['filed'], $summary['contents']]);
        self::assertContains('renommé : Coquillettes 500 g -> Coquillettes', $journal);
        self::assertContains('réuni : Coquillettes Panzani 1 kg -> Coquillettes', $journal);
        self::assertContains('contenance : PANZANI COQUIL. -> 1 kg', $journal);

        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        $name = fn (?CourseProductGroup $group): ?string => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null;
        $pastaA = $products->find($a->getId());
        $pastaB = $products->find($b->getId());
        // Deux tailles, un seul nom usuel, compare au kilo; la contenance sûre est posee, et dite deduite.
        self::assertSame($pastaA->getGroup(), $pastaB->getGroup());
        self::assertSame(['Coquillettes', 'kg'], [$name($pastaA->getGroup()), $pastaA->getGroup()->getCompareUnit()]);
        self::assertSame([1.0, 'kg', 'claude'], [$pastaB->getPackageQuantity(), $pastaB->getContentUnit(), $pastaB->getContentSource()]);
        self::assertSame('Pâtes, Riz & Féculents', $pastaB->getSubcategory()?->getName());
        self::assertTrue(static::getContainer()->get(CourseProductGroupRepository::class)->find($large->getId())->isArchived());
        // La ligne de la liste designe maintenant le nom garde.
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
        // Le riz, compare au kilo sans contenance connue, attend dans "A completer".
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

        $saved = static::getContainer()->get(CourseDayPriceRepository::class)->findForUser($user);
        self::assertCount(1, $saved);
        self::assertSame([0.75, 'https://www.lidl.example/coquillettes', 'Lidl', CourseDayPrice::SOURCE_WEB], [$saved[0]->getPrice(), $saved[0]->getSourceUrl(), $saved[0]->getChain(), $saved[0]->getSource()]);
        self::assertSame(CourseAiUsage::PURPOSE_PRICES, static::getContainer()->get(CourseAiUsageRepository::class)->findOneBy(['user' => $user])->getPurpose());

        // Le prix du jour (0,75 € les 500 g, soit 1,50 € le kilo) passe devant le ticket de l'enseigne, avec sa source.
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        $entry = $catalog->entry($user, 'g' . $pasta->getPublicId());
        $row = $catalog->chainPrices($user, $entry)[0];
        self::assertSame(['Lidl', '1,50 € / kg', 'web', 'https://www.lidl.example/coquillettes'], [$row['chain']['name'], $row['text'], $row['source'], $row['url']]);
        // Une seconde recherche remplace le prix du jour au lieu d'en empiler un autre.
        $finder->refresh($user, $list, [$stores['Lidl Autreville']->getPublicId()]);
        self::assertCount(1, static::getContainer()->get(CourseDayPriceRepository::class)->findForUser($user));
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/card/g' . $pasta->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('trouvé sur le web', $crawler->text());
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
