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
 * Lecteur de code-barres de « Mes courses »: fiche retrouvee a coup sûr, fiche proposee, code inconnu, et
 * les trois gestes qui completent une fiche. Open Food Facts est remplace par des reponses connues.
 * Tout est invente.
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
        // Le code du lait a ete lu sur un ticket confirme: c'est ce qui le rend sûr.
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
        ];
        $this->client->loginUser($user);
        $get = function (string $code): array {
            $this->client->request('GET', '/courses/barcode/' . $code, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

            return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
        };

        // Lu sur un ticket: la fiche, sans question. Sa contenance manque: celle d'Open Food Facts est donnee, deja analysee.
        [$status, $sure] = $get($milkCode);
        self::assertSame(200, $status);
        self::assertSame(['sure', true, $milk->getPublicId(), 'g' . $milkGroup->getPublicId(), 'Lait demi-écrémé', 'LAIT 1/2 ECR UHT', true, false, []], [$sure['certainty'], $sure['found'], $sure['product']['publicId'], $sure['product']['key'], $sure['product']['name'], $sure['product']['label'], $sure['product']['sizeMissing'], $sure['product']['hasPicture'], $sure['candidates']]);
        self::assertSame(['6 x 1 L', 6, 'l', '6 l'], [$sure['off']['quantity'], $sure['off']['sizeValue'], $sure['off']['sizeUnit'], $sure['off']['sizeText']]);
        // La meme fiche sous l'ecriture a douze chiffres du meme code.
        self::assertSame('sure', $get(substr('0' . $milkCode, 0, 14))[1]['certainty']);

        // Ecrit sur la fiche sans avoir ete lu sur un ticket: propose, jamais ouvert d'office.
        [, $proposed] = $get($spreadCode);
        self::assertSame(['proposed', null, [$spread->getPublicId()]], [$proposed['certainty'], $proposed['product'], array_column($proposed['candidates'], 'publicId')]);
        // Connu d'Open Food Facts seulement: les fiches au nom proche sont proposees; une contenance illisible n'est pas proposee.
        [, $near] = $get($chocolateCode);
        self::assertSame(['proposed', [$chocolate->getPublicId()], 'Chocolat noir 70 %', null, null], [$near['certainty'], array_column($near['candidates'], 'publicId'), $near['off']['name'], $near['off']['sizeValue'], $near['off']['sizeUnit']]);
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
        // Un code deja porte par une autre fiche n'est pas pose une seconde fois (deux fiches ne sont jamais reunies d'office).
        [$status, $conflict] = $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $spreadCode, 'replace' => true], $token);
        self::assertSame([422, $spread->getPublicId()], [$status, $conflict['conflict']['publicId']]);
        // Une fiche qui a deja un autre code: remplacement seulement s'il est demande.
        [$status, $kept] = $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $unknownCode], $token);
        self::assertSame([422, true, $chocolateCode], [$status, $kept['canReplace'], $kept['current']]);
        self::assertSame(200, $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => $unknownCode, 'replace' => true], $token)[0]);
        // Pose par l'utilisateur lui-meme: a la lecture suivante, ce code ouvre directement la fiche.
        $mine = $get($unknownCode)[1];
        self::assertSame(['sure', $chocolate->getPublicId()], [$mine['certainty'], $mine['product']['publicId']]);
        self::assertSame(422, $post('/courses/products/' . $chocolate->getPublicId() . '/barcode-set', ['barcode' => '3017620422004'], $token)[0]);
        // La fiche d'un autre compte n'existe pas.
        self::assertSame(404, $post('/courses/products/' . $foreign->getPublicId() . '/barcode-set', ['barcode' => $chocolateCode], $token)[0]);

        // Contenance acceptee: posee une fois, comme une saisie de l'utilisateur.
        [$status, $sized] = $post('/courses/products/' . $milk->getPublicId() . '/size-set', ['quantity' => 6, 'unit' => 'l'], $token);
        self::assertSame([200, '6 l', false], [$status, $sized['product']['size'], $sized['product']['sizeMissing']]);
        self::assertSame(422, $post('/courses/products/' . $milk->getPublicId() . '/size-set', ['quantity' => 1, 'unit' => 'l'], $token)[0]);
        self::assertSame(422, $post('/courses/products/' . $chocolate->getPublicId() . '/size-set', ['quantity' => 3, 'unit' => 'piece'], $token)[0]);
        $this->entityManager->clear();
        self::assertSame('user', $products->find($milk->getId())->getContentSource());
        // La fiche a maintenant sa contenance: Open Food Facts n'est plus interroge pour elle.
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

    /** Douze chiffres, et leur cle de controle. */
    private static function code(string $twelve): string
    {
        $sum = 0;
        foreach (str_split(strrev($twelve)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return $twelve . ((10 - $sum % 10) % 10);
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
