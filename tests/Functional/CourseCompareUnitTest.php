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

/**
 * Unite de comparaison d'un produit: le champ « Unite de comparaison » de « Modifier le produit » regle celle de
 * son nom usuel (ou, sans nom usuel, celle de l'article), « Vendu » garde son role, et un article qui porte sa
 * propre unite la passe a son nom usuel. Tout est invente.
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

    public function testTheFieldDrivesTheUsualNameAndMarksItAsTheUsersChoice(): void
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

        // Automatique: sixieme choix affiche et choisi, avec le nombre d'articles (les archives ne comptent pas).
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(['À la pièce', 'Au kilo (kg)', 'Au gramme (g)', 'Au litre (l)', 'Au millilitre (ml)', 'Réglée sur la fiche : automatique'], $crawler->filter('#course_product_compareUnit option')->each(static fn ($o): string => $o->text()));
        self::assertSame('keep', $crawler->filter('#course_product_compareUnit option[selected]')->attr('value'));
        self::assertStringContainsString('S\'applique aux 2 articles de « Sauce soja ».', $crawler->text());
        self::assertStringStartsWith('Vendu', trim($crawler->filter('label[for=course_product_defaultUnit]')->text()));

        // Enregistrer sans toucher: rien ne change, rien n'est verrouille.
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        $group = $this->reload($group);
        self::assertSame([null, false], [$group->getCompareUnit(), $group->isCompareByUser()]);

        // Au millilitre: stocke au litre, et c'est le choix de l'utilisateur.
        $crawler = $this->client->request('GET', $url);
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['course_product[compareUnit]'] = 'ml';
        $this->client->submit($form);
        $group = $this->reload($group);
        self::assertSame(['l', true], [$group->getCompareUnit(), $group->isCompareByUser()]);
        $crawler = $this->client->request('GET', $url);
        self::assertSame('l', $crawler->filter('#course_product_compareUnit option[selected]')->attr('value'));
        self::assertCount(5, $crawler->filter('#course_product_compareUnit option'));

        // Au gramme: stocke au kilo; « Vendu » (ml ici) ne touche pas a la comparaison.
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['course_product[compareUnit]'] = 'g';
        $form['course_product[defaultUnit]'] = 'ml';
        $this->client->submit($form);
        $group = $this->reload($group);
        self::assertSame(['kg', true], [$group->getCompareUnit(), $group->isCompareByUser()]);
        self::assertSame('ml', static::getContainer()->get(CourseProductRepository::class)->find($sauce->getId())->getDefaultUnit());

        // « Vendu » seul: la comparaison reste ce qu'elle etait.
        $crawler = $this->client->request('GET', $url);
        self::assertSame('kg', $crawler->filter('#course_product_compareUnit option[selected]')->attr('value'));
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['course_product[defaultUnit]'] = 'piece';
        $this->client->submit($form);
        self::assertSame('kg', $this->reload($group)->getCompareUnit());
    }

    public function testAnUnchangedValueDoesNotLockTheChoiceMadeByClaude(): void
    {
        [$user, $category] = $this->fixture('claude');
        $group = $this->group($user, 'Lait')->setCompare('l');
        $milk = $this->product($user, 'LAIT 1L', $category, $group);
        $eggs = $this->group($user, 'Oeufs')->setCompare('unit', 'œuf');
        $egg = $this->product($user, 'OEUFS', $category, $eggs);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/courses/products/' . $milk->getPublicId() . '/edit');
        self::assertStringContainsString('S\'applique au seul article de « Lait » pour l\'instant.', $crawler->text());
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['course_product[compareUnit]'] = 'l';
        $this->client->submit($form);
        $group = $this->reload($group);
        self::assertSame(['l', false], [$group->getCompareUnit(), $group->isCompareByUser()], 'Une valeur identique a celle affichee ne verrouille pas le choix de Claude.');

        // Unite comptee: le sixieme choix porte le nom compte, et l'enregistrement ne change rien.
        $crawler = $this->client->request('GET', '/courses/products/' . $egg->getPublicId() . '/edit');
        self::assertSame('Réglée sur la fiche : à l\'unité comptée (œuf)', $crawler->filter('#course_product_compareUnit option[selected]')->text());
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        $eggs = $this->reload($eggs);
        self::assertSame(['unit', 'œuf', false], [$eggs->getCompareUnit(), $eggs->getCompareLabel(), $eggs->isCompareByUser()]);
    }

    public function testAnArticleWithoutUsualNameKeepsItsUnitAndTheCatalogueUsesIt(): void
    {
        [$user, $category] = $this->fixture('sans');
        $store = $this->store($user, 'Lidl Exempleville');
        $article = $this->product($user, 'SIROP 500ML', $category, null)->setPackageQuantity(500)->setContentUnit('ml');
        $this->receipt($user, $store, '2026-10-03', [['SIROP 500ML', $article, 2.00]]);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/products/' . $article->getPublicId() . '/edit';

        $crawler = $this->client->request('GET', $url);
        self::assertSame('Automatique', $crawler->filter('#course_product_compareUnit option[selected]')->text());
        self::assertStringContainsString('Gardée sur cet article ; elle passera à son nom usuel quand il en aura un.', $crawler->text());
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        self::assertNull($this->product_($article)->getCompareUnit(), 'Enregistrer sans toucher ne pose rien.');

        $form = $this->client->request('GET', $url)->selectButton('Enregistrer')->form();
        $form['course_product[compareUnit]'] = 'ml';
        $this->client->submit($form);
        self::assertSame('l', $this->product_($article)->getCompareUnit());
        $this->entityManager->clear();
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $entry = $catalog->entry($this->entityManager->getRepository(User::class)->find($user->getId()), 'p' . $article->getPublicId());
        self::assertSame(['l', 4.0], [$entry['unit'], round($entry['byStore'][(int) $store->getId()]['compare']['price'], 2)]);

        // Au kilo: le contenu en millilitres ne s'y ramene pas.
        $form = $this->client->request('GET', $url)->selectButton('Enregistrer')->form();
        $form['course_product[compareUnit]'] = 'kg';
        $this->client->submit($form);
        self::assertSame('kg', $this->product_($article)->getCompareUnit());
        $this->entityManager->clear();
        $catalog->reset();
        $entry = $catalog->entry($this->entityManager->getRepository(User::class)->find($user->getId()), 'p' . $article->getPublicId());
        self::assertSame(['kg', 1], [$entry['unit'], $entry['missing']]);
    }

    public function testTheUnitPassesToTheUsualNameWithTheConflictRule(): void
    {
        [$user, $category] = $this->fixture('transfert');
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $byClaude = $this->group($user, 'Sauce')->setCompare('kg');
        $byUser = $this->group($user, 'Sirop')->setCompare('l')->setCompareByUser(true);
        $first = $this->product($user, 'A', $category, null)->setCompareUnit('l');
        $second = $this->product($user, 'B', $category, null)->setCompareUnit('kg');
        $third = $this->product($user, 'C', $category, null)->setCompareUnit('piece');
        $this->entityManager->flush();

        // Nom usuel regle par Claude: le choix de l'utilisateur (porte par l'article) passe devant.
        $organizer->assign($user, $first, 'Sauce');
        self::assertSame(['l', true, null], [$byClaude->getCompareUnit(), $byClaude->isCompareByUser(), $first->getCompareUnit()]);
        // Nom usuel regle par l'utilisateur: le sien reste, l'unite de l'article est effacee.
        $organizer->assign($user, $second, 'Sirop');
        self::assertSame(['l', true, null], [$byUser->getCompareUnit(), $byUser->isCompareByUser(), $second->getCompareUnit()]);
        // Nom usuel nouveau: il prend l'unite de l'article.
        $group = $organizer->assign($user, $third, 'Pain');
        self::assertSame(['piece', true, null], [$group->getCompareUnit(), $group->isCompareByUser(), $third->getCompareUnit()]);

        // Fusion: la fiche gardee, sans nom usuel ni unite, reprend celle de l'autre.
        $manager = static::getContainer()->get(CourseProductManager::class);
        $target = $this->product($user, 'D', $category, null);
        $source = $this->product($user, 'E', $category, null)->setCompareUnit('kg');
        $this->entityManager->flush();
        $manager->merge($user, $source, $target);
        self::assertSame('kg', $target->getCompareUnit());
    }

    public function testAnArticleLeavingItsUsualNameKeepsItsUnit(): void
    {
        [$user, $category] = $this->fixture('depart');
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $byClaude = $this->group($user, 'Sauce')->setCompare('l');
        $article = $this->product($user, 'SAUCE A', $category, $byClaude);
        $this->product($user, 'SAUCE B', $category, $byClaude);
        $this->entityManager->flush();

        // Nom usuel retire: l'article garde l'unite, meme choisie par Claude.
        $organizer->assign($user, $article, '');
        self::assertNull($article->getGroup());
        self::assertSame('l', $article->getCompareUnit());
        self::assertSame(['l', false], [$byClaude->getCompareUnit(), $byClaude->isCompareByUser()], 'Le nom usuel quitte ne change pas.');

        // Plus tard, un autre nom usuel regle par Claude: l'unite gardee compte comme le choix de l'utilisateur.
        $other = $this->group($user, 'Condiment')->setCompare('kg');
        $this->entityManager->flush();
        $organizer->assign($user, $article, 'Condiment');
        self::assertSame(['l', true, null], [$other->getCompareUnit(), $other->isCompareByUser(), $article->getCompareUnit()]);

        // Par le formulaire: effacer le nom usuel garde aussi l'unite.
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

    public function testTheFormTransfersThenAppliesTheExplicitChoiceToTheNewUsualName(): void
    {
        [$user, $category] = $this->fixture('forme');
        $group = $this->group($user, 'Sauce')->setCompare('kg');
        $this->product($user, 'DEJA LA', $category, $group);
        $article = $this->product($user, 'NOUVEAU', $category, null)->setCompareUnit('l');
        $other = $this->product($user, 'AUTRE', $category, null)->setCompareUnit('l');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/products/' . $article->getPublicId() . '/edit';

        // Nom usuel seul: l'unite de l'article passe au nom usuel (choix de l'utilisateur contre celui de Claude).
        $form = $this->client->request('GET', $url)->selectButton('Enregistrer')->form();
        $form['course_product[usualName]'] = 'Sauce';
        $this->client->submit($form);
        $group = $this->reload($group);
        self::assertSame(['l', true, null], [$group->getCompareUnit(), $group->isCompareByUser(), $this->product_($article)->getCompareUnit()]);

        // Nouveau nom usuel ET unite changee dans la meme saisie: le choix explicite s'applique au nom obtenu.
        $form = $this->client->request('GET', '/courses/products/' . $other->getPublicId() . '/edit')->selectButton('Enregistrer')->form();
        $form['course_product[usualName]'] = 'Sirop';
        $form['course_product[compareUnit]'] = 'g';
        $this->client->submit($form);
        $sirop = static::getContainer()->get(CourseProductGroupRepository::class)->findOneBy(['user' => $user, 'archivedAt' => null, 'compareUnit' => 'kg']);
        self::assertNotNull($sirop);
        self::assertSame(['Sirop', true, null], [$this->encryption->decrypt($sirop->getEncryptedName()), $sirop->isCompareByUser(), $this->product_($other)->getCompareUnit()]);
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
        self::assertTrue($config['catalog']['items'][0]['weighed']);
        // Sans unite donnee, le prix vu en rayon se range dans l'unite « Vendu ».
        $this->client->request('POST', '/courses/products/' . $flour->getPublicId() . '/shelf-price', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $config['token']], (string) json_encode(['store' => $store->getPublicId(), 'price' => '1,10']));
        self::assertResponseIsSuccessful();
        self::assertSame('kg', $this->entityManager->getConnection()->fetchOne("SELECT unit FROM course_price_observation WHERE source = 'shelf'"));
        self::assertSame('kg', $this->reload($group)->getCompareUnit());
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

        return [$user, static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée'])];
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
