<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseAiUsage;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Support\Readable;

/**
 * Recherche des produits par Claude (service remplace par une reponse connue, Open Food Facts aussi) et catalogue par
 * nom usuel: nom usuel et regroupement, marque, categorie (sauf celle choisie a la main), photo, fiches reunies quand
 * c'est sur, rapprochements proposes, vues et courbes.
 */
final class CourseProductResearchTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$calls = [];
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

    public function testResearchNamesGroupsRecategorizesMergesAndProposes(): void
    {
        [$user, $account] = $this->fixture('research');
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        $other = Readable::one($categories, 'name', 'Autres', ['user' => $user]);
        $toys = Readable::one($categories, 'name', 'Jouets & Loisirs', ['user' => $user]);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $kaufland = $this->store($user, 'Kaufland Exempelstadt', 'Kaufland', 'DE');
        $milk = $this->product($user, 'Lait demi ecreme', $other);
        $milkAgain = $this->product($user, 'LAIT 1/2 ECR MILBONA 1L', $other);
        $milch = $this->product($user, 'K.Fettarme Milch', $other);
        $sub = (new CourseSubcategory())->setUser($user)->setCategory($other)->setName('À trier');
        $this->entityManager->persist($sub);
        $milch->setSubcategory($sub);
        $milchMaybe = $this->product($user, 'KLC Milch 1,5%', $other);
        $odd = $this->product($user, 'ART 4711 DIV', $other);
        // Une categorie choisie a la main, meme surprenante, n'est pas remplacee.
        $soap = $this->product($user, 'Savon doux', $toys)->setCategoryByUser(true);
        $operation = $this->operation($user, $account, 3.00, '2026-09-06', 'CB LIDL');
        $attached = $this->receipt($user, $lidl, '2026-09-05', [['Lait demi ecreme', $milk, 1.10], ['ART 4711 DIV', $odd, 1.90]], $operation);
        $this->receipt($user, $lidl, '2026-09-20', [['LAIT 1/2 ECR MILBONA 1L', $milkAgain, 1.15], ['Savon doux', $soap, 0.99]]);
        $this->receipt($user, $kaufland, '2026-09-12', [['K.Fettarme Milch', $milch, 0.95], ['KLC Milch 1,5%', $milchMaybe, 0.99]]);
        $this->entityManager->flush();

        // Open Food Facts: une fiche pour le code-barres que Claude rapporte, avec sa photo.
        FakeOpenServicesHttpClient::$responses = [
            '/product/4056489000011' => ['status' => 1, 'product' => ['code' => '4056489000011', 'product_name_fr' => 'Lait demi-écrémé UHT', 'brands' => 'Milbona', 'quantity' => '1 l', 'image_front_small_url' => 'https://images.openfoodfacts.org/images/products/405/648/900/0011/front_fr.3.200.jpg']],
            'search.openfoodfacts.org' => ['hits' => [['code' => '4056489000011', 'product_name_fr' => 'Lait demi-écrémé UHT', 'brands' => ['xx:Milbona'], 'quantity' => '1 l']]],
        ];
        $seen = [];
        FakeProductAiClient::$responder = static function (string $instruction, callable $search) use (&$seen): array {
            $seen[] = $search('Milbona lait demi-écrémé');
            preg_match_all('/"id": "(p\d+)",\s+"labels": \[\s+\{\s+"label": "([^"]+)"/', $instruction, $found, PREG_SET_ORDER);
            $known = [
                'Lait demi ecreme' => ['Lait demi-écrémé 1 L', 'Milbona', 1, 'l', 'Boissons', '4056489000011', 'high'],
                'LAIT 1/2 ECR MILBONA 1L' => ['lait demi-écrémé 1 L', 'Milbona', 1, 'l', 'Boissons', '4056489000011', 'high'],
                'K.Fettarme Milch' => ['Lait demi-écrémé 1 L', 'K-Classic', 1, 'l', 'Boissons', null, 'high'],
                'KLC Milch 1,5%' => ['Lait demi-écrémé 1 L', 'K-Classic', null, null, 'Boissons', null, 'high'],
                'ART 4711 DIV' => ['', null, null, null, 'Autres', null, 'low'],
                'Savon doux' => ['Savon doux 250 g', 'Cien', 250, 'g', 'Hygiène & Beauté', null, 'high'],
            ];
            $rows = [];
            foreach ($found as [, $id, $label]) {
                [$name, $brand, $quantity, $unit, $category, $barcode, $confidence] = $known[$label];
                // Deux fiches ne sont reunies d'office que si leur precision est ecrite et identique.
                $rows[] = ['id' => $id, 'product_type' => $name, 'precision' => $brand === 'Milbona' ? 'demi-écrémé' : null, 'brand' => $brand, 'content_quantity' => $quantity, 'content_unit' => $unit, 'category' => $category, 'barcode' => $barcode, 'photo_barcode' => $barcode, 'source' => $barcode !== null ? 'open_food_facts' : 'knowledge', 'source_url' => null, 'confidence' => $confidence, 'same_article_as' => null, 'note' => ''];
            }

            return ['products' => $rows];
        };

        $researcher = static::getContainer()->get(CourseProductResearcher::class);
        self::assertCount(6, $researcher->pending($user));
        $summary = $researcher->research($user, $researcher->pending($user));
        self::assertSame([6, 5, 1], [$summary['products'], $summary['named'], $summary['unsure']]);
        self::assertSame([], $researcher->errors());
        // La recherche ouverte a servi, et rien de personnel n'est parti: ni identifiant, ni compte.
        self::assertStringContainsString('4056489000011', $seen[0]);
        $sent = FakeProductAiClient::$calls[0]['instruction'];
        self::assertStringContainsString('"chain": "Lidl"', $sent);
        self::assertStringContainsString('"amount_eur": 1.1', $sent);
        self::assertStringNotContainsString('research@example.test', $sent);
        self::assertStringNotContainsString('CB LIDL', $sent);

        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        $active = [];
        foreach ($products->findActiveForUser($user) as $product) {
            $active[$this->encryption->decrypt($product->getEncryptedName())] = $product;
        }
        // Les deux fiches du meme lait Milbona (meme type, meme marque, meme contenu, meme precision) sont reunies: une
        // seule reste.
        self::assertSame(1, $summary['merged']);
        self::assertCount(5, $active);
        self::assertTrue(isset($active['Lait demi ecreme']) xor isset($active['LAIT 1/2 ECR MILBONA 1L']));
        $kept = $active['Lait demi ecreme'] ?? $active['LAIT 1/2 ECR MILBONA 1L'];
        self::assertSame(['4056489000011', 'https://images.openfoodfacts.org/images/products/405/648/900/0011/front_fr.3.200.jpg', 1.0, 'l', 'Boissons'], [$kept->getBarcode(), $kept->getImageUrl(), $kept->getPackageQuantity(), $kept->getContentUnit(), $kept->getCategory()?->getName()]);
        self::assertSame('Milbona', $this->encryption->decrypt((string) $kept->getEncryptedBrand()));
        // La fiche dit d'ou vient son contenu: « déduit par Claude ».
        self::assertSame('claude', $kept->getContentSource());
        self::assertSame(['Boissons', null], [$active['K.Fettarme Milch']->getCategory()?->getName(), $active['K.Fettarme Milch']->getSubcategory()?->getName()], 'La sous-categorie de l\'ancienne famille ne reste pas.');
        // Le lait allemand rejoint le meme nom usuel sans etre reuni: autre marque, meme groupe.
        self::assertSame($kept->getGroup()?->getId(), $active['K.Fettarme Milch']->getGroup()?->getId());
        self::assertSame('Lait demi-écrémé 1 L', $this->encryption->decrypt($kept->getGroup()->getEncryptedName()));
        // Recherche peu assuree: rien n'est change, mais le produit ne sera pas recherche a nouveau tout seul.
        self::assertSame([null, 'Autres', 'low'], [$active['ART 4711 DIV']->getGroup(), $active['ART 4711 DIV']->getCategory()?->getName(), $active['ART 4711 DIV']->getResearchConfidence()]);
        self::assertSame([], static::getContainer()->get(CourseProductResearcher::class)->pending($user));
        // La categorie choisie a la main est gardee; le nom usuel et la marque sont appliques.
        self::assertSame(['Jouets & Loisirs', 'Savon doux 250 g'], [$active['Savon doux']->getCategory()?->getName(), $this->encryption->decrypt($active['Savon doux']->getGroup()->getEncryptedName())]);
        // Meme nom usuel et meme marque, contenance inconnue d'un cote: propose, pas applique.
        self::assertSame(1, $summary['proposed']);
        $suggestions = static::getContainer()->get(CourseProductMergeSuggestionRepository::class)->findPendingForUser($user);
        self::assertCount(1, $suggestions);
        $pair = [$this->encryption->decrypt($suggestions[0]->getProduct()->getEncryptedName()), $this->encryption->decrypt($suggestions[0]->getTarget()->getEncryptedName())];
        sort($pair);
        self::assertSame(['K.Fettarme Milch', 'KLC Milch 1,5%'], $pair);

        // Le ticket confirme et la repartition de son operation ont suivi: le lait compte en Alimentation
        // (Boissons), la ligne non classee reste en « À classer ».
        $transaction = static::getContainer()->get(BankTransactionRepository::class)->findOneForUserByPublicId($user, $operation->getPublicId());
        $splits = [];
        foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($transaction) as $split) {
            $splits[$split->getCategory()->getName()] = $split->getAmount();
        }
        ksort($splits);
        self::assertSame(['Alimentation' => -1.1, 'À classer' => -1.9], $splits);
        // L'appel est compte a part des lectures de tickets, avec ses recherches sur le web.
        $usage = static::getContainer()->get(CourseAiUsageRepository::class)->productMonthSummary($user, new \DateTimeImmutable());
        self::assertSame([1, 6, 0, 2], [$usage['calls'], $usage['products'], $usage['autoProducts'], $usage['webSearches']]);
        self::assertGreaterThan(0.0, $usage['cost']);

        // Les vues: par nom usuel (depliable), detaillee, courbe par enseigne, propositions.
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/products');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('2 types de produit pour 5 articles', $text);
        self::assertStringContainsString('1 rapprochement proposé', $text);
        // Le catalogue arrive avec la page: noms usuels, photo, et l'article reste sans nom.
        $items = array_column(json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['catalog']['items'], null, 'name');
        self::assertArrayHasKey('Lait demi-écrémé 1 L', $items);
        self::assertSame('https://images.openfoodfacts.org/images/products/405/648/900/0011/front_fr.3.200.jpg', $items['Lait demi-écrémé 1 L']['image']);
        self::assertFalse($items['ART 4711 DIV']['named']);
        // La fiche du nom usuel donne les libelles de ticket de chaque enseigne.
        $card = $this->client->request('GET', '/courses/card/g' . $kept->getGroup()->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('K.Fettarme Milch', $card->text());
        $crawler = $this->client->request('GET', '/courses/products/detail');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('K-Classic', $crawler->filter('tbody')->text());

        $crawler = $this->client->request('GET', '/courses/analytics?group=' . $kept->getGroup()->getPublicId());
        self::assertResponseIsSuccessful();
        $chart = json_decode((string) $crawler->filter('[data-controller="course-price-chart"]')->attr('data-course-price-chart-data-value'), true);
        // La courbe d'un type suit son unite de comparaison (le litre). Une des fiches allemandes n'a pas de
        // contenance: son achat est compte a part, hors de la courbe.
        self::assertSame(['l', 1], [$chart['unitLabel'], $chart['skipped']]);
        $series = [];
        foreach ($chart['series'] as $serie) {
            $series[$serie['chain']] = array_column($serie['points'], 'y');
        }
        ksort($series);
        self::assertSame(['Kaufland' => [0.95], 'Lidl' => [1.1, 1.15]], $series);
        self::assertStringContainsString('Prix le plus bas connu par enseigne', $crawler->filter('main')->text());

        // Accepter la proposition: les deux fiches allemandes n'en font plus qu'une.
        $crawler = $this->client->request('GET', '/courses/products/suggestions');
        self::assertStringContainsString('Même type de produit', $crawler->filter('main')->text());
        $this->client->submit($crawler->filter('form[action$="/accept"]')->form());
        self::assertResponseRedirects('/courses/products/suggestions');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Aucun rapprochement à examiner', $crawler->filter('main')->text());
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertCount(4, static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user));
    }

    /** Une contenance changee sur le formulaire du produit porte la marque de saisie manuelle. */
    /** Tout ce que la recherche envoie est dit dans les reglages et sur la page de confidentialite. */
    public function testWhatIsSentIsSaidInTheSettingsAndOnThePrivacyPage(): void
    {
        [$user] = $this->fixture('envoi');
        $family = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Boissons', ['user' => $user]);
        $milk = $this->product($user, 'Lait demi ecreme', $family)->setBarcode('4056489000011')->setUnitCount(6);
        $this->receipt($user, $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR'), '2026-09-05', [['Lait demi ecreme', $milk, 1.10]]);
        $this->entityManager->flush();
        FakeOpenServicesHttpClient::$responses = ['/product/4056489000011' => ['status' => 1, 'product' => ['code' => '4056489000011', 'product_name_fr' => 'Lait', 'brands' => 'Milbona', 'quantity' => '6 l']]];
        $instruction = '';
        FakeProductAiClient::$responder = static function (string $asked) use (&$instruction): array {
            $instruction = $asked;

            return ['products' => []];
        };
        static::getContainer()->get(CourseProductResearcher::class)->research($user, [$milk]);
        $sent = array_keys(json_decode(substr($instruction, (int) strpos($instruction, "Products to research:\n") + 22), true, 512, JSON_THROW_ON_ERROR)[0]);
        $words = [
            'labels' => 'libellés de ticket avec l\'enseigne et le pays', 'catalogue_name' => 'nom dans votre catalogue', 'barcode' => 'code-barres', 'open_food_facts_record' => 'fiche Open Food Facts de ce code', 'content' => 'contenu du paquet',
            'unit_count' => 'nombre d\'unités', 'last_price' => 'dernier prix', 'current_category' => 'famille',
        ];
        self::assertEqualsCanonicalizing(['id', ...array_keys($words)], $sent);
        $this->client->loginUser($user);
        $settings = $this->client->request('GET', '/courses/settings')->filter('#recherche-produits')->text();
        $page = $this->client->request('GET', '/privacy-policy')->filter('#services')->text();
        foreach ([...$words, 'liste de vos familles', 'types de produit'] as $word) {
            self::assertStringContainsString($word, $settings);
            self::assertStringContainsString($word, $page);
        }
    }

    public function testAContentTypedOnTheProductFormIsTheUsersOwn(): void
    {
        [$user] = $this->fixture('contenance');
        $other = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Autres', ['user' => $user]);
        $rice = $this->product($user, 'RIZ LONG', $other)->setPackageQuantity(1)->setContentUnit('kg')->setContentSource('claude');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $save = function (array $values) use ($rice): CourseProduct {
            $crawler = $this->client->request('GET', '/courses/products/' . $rice->getPublicId() . '/edit');
            $form = $crawler->filter('form[name="course_product"]')->form();
            foreach ($values as $field => $value) {
                $form['course_product[' . $field . ']'] = $value;
            }
            $this->client->submit($form);
            self::assertResponseRedirects('/courses/products');
            static::getContainer()->get(EntityManagerInterface::class)->clear();

            return static::getContainer()->get(CourseProductRepository::class)->find($rice->getId());
        };

        // Enregistrer sans toucher a la contenance: elle reste celle que Claude a posee.
        $saved = $save(['brand' => 'Golden Sun']);
        self::assertSame([1.0, 'kg', 'claude'], [$saved->getPackageQuantity(), $saved->getContentUnit(), $saved->getContentSource()]);
        // Corrigee a la main: elle porte la marque de saisie manuelle, et Claude ne la remplace pas.
        $saved = $save(['unitQuantity' => '2']);
        self::assertSame([2.0, 'kg', 'user'], [$saved->getPackageQuantity(), $saved->getContentUnit(), $saved->getContentSource()]);
        // Videe: plus de contenance, donc plus d'origine.
        $saved = $save(['unitQuantity' => '']);
        self::assertSame([null, null], [$saved->getPackageQuantity(), $saved->getContentSource()]);
    }

    public function testABarcodeNotReadOnATicketOrAnUnsureSizeIsProposedNotApplied(): void
    {
        [$user] = $this->fixture('prudence');
        $other = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Autres', ['user' => $user]);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $ground = $this->product($user, 'CAFE MOULU', $other);
        // Une marque deja ecrite sur la fiche n'est jamais remplacee par celle que trouve la recherche.
        $beans = $this->product($user, 'CAFE GRAINS', $other);
        $beans->setEncryptedBrand($this->encryption->encrypt('Maison du café'));
        $rice = $this->product($user, 'RIZ LONG', $other);
        $this->receipt($user, $lidl, '2026-09-05', [['CAFE MOULU', $ground, 3.00], ['CAFE GRAINS', $beans, 5.00], ['RIZ LONG', $rice, 1.20]]);
        $this->entityManager->flush();

        FakeOpenServicesHttpClient::$responses = [
            '/product/4056489000028' => ['status' => 1, 'product' => ['code' => '4056489000028', 'product_name_fr' => 'Café moulu', 'brands' => 'Bellarom', 'quantity' => '250 g']],
        ];
        FakeProductAiClient::$responder = static function (string $instruction): array {
            preg_match_all('/"id": "(p\d+)",\s+"labels": \[\s+\{\s+"label": "([^"]+)"/', $instruction, $found, PREG_SET_ORDER);
            // Claude donne le meme code-barres a deux articles differents, et n'est pas sur de la taille du riz.
            $known = [
                'CAFE MOULU' => ['Café moulu 250 g', 'Bellarom', 250, 'g', '4056489000028', 'high'],
                'CAFE GRAINS' => ['Café en grains 1 kg', 'Bellarom', 1, 'kg', '4056489000028', 'high'],
                'RIZ LONG' => ['Riz long', 'Golden Sun', 1, 'kg', null, 'medium'],
            ];
            $rows = [];
            foreach ($found as [, $id, $label]) {
                [$name, $brand, $quantity, $unit, $barcode, $confidence] = $known[$label];
                $rows[] = ['id' => $id, 'product_type' => $name, 'precision' => null, 'brand' => $brand, 'content_quantity' => $quantity, 'content_unit' => $unit, 'category' => 'Autres', 'barcode' => $barcode, 'photo_barcode' => null, 'source' => $barcode !== null ? 'open_food_facts' : 'knowledge', 'source_url' => null, 'confidence' => $confidence, 'same_article_as' => null, 'note' => ''];
            }

            return ['products' => $rows];
        };

        $researcher = static::getContainer()->get(CourseProductResearcher::class);
        $summary = $researcher->research($user, $researcher->pending($user));
        self::assertSame([], $researcher->errors());
        // Meme code-barres donne par la recherche: les deux fiches restent, le rapprochement est propose.
        self::assertSame([3, 0, 1], [$summary['named'], $summary['merged'], $summary['proposed']]);
        $this->entityManager->clear();
        $active = [];
        foreach (static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user) as $product) {
            $active[$this->encryption->decrypt($product->getEncryptedName())] = $product;
        }
        self::assertCount(3, $active);
        self::assertSame(['4056489000028', '4056489000028'], [$active['CAFE MOULU']->getBarcode(), $active['CAFE GRAINS']->getBarcode()]);
        $suggestions = static::getContainer()->get(CourseProductMergeSuggestionRepository::class)->findPendingForUser($user);
        self::assertCount(1, $suggestions);
        self::assertStringContainsString('code-barres (4056489000028)', static::getContainer()->get(\App\Service\Course\CourseProductOrganizer::class)->reason($suggestions[0]));
        // Taille de confiance moyenne: proposee sur la fiche, pas appliquee (aucun prix au kilo n'en depend).
        self::assertNull($active['RIZ LONG']->getPackageQuantity());
        self::assertSame(['quantity' => 1.0, 'unit' => 'kg'], $active['RIZ LONG']->getProposedContent());
        self::assertSame('Riz long', $this->encryption->decrypt($active['RIZ LONG']->getGroup()->getEncryptedName()));
        // Marque: posee seulement quand la recherche est sure, et jamais a la place d'une marque deja ecrite.
        self::assertNull($active['RIZ LONG']->getEncryptedBrand());
        self::assertSame('Bellarom', $this->encryption->decrypt((string) $active['CAFE MOULU']->getEncryptedBrand()));
        self::assertSame('Maison du café', $this->encryption->decrypt((string) $active['CAFE GRAINS']->getEncryptedBrand()));
        // Taille de confiance haute: appliquee.
        self::assertSame([250.0, 'g'], [$active['CAFE MOULU']->getPackageQuantity(), $active['CAFE MOULU']->getContentUnit()]);

        // Le meme code-barres lu sur le ticket des deux fiches: la, elles sont reunies d'office.
        foreach ($this->entityManager->getRepository(CourseReceiptLine::class)->findBy(['user' => $user]) as $line) {
            if ($line->getProduct()?->getBarcode() !== null) {
                $line->setBarcode('4056489000028');
            }
        }
        $this->entityManager->flush();
        $organized = static::getContainer()->get(\App\Service\Course\CourseProductOrganizer::class)->organize($this->entityManager->getRepository(User::class)->find($user->getId()));
        self::assertSame(1, $organized['merged']);
        $this->entityManager->clear();
        self::assertCount(2, static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user));
    }

    /** Contenu total et nombre d'unites: enregistres quand la reponse est sure, proposes sinon, jamais sur une saisie. */
    public function testTheTotalContentAndTheNumberOfUnitsAreAskedAndStoredTogether(): void
    {
        [$user] = $this->fixture('lots');
        $other = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Autres', ['user' => $user]);
        $eggs = (new \App\Entity\CourseProductGroup())->setUser($user)->setEncryptedName((string) $this->encryption->encrypt('Œufs'))->setCompare('unit', 'œuf');
        $this->entityManager->persist($eggs);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $products = [];
        foreach (['EAU PACK' => null, 'EAU SEULE' => null, 'EAU SAISIE' => null, 'OEUFS SURS' => $eggs, 'OEUFS ESTIMES' => $eggs, 'JUS ESTIME' => null] as $label => $group) {
            $products[$label] = $this->product($user, $label, $other)->setGroup($group);
        }
        $products['EAU SAISIE']->setPackageQuantity(8)->setContentUnit('l')->setContentSource('user');
        $this->receipt($user, $lidl, '2026-09-05', array_map(static fn (string $label, CourseProduct $product): array => [$label, $product, 2.0], array_keys($products), $products));
        $this->entityManager->flush();
        FakeProductAiClient::$responder = static function (string $instruction): array {
            preg_match_all('/"id": "(p\d+)",\s+"labels": \[\s+\{\s+"label": "([^"]+)"/', $instruction, $found, PREG_SET_ORDER);
            $known = ['EAU PACK' => [9, 'l', 6, 'high'], 'EAU SEULE' => [1.5, 'l', 1, 'high'], 'EAU SAISIE' => [9, 'l', 6, 'high'], 'OEUFS SURS' => [null, null, 12, 'high'], 'OEUFS ESTIMES' => [600, 'g', 10, 'medium'], 'JUS ESTIME' => [6, 'l', 6, 'medium']];

            return ['products' => array_map(static fn (array $row): array => ['id' => $row[1], 'product_type' => str_starts_with($row[2], 'OEUFS') ? 'Œufs' : 'Boisson ' . $row[2], 'precision' => null, 'brand' => null, 'content_quantity' => $known[$row[2]][0], 'content_unit' => $known[$row[2]][1], 'unit_count' => $known[$row[2]][2], 'category' => 'Autres', 'barcode' => null, 'photo_barcode' => null, 'source' => 'knowledge', 'source_url' => null, 'confidence' => $known[$row[2]][3], 'same_article_as' => null, 'note' => ''], $found)];
        };
        static::getContainer()->get(CourseProductResearcher::class)->research($user, array_values($products));
        $this->entityManager->clear();
        $stored = [];
        foreach (static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user) as $product) {
            $stored[$this->encryption->decrypt($product->getEncryptedName())] = [$product->getPackageQuantity(), $product->getUnitCount(), $product->getContentSource(), $product->getProposedContent()['quantity'] ?? null, $product->getProposedCount()];
        }
        self::assertSame([9.0, 6.0, 'claude', null, null], $stored['EAU PACK']);
        self::assertSame([1.5, null, 'claude', null, null], $stored['EAU SEULE']);
        self::assertSame([8.0, 6.0, 'user', null, null], $stored['EAU SAISIE']);
        self::assertSame([null, 12.0, 'claude', null, null], $stored['OEUFS SURS']);
        self::assertSame([null, null, null, null, 10.0], $stored['OEUFS ESTIMES']);
        self::assertSame([null, null, null, 6.0, null], $stored['JUS ESTIME']);
        self::assertStringContainsString('"unit_count": null', FakeProductAiClient::$calls[0]['instruction']);
    }

    public function testTheUsualNameIsEditedByHandAndAutomaticResearchFollowsTheSettings(): void
    {
        [$user] = $this->fixture('manual');
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        $other = Readable::one($categories, 'name', 'Autres', ['user' => $user]);
        $store = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $pasta = $this->product($user, 'Fusilli 500g', $other);
        $pastaToo = $this->product($user, 'PATES FUSILLI', $other);
        $this->receipt($user, $store, '2026-09-05', [['Fusilli 500g', $pasta, 0.89], ['PATES FUSILLI', $pastaToo, 0.95]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        // Sans cle (aucune reponse posee): la recherche est eteinte, la page le dit, rien ne part.
        $crawler = $this->client->request('GET', '/courses/products');
        self::assertStringContainsString('2 articles jamais recherchés : la clé de l\'API Claude n\'est pas posée', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('form[action$="/products/research"]'));
        $researcher = static fn (): CourseProductResearcher => static::getContainer()->get(CourseProductResearcher::class);
        // Apres une page, les services sont neufs: l'utilisateur est relu a chaque fois.
        $owner = static fn (): User => static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->find($user->getId());
        self::assertSame(0, $researcher()->automaticAllowance($owner()));

        // Nom usuel et categorie saisis a la main: le produit rejoint son groupe, sa categorie devient la sienne.
        $salty = Readable::one($categories, 'name', 'Épicerie salée', ['user' => $user]);
        foreach ([$pasta, $pastaToo] as $product) {
            $crawler = $this->client->request('GET', '/courses/products/' . $product->getPublicId() . '/edit');
            $form = $crawler->filter('form[name="course_product"]')->form();
            $form['course_product[usualName]'] = 'pâtes fusilli 500 g';
            $form['course_product[brand]'] = 'Combino';
            $choice = '';
            foreach ($crawler->filter('#course_product_category option') as $option) {
                if ($option instanceof \DOMElement && trim($option->textContent) === $salty->getName()) {
                    $choice = $option->getAttribute('value');
                }
            }
            $form['course_product[category]'] = $choice;
            $this->client->submit($form);
            self::assertResponseRedirects('/courses/products');
        }
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $active = static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($user);
        self::assertCount(2, $active);
        self::assertSame($active[0]->getGroup()?->getId(), $active[1]->getGroup()?->getId());
        self::assertSame(['Pâtes fusilli 500 g', true, 'Épicerie salée'], [$this->encryption->decrypt($active[0]->getGroup()->getEncryptedName()), $active[0]->isCategoryByUser(), $active[0]->getCategory()?->getName()]);
        // Meme nom usuel et meme marque, contenances inconnues: propose, pas reuni d'office.
        self::assertCount(1, static::getContainer()->get(CourseProductMergeSuggestionRepository::class)->findPendingForUser($user));

        // Recherche automatique: eteinte par defaut; active, seul le budget du compte l'arrete.
        FakeProductAiClient::$responder = static fn (): array => ['products' => []];
        self::assertSame(0, $researcher()->automaticAllowance($owner()));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($owner())->setProductResearchAuto(true);
        $manager->persist((new CourseAiUsage())->setUser($owner())->setModel('claude-opus-5-5')->setTrigger(CourseAiUsage::TRIGGER_AUTO)->setPurpose(CourseAiUsage::PURPOSE_PRODUCTS)->setProducts(8));
        $manager->flush();
        self::assertSame(CourseProductResearcher::AUTO_UNLIMITED, $researcher()->automaticAllowance($owner()));

        // Les reglages montrent la recherche et son compteur (8 produits, sans plafond en nombre), et s'enregistrent.
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertSame('8', trim($crawler->filter('#recherche-produits dl dd')->eq(1)->text()));
        self::assertCount(0, $crawler->filter('[name="productResearchMonthlyCap"], [name="aiMonthlyCap"]'));
        $form = $crawler->filter('main form')->reduce(static fn ($node): bool => $node->filter('[name="aiModel"]')->count() > 0)->form();
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/settings');
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(CourseProductResearcher::AUTO_UNLIMITED, $researcher()->automaticAllowance($owner()));

        // Deux recherches de suite: meme outil, memes consignes, memes familles et types en tete, relus dans le cache.
        foreach (static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($owner()) as $product) {
            $researcher()->research($owner(), [$product]);
        }
        self::assertCount(2, FakeProductAiClient::$calls);
        self::assertStringStartsWith('Categories:', FakeProductAiClient::$calls[0]['stable']);
        self::assertSame(FakeProductAiClient::$calls[0]['prefix'], FakeProductAiClient::$calls[1]['prefix']);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        // Palier retire: plus aucune recherche sans le demander.
        static::getContainer()->get(\App\Service\Course\Ai\CourseAiBudget::class)->withdraw($owner());
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(0, $researcher()->automaticAllowance($owner()));
    }

    /**
     * Recherche interrompue apres un premier tour deja facture (reseau coupe pendant le second): l'erreur
     * est dite, et le cout des tours rendus est inscrit au budget du compte.
     */
    /**
     * Deux clics, deux onglets, ou un clic pendant la recherche de l'ouvrier: une seule recherche payante a la fois par
     * compte.
     */
    public function testASecondSearchNeverStartsWhileOneRunsForTheSameAccount(): void
    {
        [$user] = $this->fixture('double');
        $other = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Autres', ['user' => $user]);
        $pasta = $this->product($user, 'Fusilli 500g', $other);
        $this->entityManager->flush();
        FakeProductAiClient::$responder = static fn (): array => ['products' => [['id' => 'p1', 'product_type' => 'Pâtes', 'precision' => 'fusilli', 'brand' => null, 'content_quantity' => null, 'content_unit' => null, 'category' => 'Autres', 'barcode' => null, 'photo_barcode' => null, 'source' => 'knowledge', 'source_url' => null, 'confidence' => 'low', 'same_article_as' => null, 'note' => '']]];
        $this->client->disableReboot();
        $this->client->loginUser($user);
        $form = $this->client->request('GET', '/courses/products/' . $pasta->getPublicId() . '/edit')->filter('form[action$="/research"]')->form();
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:research-products'));

        $lock = static::getContainer()->get(\App\Service\Course\CourseQueue::class)->taskLock('research_' . $user->getId());
        self::assertTrue($lock->acquire());
        try {
            $this->client->submit($form);
            self::assertResponseRedirects();
            self::assertStringContainsString('déjà en cours', (string) json_encode(json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE));
            self::assertSame(0, $command->execute(['--user' => (string) $user->getId()]));
            self::assertStringContainsString('déjà en cours', $command->getDisplay());
            self::assertSame([], FakeProductAiClient::$calls);
            // Le rangement immediat des memes articles attend lui aussi.
            $tidy = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:tidy-catalogue'));
            self::assertSame(0, $tidy->execute(['--user' => (string) $user->getId(), '--pending' => true]));
            self::assertStringContainsString('déjà en cours', (string) preg_replace('/\s+/', ' ', $tidy->getDisplay()));
            self::assertSame([], FakeProductAiClient::$asked);
        } finally {
            $lock->release();
        }

        $this->client->submit($form);
        self::assertCount(1, FakeProductAiClient::$calls);
        // La file lance la meme commande: elle n'est pas arretee par son propre verrou, et rend le sien.
        static::getContainer()->get(\App\MessageHandler\Course\ResearchProductsHandler::class)(new \App\Message\Course\ResearchProducts((int) $user->getId(), false));
        $again = static::getContainer()->get(\App\Service\Course\CourseQueue::class)->taskLock('research_' . $user->getId());
        self::assertTrue($again->acquire());
        $again->release();
    }

    public function testAResearchCutAfterABilledTurnIsCountedInTheBudget(): void
    {
        [$user] = $this->fixture('coupure');
        $other = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Autres', ['user' => $user]);
        $store = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $pasta = $this->product($user, 'Fusilli 500g', $other);
        $this->receipt($user, $store, '2026-09-05', [['Fusilli 500g', $pasta, 0.89]]);
        $this->entityManager->flush();

        FakeProductAiClient::$responder = static function (): array {
            throw (new \App\Service\Course\Ai\CourseAiException('Le service Claude n\'a pas pu être joint (réseau, délai dépassé).'))
                ->withSpent(['model' => 'claude-opus-5-5', 'inputTokens' => 20000, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 2000, 'webSearches' => 1, 'openSearches' => 0, 'turns' => 2]);
        };
        $researcher = static::getContainer()->get(CourseProductResearcher::class);
        $summary = $researcher->research($user, [$pasta]);

        self::assertSame(['Le service Claude n\'a pas pu être joint (réseau, délai dépassé).'], $researcher->errors());
        $row = static::getContainer()->get(\Doctrine\DBAL\Connection::class)->fetchAssociative('SELECT status, estimated_cost, input_tokens, web_searches FROM course_ai_usage');
        self::assertIsArray($row);
        self::assertSame(['error', 20000, 1], [$row['status'], (int) $row['input_tokens'], (int) $row['web_searches']]);
        self::assertGreaterThan(0.05, (float) $row['estimated_cost']);
        self::assertSame(round((float) $row['estimated_cost'], 4), $summary['cost']);
        self::assertSame(round((float) $row['estimated_cost'], 4), static::getContainer()->get(\App\Service\Course\Ai\CourseAiBudget::class)->spent($user));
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

    private function product(User $user, string $name, \App\Entity\CourseCategory $category): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->entityManager->persist($product);

        return $product;
    }

    private function operation(User $user, BankAccount $account, float $amount, string $date, string $label): BankTransaction
    {
        $transaction = (new BankTransaction())->setUser($user)->setAccount($account)->setDate(new \DateTime($date))->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
            ->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL)->setSource(BankTransaction::SOURCE_IMPORT);
        $this->entityManager->persist($transaction);

        return $transaction;
    }

    /** @param list<array{0: string, 1: CourseProduct, 2: float}> $lines */
    private function receipt(User $user, CourseStore $store, string $date, array $lines, ?BankTransaction $operation = null): CourseReceipt
    {
        $total = array_sum(array_column($lines, 2));
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount($total);
        foreach ($lines as [$label, $product, $amount]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($amount)->setLineTotal($amount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        if ($operation !== null) {
            $payment = (new \App\Entity\CourseReceiptPayment())->setUser($user)->setKind('card')->setAmount($total)->setAccount($operation->getAccount())->setPosition(0)->setBankTransaction($operation)->setAttachedExisting(true)->setPreviousState(['category' => null, 'splits' => []]);
            $receipt->addPayment($payment);
            $this->entityManager->persist($payment);
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);

        return $receipt;
    }
}
