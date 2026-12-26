<?php

namespace App\Tests\Functional;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseBarcodeLookup;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\FakeOpenServicesHttpClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Lecteur de code-barres de « Mes courses »: fiche retrouvee a coup sur, fiche proposee, code inconnu, et les trois
 * gestes qui completent une fiche.
 *
 * Open Food Facts est remplace par des reponses connues. Tout est invente.
 */
final class CourseBarcodeTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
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

    public function testACodeReadOnATicketOpensItsCardOthersAreOnlyProposedAndNothingIsWrittenByLooking(): void
    {
        self::assertTrue(CourseBarcodeLookup::valid('3017620422003'));
        self::assertFalse(CourseBarcodeLookup::valid('3017620422004'));
        self::assertFalse(CourseBarcodeLookup::valid('1234567890'));
        self::assertTrue(CourseBarcodeLookup::same('0123456789012', '123456789012'));

        $user = $this->user('codes');
        $other = $this->user('voisin');
        $dairy = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user]);
        self::assertNotNull($dairy);
        $milkCode = self::code('325039000010');
        $spreadCode = self::code('301762042200');
        $chocolateCode = self::code('304692002800');
        $unknownCode = self::code('999999900001');

        $milkGroup = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt('Lait demi-écrémé') ?? '');
        $this->entityManager->persist($milkGroup);
        $milk = $this->product($user, 'LAIT 1/2 ECR UHT', $dairy, $milkGroup);
        $spread = $this->product($user, 'Pâte à tartiner', $dairy, null)->setBarcode($spreadCode);
        $chocolate = $this->product($user, 'Chocolat noir', $dairy, null);
        $foreign = $this->product($other, 'Beurre', static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $other]), null);
        // Le code du lait a ete lu sur un ticket confirme: c'est ce qui le rend sur.
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt('Magasin Exemple') ?? '')->setChain('Exemple')->setCountry('FR');
        $this->entityManager->persist($store);
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('-10 days'))->setTotalAmount(1.05);
        $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt('LAIT 1/2 ECR UHT') ?? '')->setProduct($milk)->setCategory($dairy)->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(1.05)->setLineTotal(1.05)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH)->setBarcode($milkCode));
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();

        FakeOpenServicesHttpClient::$responses = [
            $milkCode => ['status' => 1, 'product' => ['product_name_fr' => 'Lait demi-écrémé UHT', 'brands' => 'Marque Exemple', 'quantity' => '6 x 1 L']],
            $chocolateCode => ['status' => 1, 'product' => ['product_name_fr' => 'Chocolat noir 70 %', 'brands' => 'Autre Marque', 'quantity' => 'environ une tablette']],
            self::code('304692002801') => ['status' => 1, 'product' => ['product_name_fr' => 'Eau de source', 'brands' => 'Autre Marque', 'quantity' => '6 bouteilles de 1,5 L']],
        ];
        $this->client->loginUser($user);
        $get = function (string $code): array {
            $this->client->request('GET', '/courses/barcode/' . $code, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

            return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
        };

        // Lu sur un ticket: la fiche, sans question. Sa contenance manque: celle d'Open Food Facts est donnee, deja
        // analysee.
        [$status, $sure] = $get($milkCode);
        self::assertSame(200, $status);
        self::assertSame(['sure', true, $milk->getPublicId(), 'g' . $milkGroup->getPublicId(), 'Lait demi-écrémé', 'LAIT 1/2 ECR UHT', true, false, []], [$sure['certainty'], $sure['found'], $sure['product']['publicId'], $sure['product']['key'], $sure['product']['name'], $sure['product']['label'], $sure['product']['sizeMissing'], $sure['product']['hasPicture'], $sure['candidates']]);
        self::assertSame(['6 x 1 L', 6, 'l', '6 l'], [$sure['off']['quantity'], $sure['off']['sizeValue'], $sure['off']['sizeUnit'], $sure['off']['sizeText']]);
        // La meme fiche sous l'ecriture a douze chiffres du meme code.
        self::assertSame('sure', $get(substr('0' . $milkCode, 0, 14))[1]['certainty']);

        // Ecrit sur la fiche sans avoir ete lu sur un ticket: propose, jamais ouvert d'office.
        [, $proposed] = $get($spreadCode);
        self::assertSame(['proposed', null, [$spread->getPublicId()]], [$proposed['certainty'], $proposed['product'], array_column($proposed['candidates'], 'publicId')]);
        // Connu d'Open Food Facts seulement: les fiches au nom proche sont proposees; une contenance illisible n'est
        // pas proposee.
        [, $near] = $get($chocolateCode);
        self::assertSame(['proposed', [$chocolate->getPublicId()], 'Chocolat noir 70 %', null, null], [$near['certainty'], array_column($near['candidates'], 'publicId'), $near['off']['name'], $near['off']['sizeValue'], $near['off']['sizeUnit']]);
        // « 6 bouteilles de 1,5 L »: ni 1,5 l ni 9 l ne sont proposes d'office, le texte est montre tel quel.
        [, $pack] = $get(self::code('304692002801'));
        self::assertSame(['6 bouteilles de 1,5 L', null, null], [$pack['off']['quantity'], $pack['off']['sizeValue'], $pack['off']['sizeUnit']]);
        // Inconnu partout.
        [$status, $none] = $get($unknownCode);
        self::assertSame([200, 'none', false, null, [], null, false], [$status, $none['certainty'], $none['found'], $none['product'], $none['candidates'], $none['off'], $none['offUnavailable']]);
        // Cle de controle fausse: refuse, sans rien demander a l'exterieur.
        $asked = count(FakeOpenServicesHttpClient::$requests);
        [$status, $invalid] = $get('3017620422004');
        self::assertSame([422, true], [$status, $invalid['invalid']]);
        self::assertCount($asked, FakeOpenServicesHttpClient::$requests);
        // Regarder n'ecrit rien.
        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        self::assertNull($products->find($chocolate->getId())->getBarcode());
        self::assertNull($products->find($milk->getId())->getPackageQuantity());

        // Les trois gestes: jeton exige.
        $post = function (string $url, array $body, ?string $token): array {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] + ($token !== null ? ['HTTP_X_CSRF_TOKEN' => $token] : []), (string) json_encode($body));

            return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
        };
        self::assertSame(403, $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $chocolateCode], 'jeton-faux')[0]);
        $this->client->request('GET', '/courses/shop/token', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $token = (string) json_decode((string) $this->client->getResponse()->getContent(), true)['token'];

        [$status, $set] = $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $chocolateCode], $token);
        self::assertSame([200, true, $chocolateCode], [$status, $set['ok'], $set['product']['barcode']]);
        // Un code deja porte par une autre fiche n'est pas pose une seconde fois (deux fiches ne sont jamais reunies
        // d'office).
        [$status, $conflict] = $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $spreadCode, 'replace' => true], $token);
        self::assertSame([422, $spread->getPublicId()], [$status, $conflict['conflict']['publicId']]);
        // Une fiche qui a deja un autre code: remplacement seulement s'il est demande.
        [$status, $kept] = $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $unknownCode], $token);
        self::assertSame([422, true, $chocolateCode], [$status, $kept['canReplace'], $kept['current']]);
        self::assertSame(200, $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $unknownCode, 'replace' => true], $token)[0]);
        // Code pose a la main: a la lecture suivante, ce code ouvre directement la fiche.
        $mine = $get($unknownCode)[1];
        self::assertSame(['sure', $chocolate->getPublicId()], [$mine['certainty'], $mine['product']['publicId']]);
        self::assertSame(422, $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => '3017620422004'], $token)[0]);
        // La fiche d'un autre compte n'existe pas.
        self::assertSame(404, $post('/courses/products/' . $foreign->getPublicId() . '/barcode-set', ['barcode' => $chocolateCode], $token)[0]);

        // Contenance acceptee: posee une fois, comme une saisie manuelle.
        [$status, $sized] = $post('/courses/products/' . $milk->getPublicId() . '/size-set', ['quantity' => 6, 'unit' => 'l'], $token);
        self::assertSame([200, '6 l', false], [$status, $sized['product']['size'], $sized['product']['sizeMissing']]);
        self::assertSame(422, $post('/courses/products/' . $milk->getPublicId() . '/size-set', ['quantity' => 1, 'unit' => 'l'], $token)[0]);
        self::assertSame(422, $post('/courses/products/' . $chocolate->getPublicId() . '/size-set', ['quantity' => 3, 'unit' => 'piece'], $token)[0]);
        $this->entityManager->clear();
        self::assertSame('user', $products->find($milk->getId())->getContentSource());
        // La fiche a sa contenance: Open Food Facts n'est plus interroge pour elle.
        $asked = count(FakeOpenServicesHttpClient::$requests);
        self::assertNull($get($milkCode)[1]['off']);
        self::assertCount($asked, FakeOpenServicesHttpClient::$requests);

        // Photo prise par l'appareil.
        $path = tempnam(sys_get_temp_dir(), 'photo');
        $image = imagecreatetruecolor(40, 30);
        imagejpeg($image, $path);
        imagedestroy($image);
        $this->client->request('POST', '/courses/products/' . $milk->getPublicId() . '/picture-set', [], ['image' => new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true)], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF_TOKEN' => $token]);
        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['product']['hasPicture']);
        @unlink($path);
    }

    public function testACodeFollowsOneRuleWhereverItIsTypedAndAWrongOneNeverErasesTheFormerOne(): void
    {
        // Une suite de zeros a une cle juste, et ne designe rien.
        self::assertFalse(CourseBarcodeLookup::valid('00000000'));
        self::assertFalse(CourseBarcodeLookup::valid('0000000000000'));
        // Un numero trop long n'est jamais coupe en un code-barres faux.
        self::assertNull((new CourseProduct())->setBarcode('1234567890123456')->getBarcode());
        self::assertNull((new CourseReceiptLine())->setBarcode('123456789012345')->getBarcode());

        $user = $this->user('regle');
        $dairy = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user]);
        self::assertNotNull($dairy);
        $milkCode = self::code('325039000010');
        $spreadCode = self::code('301762042200');
        $freeCode = self::code('304692002800');
        $milk = $this->product($user, 'LAIT UHT', $dairy, null)->setBarcode($milkCode)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER);
        $spread = $this->product($user, 'Pâte à tartiner', $dairy, null)->setBarcode($spreadCode);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $products = static::getContainer()->get(CourseProductRepository::class);
        $stored = function (CourseProduct $product) use ($products): ?string {
            $this->entityManager->clear();

            return $products->find($product->getId())->getBarcode();
        };

        // Ecran ouvert par le bouton « Retrouver le code-barres par le nom »: un code a la cle fausse est refuse et la
        // fiche garde le sien.
        $url = '/courses/products/' . $milk->getPublicId() . '/barcode';
        $token = $this->client->request('GET', '/courses/products/' . $milk->getPublicId() . '/edit')->filter('form[action$="/enrich"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => $token, 'barcode' => '3017620422004']);
        self::assertResponseRedirects();
        self::assertSame($milkCode, $stored($milk));
        $this->client->request('POST', $url, ['_token' => $token, 'barcode' => '1234']);
        self::assertSame($milkCode, $stored($milk));
        // Un code deja porte par une autre fiche est refuse lui aussi, meme ecrit avec un zero devant.
        $this->client->request('POST', $url, ['_token' => $token, 'barcode' => '0' . $spreadCode]);
        self::assertSame($milkCode, $stored($milk));
        self::assertStringContainsString('Pâte à tartiner', (string) $this->client->followRedirect()->filter('body')->text());
        // Un code juste et libre est pose.
        $this->client->request('POST', $url, ['_token' => $token, 'barcode' => $freeCode]);
        self::assertSame($freeCode, $stored($milk));

        // Formulaire du produit: meme cle de controle; le code que la fiche porte deja n'est pas remis en cause.
        $crawler = $this->client->request('GET', '/courses/products/' . $milk->getPublicId() . '/edit');
        $form = $crawler->filter('form[name="course_product"]')->form();
        $form['course_product[barcode]'] = '3017620422004';
        $this->client->submit($form);
        self::assertStringContainsString('est pas valide : vérifiez les chiffres recopiés', html_entity_decode((string) $this->client->getResponse()->getContent()));
        self::assertSame($freeCode, $stored($milk));
        $form['course_product[barcode]'] = $freeCode;
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/products');
        self::assertSame($freeCode, $stored($milk));

        // Deux ecritures du meme code designent le meme article: au rapprochement d'une ligne de ticket...
        // (Le noyau a redemarre a chaque requete: les services et les objets sont repris du conteneur courant.)
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $milk = $manager->getRepository(CourseProduct::class)->find($milk->getId());
        $owner = $milk->getUser();
        self::assertNotNull($owner);
        $matcher = static::getContainer()->get(\App\Service\Course\CourseProductMatcher::class);
        self::assertSame($milk, $matcher->matchExact($owner, 'LIBELLE INCONNU', [['product' => $milk, 'normalizedName' => 'lait uht']], null, '0' . $freeCode));
        // ... et au rangement du catalogue, qui propose de reunir les deux fiches.
        $double = (new CourseProduct())->setUser($owner)->setEncryptedName($this->encryption->encrypt('LAIT UHT BRIQUE') ?? '')->setCategory($milk->getCategory())->setDefaultUnit(CourseProduct::UNIT_PIECE)->setBarcode('0' . $freeCode);
        $manager->persist($double);
        $manager->flush();
        $summary = static::getContainer()->get(\App\Service\Course\CourseProductOrganizer::class)->organize($owner);
        self::assertSame(['merged' => 0, 'proposed' => 1, 'withdrawn' => 0], $summary);
        self::assertFalse($double->isArchived());
    }

    /** Douze chiffres, et leur cle de controle. */
    private static function code(string $twelve): string
    {
        $sum = 0;
        foreach (str_split(strrev($twelve)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return $twelve . ((10 - $sum % 10) % 10);
    }

    /** Un paquet dont seul le nombre d'unites est connu a un contenu: rien n'est demande a Open Food Facts. */
    public function testAPackKnownByItsCountHasAContent(): void
    {
        $user = $this->user('nombre');
        $family = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user]);
        $eggs = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt('Œufs') ?? '')->setCompare('unit', 'œuf');
        $this->entityManager->persist($eggs);
        [$boxCode, $waterCode] = [self::code('325039000011'), self::code('325039000012')];
        $this->product($user, 'BOITE OEUFS', $family, $eggs)->setBarcode($boxCode)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER)->setUnitCount(10);
        $this->product($user, 'EAU PACK', $family, null)->setBarcode($waterCode)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER)->setUnitCount(6)->setPackageQuantity(6.9)->setContentUnit('l');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $get = function (string $code): array {
            $this->client->request('GET', '/courses/barcode/' . $code, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            $product = json_decode((string) $this->client->getResponse()->getContent(), true)['product'];

            return [$product['size'], $product['sizeMissing']];
        };
        self::assertSame([['10 œufs', false], ['6 × 1,15 l', false]], [$get($boxCode), $get($waterCode)]);
        self::assertSame([], FakeOpenServicesHttpClient::$requests);
    }

    private function user(string $username): User
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        // Les familles des Courses se rangent sous la categorie « Alimentation » de la Banque.
        $this->entityManager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE));
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);

        return $user;
    }

    private function product(User $user, string $name, CourseCategory $category, ?CourseProductGroup $group): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group);
        $this->entityManager->persist($product);

        return $product;
    }
}
