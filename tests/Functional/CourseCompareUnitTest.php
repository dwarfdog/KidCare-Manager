<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Support\Readable;

/**
 * Unite de comparaison: elle se regle a un seul endroit, le bloc « Prix et unités » de la fiche du type de produit (ou,
 * sans type, de la fiche de l'article), jamais sur « Modifier le produit »; « Vendu » garde son role, et un article qui
 * porte sa propre unite la passe au type qu'il rejoint.
 *
 * Tout est invente.
 */
final class CourseCompareUnitTest extends WebTestCase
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

    public function testTheProductFormNoLongerSetsTheComparison(): void
    {
        [$user, $category] = $this->fixture('champ');
        $group = $this->group($user, 'Sauce soja');
        $sauce = $this->product($user, 'SUCHIS SAUCE', $category, $group)->setDefaultUnit('kg');
        $this->product($user, 'SAUCE SOJA AUTRE', $category, $group);
        $archived = $this->product($user, 'SAUCE ANCIENNE', $category, $group);
        $archived->archive();
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/products/' . $sauce->getPublicId() . '/edit';

        // Aucun champ de comparaison ici: une phrase dit le reglage du type et renvoie a sa fiche.
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#course_product_compareUnit'));
        self::assertStringContainsString('Les prix du type « Sauce soja » se comparent d\'après le contenu de chaque paquet (aucun réglage choisi).', $crawler->filter('main')->text());
        self::assertStringContainsString('Ce réglage n\'existe qu\'à un endroit, pour tous les articles du type', $crawler->filter('main')->text());
        self::assertStringStartsWith('Vendu', trim($crawler->filter('label[for=course_product_defaultUnit]')->text()));

        // Enregistrer, meme en changeant « Vendu »: la comparaison du type ne bouge pas, rien n'est verrouille.
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['course_product[defaultUnit]'] = 'l';
        $this->client->submit($form);
        $group = $this->reload($group);
        self::assertSame([null, false], [$group->getCompareUnit(), $group->isCompareByUser()]);
        self::assertSame('l', static::getContainer()->get(CourseProductRepository::class)->find($sauce->getId())->getDefaultUnit());

        // Sur la fiche du type: le reglage vaut pour ses deux articles (les archives ne comptent pas).
        $crawler = $this->client->request('GET', '/courses/card/g' . $group->getPublicId(), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertStringContainsString('vaut pour les 2 articles de ce type', $crawler->text());
        self::assertCount(0, $crawler->filter('input[name="compareUnit"][checked]'), 'Aucun réglage choisi : aucun n\'est coché d\'office.');
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/courses/card/g' . $group->getPublicId() . '/settings', ['_token' => $token, 'compareUnit' => 'l'], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $group = $this->reload($group);
        self::assertSame(['l', true], [$group->getCompareUnit(), $group->isCompareByUser()]);
        $crawler = $this->client->request('GET', $url);
        self::assertStringContainsString('Les prix du type « Sauce soja » se comparent au litre.', $crawler->filter('main')->text());
    }

    public function testSavingTheProductFormDoesNotLockTheChoiceMadeByClaude(): void
    {
        [$user, $category] = $this->fixture('claude');
        $group = $this->group($user, 'Lait')->setCompare('l');
        $milk = $this->product($user, 'LAIT 1L', $category, $group);
        $eggs = $this->group($user, 'Oeufs')->setCompare('unit', 'œuf');
        $egg = $this->product($user, 'OEUFS', $category, $eggs);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/courses/products/' . $milk->getPublicId() . '/edit');
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        $group = $this->reload($group);
        self::assertSame(['l', false], [$group->getCompareUnit(), $group->isCompareByUser()], 'Enregistrer un article ne verrouille pas le choix de Claude pour son type.');

        // A l'unite, avec le nom de l'unite: dit en clair, et l'enregistrement ne change rien.
        $crawler = $this->client->request('GET', '/courses/products/' . $egg->getPublicId() . '/edit');
        self::assertStringContainsString('Les prix du type « Oeufs » se comparent à l\'unité (par œuf).', $crawler->filter('main')->text());
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        $eggs = $this->reload($eggs);
        self::assertSame(['unit', 'œuf', false], [$eggs->getCompareUnit(), $eggs->getCompareLabel(), $eggs->isCompareByUser()]);
    }

    public function testAnArticleWithoutTypeKeepsItsUnitAndTheCatalogueUsesIt(): void
    {
        [$user, $category] = $this->fixture('sans');
        $store = $this->store($user, 'Lidl Exempleville');
        $article = $this->product($user, 'SIROP 500ML', $category, null)->setPackageQuantity(500)->setContentUnit('ml');
        $this->receipt($user, $store, '2026-10-03', [['SIROP 500ML', $article, 2.00]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $key = 'p' . $article->getPublicId();

        // Le formulaire ne pose rien; le reglage se fait sur la fiche de l'article, dans le meme bloc que pour un type.
        $crawler = $this->client->request('GET', '/courses/products/' . $article->getPublicId() . '/edit');
        self::assertStringContainsString('Cet article n\'a pas de type de produit : il a son propre réglage', $crawler->filter('main')->text());
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        self::assertNull($this->product_($article)->getCompareUnit(), 'Enregistrer sans toucher ne pose rien.');

        $crawler = $this->client->request('GET', '/courses/card/' . $key, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $set = function (string $unit) use ($key, $token): void {
            $this->client->request('POST', '/courses/card/' . $key . '/settings', ['_token' => $token, 'compareUnit' => $unit], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            self::assertResponseIsSuccessful();
        };
        $set('l');
        self::assertSame('l', $this->product_($article)->getCompareUnit());
        $this->entityManager->clear();
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        $entry = $catalog->entry($this->entityManager->getRepository(User::class)->find($user->getId()), $key);
        self::assertSame(['l', 4.0], [$entry['unit'], round($entry['byStore'][(int) $store->getId()]['compare']['price'], 2)]);

        // Au kilo: le contenu en millilitres ne s'y ramene pas.
        $set('kg');
        self::assertSame('kg', $this->product_($article)->getCompareUnit());
        $this->entityManager->clear();
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        $entry = $catalog->entry($this->entityManager->getRepository(User::class)->find($user->getId()), $key);
        self::assertSame(['kg', 1], [$entry['unit'], $entry['missing']]);
    }

    public function testTheUnitPassesToTheTypeWithTheConflictRule(): void
    {
        [$user, $category] = $this->fixture('transfert');
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $byClaude = $this->group($user, 'Sauce')->setCompare('kg');
        $byUser = $this->group($user, 'Sirop')->setCompare('l')->setCompareByUser(true);
        $first = $this->product($user, 'A', $category, null)->setCompareUnit('l');
        $second = $this->product($user, 'B', $category, null)->setCompareUnit('kg');
        $third = $this->product($user, 'C', $category, null)->setCompareUnit('piece');
        $this->entityManager->flush();

        // Type regle par Claude: l'unite choisie a la main (portee par l'article) est prioritaire.
        $organizer->assign($user, $first, 'Sauce');
        self::assertSame(['l', true, null], [$byClaude->getCompareUnit(), $byClaude->isCompareByUser(), $first->getCompareUnit()]);
        // Type regle a la main: son unite reste, celle de l'article est effacee.
        $organizer->assign($user, $second, 'Sirop');
        self::assertSame(['l', true, null], [$byUser->getCompareUnit(), $byUser->isCompareByUser(), $second->getCompareUnit()]);
        // Type nouveau: il prend l'unite de l'article (« à la pièce » se lit « à l'unité »).
        $group = $organizer->assign($user, $third, 'Pain');
        self::assertSame(['unit', true, null], [$group->getCompareUnit(), $group->isCompareByUser(), $third->getCompareUnit()]);

        // Fusion: la fiche gardee, sans type ni unite, reprend celle de l'autre.
        $manager = static::getContainer()->get(CourseProductManager::class);
        $target = $this->product($user, 'D', $category, null);
        $source = $this->product($user, 'E', $category, null)->setCompareUnit('kg');
        $this->entityManager->flush();
        $manager->merge($user, $source, $target);
        self::assertSame('kg', $target->getCompareUnit());
    }

    public function testAnArticleLeavingItsTypeKeepsItsUnit(): void
    {
        [$user, $category] = $this->fixture('depart');
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $byClaude = $this->group($user, 'Sauce')->setCompare('l');
        $article = $this->product($user, 'SAUCE A', $category, $byClaude);
        $this->product($user, 'SAUCE B', $category, $byClaude);
        $this->entityManager->flush();

        // Type retire: l'article garde l'unite, meme posee par un traitement automatique, avec son origine.
        $organizer->assign($user, $article, '');
        self::assertNull($article->getGroup());
        self::assertSame('l', $article->getCompareUnit());
        self::assertSame(['l', false], [$byClaude->getCompareUnit(), $byClaude->isCompareByUser()], 'Le type quitté ne change pas.');

        // Plus tard, un autre type regle lui aussi par un traitement automatique: a origine egale, l'unite du type
        // reste.
        $other = $this->group($user, 'Condiment')->setCompare('kg');
        $this->entityManager->flush();
        $organizer->assign($user, $article, 'Condiment');
        self::assertSame(['kg', false, null], [$other->getCompareUnit(), $other->isCompareByUser(), $article->getCompareUnit()]);

        // Par le formulaire: effacer le type garde aussi l'unite.
        $kept = $this->product($user, 'SAUCE C', $category, $byClaude);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $form = $this->client->request('GET', '/courses/products/' . $kept->getPublicId() . '/edit')->selectButton('Enregistrer')->form();
        $form['course_product[usualName]'] = '';
        $this->client->submit($form);
        $kept = $this->product_($kept);
        self::assertNull($kept->getGroup());
        self::assertSame('l', $kept->getCompareUnit());
    }

    public function testTheFormTransfersTheUnitOfTheArticleToTheTypeItJoins(): void
    {
        [$user, $category] = $this->fixture('forme');
        $group = $this->group($user, 'Sauce')->setCompare('kg');
        $this->product($user, 'DEJA LA', $category, $group);
        $article = $this->product($user, 'NOUVEAU', $category, null)->setCompareUnit('l');
        $other = $this->product($user, 'AUTRE', $category, null)->setCompareUnit('unit', 'bouteille');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/products/' . $article->getPublicId() . '/edit';

        // Type existant: l'unite de l'article passe au type (saisie manuelle contre reglage de Claude).
        $form = $this->client->request('GET', $url)->selectButton('Enregistrer')->form();
        $form['course_product[usualName]'] = 'Sauce';
        $this->client->submit($form);
        $group = $this->reload($group);
        self::assertSame(['l', true, null], [$group->getCompareUnit(), $group->isCompareByUser(), $this->product_($article)->getCompareUnit()]);

        // Type nouveau: il prend l'unite de l'article, avec le nom de l'unite.
        $form = $this->client->request('GET', '/courses/products/' . $other->getPublicId() . '/edit')->selectButton('Enregistrer')->form();
        $form['course_product[usualName]'] = 'Sirop';
        $this->client->submit($form);
        $sirop = static::getContainer()->get(CourseProductGroupRepository::class)->findOneBy(['user' => $user, 'archivedAt' => null, 'compareUnit' => 'unit']);
        self::assertNotNull($sirop);
        self::assertSame(['Sirop', 'bouteille', true, null, null], [$this->encryption->decrypt($sirop->getEncryptedName()), $sirop->getCompareLabel(), $sirop->isCompareByUser(), $this->product_($other)->getCompareUnit(), $this->product_($other)->getCompareLabel()]);
    }

    public function testSoldByKeepsItsRoleOnTheShelfPriceAndTheWeighedFlag(): void
    {
        [$user, $category] = $this->fixture('vendu');
        $store = $this->store($user, 'Lidl Exempleville');
        $group = $this->group($user, 'Farine')->setCompare('kg');
        $flour = $this->product($user, 'FARINE', $category, $group)->setDefaultUnit('kg');
        $this->receipt($user, $store, '2026-10-03', [['FARINE', $flour, 1.20]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/courses');
        $config = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        // « Vendu au kilo » dans la fiche, mais le ticket l'a vendu a la piece: un ajout a la liste demande un paquet.
        self::assertFalse($config['catalog']['items'][0]['weighed']);
        // Sans unite donnee, le prix vu en rayon se range dans l'unite « Vendu ».
        $this->client->request('POST', '/courses/products/' . $flour->getPublicId() . '/shelf-price', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $config['token']], (string) json_encode(['store' => $store->getPublicId(), 'price' => '1,10']));
        self::assertResponseIsSuccessful();
        self::assertSame('kg', $this->entityManager->getConnection()->fetchOne("SELECT unit FROM course_price_observation WHERE source = 'shelf'"));
        self::assertSame('kg', $this->reload($group)->getCompareUnit());
        // Son dernier prix est au kilo: il est vendu au poids, et s'ajoute par kilo.
        $config = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([true, 'kg'], [$config['catalog']['items'][0]['weighed'], $config['catalog']['items'][0]['unitCode']]);
    }

    public function testATypeSoldBothWaysIsAddedAsItWasLastBought(): void
    {
        [$user, $category] = $this->fixture('deuxfacons');
        $store = $this->store($user, 'Lidl Exempleville');
        $group = $this->group($user, 'Banane')->setCompare('kg');
        $loose = $this->product($user, 'BANANE VRAC', $category, $group);
        $packed = $this->product($user, 'BANANES SACHET', $category, $group)->setPackageQuantity(1)->setContentUnit('kg');
        $weighed = $this->receipt($user, $store, '2026-10-03', [['BANANE VRAC', $loose, 1.99]]);
        $weighed->getLines()->first()->setUnit('kg');
        $this->receipt($user, $store, '2026-10-10', [['BANANES SACHET', $packed, 1.50]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $added = function (): array {
            $config = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);

            return [$config['catalog']['items'][0]['weighed'], $config['catalog']['items'][0]['unitCode']];
        };
        self::assertSame([false, 'kg'], $added(), 'Le dernier achat est un sachet.');

        // Rachetees en vrac depuis, dans le meme magasin: au kilo.
        $loose = $this->product_($loose);
        $again = $this->receipt($loose->getUser() ?? self::fail('Compte absent.'), $this->entityManager->getRepository(CourseStore::class)->find($store->getId()), '2026-10-17', [['BANANE VRAC', $loose, 2.09]]);
        $again->getLines()->first()->setUnit('kg');
        $this->entityManager->flush();
        self::assertSame([true, 'kg'], $added());
    }

    public function testTheCompletionPageSaysWhyATicketContentOfTheOtherFamilyBlocks(): void
    {
        [$user, $category] = $this->fixture('complete');
        $store = $this->store($user, 'Lidl Exempleville');
        $perLitre = $this->group($user, 'Sauce soja')->setCompare('l')->setCompareByUser(true);
        $perKilo = $this->group($user, 'Sirop')->setCompare('kg');
        $same = $this->group($user, 'Vinaigre')->setCompare('l');
        $sauce = $this->product($user, 'SUCHIS SAUCE', $category, $perLitre)->setPackageQuantity(250)->setContentUnit('ml');
        $syrup = $this->product($user, 'SIROP', $category, $perKilo)->setPackageQuantity(500)->setContentUnit('g');
        $vinegar = $this->product($user, 'VINAIGRE', $category, $same)->setPackageQuantity(500)->setContentUnit('ml');
        $this->receipt($user, $store, '2026-10-03', [['SUCHIS SAUCE 150G', $sauce, 1.20], ['SIROP 25CL', $syrup, 2.00], ['VINAIGRE 50CL', $vinegar, 1.00]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/courses/complete');
        self::assertResponseIsSuccessful();
        // Poids sur le ticket pour une comparaison au litre; volume sur le ticket pour une comparaison au kilo.
        self::assertStringContainsString('Articles à compléter (2)', $crawler->filter('h1')->text());
        self::assertStringContainsString('Le ticket indique un poids (150 g) : la comparaison est au litre.', $crawler->text());
        self::assertStringContainsString('Le ticket indique un volume (250 ml) : la comparaison est au kilo.', $crawler->text());
        // Meme famille que la comparaison: l'article se compare, aucune raison.
        self::assertSame(2, substr_count($crawler->text(), 'Le ticket indique'));
    }

    private function reload(CourseProductGroup $group): CourseProductGroup
    {
        $this->entityManager->clear();

        return static::getContainer()->get(CourseProductGroupRepository::class)->find($group->getId());
    }

    private function product_(CourseProduct $product): CourseProduct
    {
        $this->entityManager->clear();

        return static::getContainer()->get(CourseProductRepository::class)->find($product->getId());
    }

    /** @return array{0: User, 1: CourseCategory} */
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

        return [$user, Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user])];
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
