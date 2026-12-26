<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptFormat;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseSettings;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ecrans de la partie Courses: reglage d'un format de ticket depuis un
 * ticket importe, relecture par Claude a la demande (service remplace par une reponse connue),
 * reglages, offres, liste de courses avec article libre.
 */
final class CourseFeaturesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        FakeReceiptAiClient::$response = null;
        FakeReceiptAiClient::$calls = [];
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testAFormatIsSetFromAnImportedReceiptThenServesAndCanBeDeleted(): void
    {
        $user = $this->user('format');
        $text = "MARCHE EXEMPLE\n99000 EXEMPLEVILLE\nArticle PU Qte Montant\nPommes golden 2,10 2 4,20 A\nRemise fidélité -0,50\nPain complet 1,80 1 1,80 A\nTOTAL A REGLER 5,50\nCarte 5,50\n12/10/2026 09:12";
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setPurchaseDate(null)
            ->setEncryptedOcrRawText($this->encryption->encrypt($text));
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/receipts/' . $receipt->getPublicId();

        // L'ecran de relecture propose le reglage; l'ecran de reglage montre le texte lu, numerote.
        $crawler = $this->client->request('GET', $url . '/review');
        self::assertCount(1, $crawler->filter('a[href="' . $url . '/format"]'));
        $crawler = $this->client->request('GET', $url . '/format');
        self::assertResponseIsSuccessful();
        self::assertSame('Pommes golden 2,10 2 4,20 A', trim($crawler->filter('[data-line="4"] span')->last()->text()));
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $format = ['name' => 'Marché Exemple', 'detectText' => 'MARCHE EXEMPLE', 'country' => 'FR', 'start' => 'Article', 'end' => 'TOTAL', 'totalWord' => 'A REGLER', 'label' => 'same', 'before' => ['', ''], 'after' => ['unit', 'qty', 'total', 'skip?', ''], 'detail' => 'none'];

        // Apercu en direct: rien n'est enregistre.
        $this->client->request('POST', $url . '/format/preview', ['_token' => $token, 'format' => $format]);
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([true, 5.5, 5.5, true, 2], [$preview['recognised'], $preview['total'], $preview['sum'], $preview['balanced'], count($preview['lines'])]);
        self::assertSame(['Pommes golden', 2, 0.5], [$preview['lines'][0]['label'], $preview['lines'][0]['quantity'], $preview['lines'][0]['discount']]);
        self::assertCount(0, $this->entityManager->getRepository(CourseReceiptFormat::class)->findAll());

        // Un format sans colonne "montant" est refuse.
        $crawler = $this->client->request('POST', $url . '/format', ['_token' => $token, 'formatId' => 'new', 'format' => ['after' => ['unit']] + $format]);
        self::assertStringContainsString('Montant de la ligne', (string) $crawler->filter('#flash-messages')->attr('data-flashes'));

        $this->client->request('POST', $url . '/format', ['_token' => $token, 'formatId' => 'new', 'format' => $format]);
        self::assertResponseRedirects($url . '/review');
        $this->entityManager->clear();
        $saved = $this->entityManager->getRepository(CourseReceiptFormat::class)->findAll();
        self::assertCount(1, $saved);
        $reread = static::getContainer()->get(CourseReceiptRepository::class)->findOneForUserByPublicId($user, $receipt->getPublicId());
        // Le ticket a ete relu avec le format: deux lignes, la remise sur la premiere, le total et la date.
        self::assertSame(['custom:' . $saved[0]->getPublicId(), 2, 5.5, '2026-10-12', 'Marché Exemple'], [$reread->getReadingFormat(), $reread->getLines()->count(), $reread->getDetectedTotal(), $reread->getPurchaseDate()?->format('Y-m-d'), $reread->getStoreChainGuess()]);
        self::assertSame(0.5, $reread->getLines()->first()->getDiscountAmount());

        // Suppression: la lecture integree reprend, le ticket est relu sans le format.
        $crawler = $this->client->request('GET', $url . '/format');
        $this->client->request('POST', '/courses/formats/' . $saved[0]->getPublicId() . '/delete', ['_token' => (string) $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value'), 'receipt' => $receipt->getPublicId()]);
        self::assertResponseRedirects($url . '/review');
        $this->entityManager->clear();
        self::assertSame('generic', static::getContainer()->get(CourseReceiptRepository::class)->findOneForUserByPublicId($user, $receipt->getPublicId())->getReadingFormat());
    }

    public function testClaudeRereadsOnDemandReplacesTheLinesAndIsCounted(): void
    {
        $user = $this->user('claude');
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setPurchaseDate(null)
            ->setEncryptedOcrRawText($this->encryption->encrypt("AUCHAN\nVous avez été accueilli par PRENOM\n#CAROLA BLEUE EAU M.. 2,15\nTotal 2,75 €\nCarte bancaire 2,75\nTVA 5,50% 0,14\nMerci de votre visite"));
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/receipts/' . $receipt->getPublicId();

        // Sans cle: pas de bouton.
        $crawler = $this->client->request('GET', $url . '/review');
        self::assertCount(0, $crawler->filter('form[action="' . $url . '/ai-read"]'));

        FakeReceiptAiClient::$response = [
            'store_name' => 'Auchan Exempleville', 'chain' => 'Auchan', 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 3.00,
            // Une consigne que Claude prend pour un article redevient une consigne, comme dans la lecture locale.
            'lines' => [['label' => 'Pfand 0,25 EM', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 0.25, 'line_total' => 0.25, 'discount' => 0, 'barcode' => null], ['label' => 'CAROLA BLEUE EAU M', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 2.75, 'line_total' => 2.75, 'discount' => 0, 'barcode' => null]],
            'payments' => [['label' => 'CARTE BANCAIRE', 'kind' => 'card', 'amount' => 3.00]],
            'notes' => '',
        ];
        $crawler = $this->client->request('GET', $url . '/review');
        $form = $crawler->filter('form[action="' . $url . '/ai-read"]');
        self::assertCount(1, $form);
        // Une fois confirmee, la demande ne peut pas partir deux fois (tests/e2e/receipt-safety.spec.js).
        self::assertSame(['confirm busy', 'confirm#submit submit->busy#show'], [$form->attr('data-controller'), $form->attr('data-action')]);
        $this->client->request('POST', $url . '/ai-read', ['_token' => (string) $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects($url . '/review');
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('Lignes lues par Claude Opus 5.6', $crawler->filter('main')->text());
        $rows = $crawler->filter('[data-course-receipt-review-target="rows"] [data-review-row]');
        self::assertSame(['0,25', '2,75'], $rows->filter('[data-review-amount]')->each(static fn ($node): string => (string) $node->attr('value')));
        self::assertSame(['deposit', 'product'], $rows->filter('[data-review-kind] option[selected]')->each(static fn ($node): string => (string) $node->attr('value')));
        self::assertSame(['3,00', '2026-11-07'], [$crawler->filter('#review-total')->attr('value'), $crawler->filter('#review-purchase-date')->attr('value')]);
        // Ce qui est parti: le texte sans le nom du caissier, et aucune image (le ticket n'a pas de fichier).
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertStringNotContainsString('PRENOM', FakeReceiptAiClient::$calls[0]['instruction']);
        self::assertSame(0, FakeReceiptAiClient::$calls[0]['images']);

        $this->entityManager->clear();
        $usages = $this->entityManager->getRepository(CourseAiUsage::class)->findAll();
        self::assertCount(1, $usages);
        self::assertSame([CourseAiUsage::TRIGGER_MANUAL, CourseAiUsage::STATUS_OK, true, 5000, 1000, 0.0348], [$usages[0]->getTrigger(), $usages[0]->getStatus(), $usages[0]->isAdopted(), $usages[0]->getInputTokens(), $usages[0]->getOutputTokens(), $usages[0]->getEstimatedCost()]);

        // Les reglages montrent le compteur et s'enregistrent.
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
        // Le premier compteur est celui des lectures de tickets; celui de la recherche des produits suit, a part.
        self::assertSame(['1', '0', '5 000 / 1 000', '0,03 $'], $crawler->filter('#lecture-tickets dl')->filter('dd')->each(static fn ($node): string => trim($node->text())));
        self::assertSame(['30 % · 1 500 sur 5 000', '0,01 $'], $crawler->filter('#budget-claude dl dd')->each(static fn ($node): string => trim($node->text())));
        self::assertStringContainsString('Économie due au cache ce mois-ci', $crawler->filter('#budget-claude')->text());
        self::assertSame(['0', '0', '0', '0,00 $'], $crawler->filter('#recherche-produits dl')->filter('dd')->each(static fn ($node): string => trim($node->text())));
        $this->client->request('POST', '/courses/settings', ['_token' => (string) $crawler->filter('main form')->reduce(static fn ($node): bool => $node->filter('[name="aiModel"]')->count() > 0)->filter('input[name="_token"]')->attr('value'), 'aiModel' => 'claude-haiku-5-5', 'priceMaxAgeDays' => '90']);
        self::assertResponseRedirects('/courses/settings');
        $this->entityManager->clear();
        $settings = $this->entityManager->getRepository(CourseSettings::class)->findAll()[0];
        self::assertSame([false, 'claude-haiku-5-5', 90], [$settings->isAiAutoEnabled(), $settings->getAiModel(), $settings->getPriceMaxAgeDays()]);
        // Le palier paye du compte n'est pas touche par ce formulaire.
        self::assertSame([15, 15], [$settings->getAiPlanChosen(), $settings->getAiPlanPaid()]);
    }

    public function testAnOfferIsEnteredAndAShoppingListTakesItWithAFreeItem(): void
    {
        $user = $this->user('offers');
        $bank = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($bank);
        $category = (new CourseCategory())->setUser($user)->setName('Cremerie')->setParentCategory($bank)->setColor('#0891b2')->setIcon('cheese');
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt('Super U Exempleville') ?? '');
        $milk = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt('Lait') ?? '')->setCategory($category);
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setPurchaseDate(new \DateTime('-10 days'))->setTotalAmount(0.98)->markConfirmed();
        $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt('LAIT UHT 1L') ?? '')->setProduct($milk)->setCategory($category)->setQuantity(1)->setUnitPrice(0.98)->setLineTotal(0.98));
        $list = (new CourseShoppingList())->setUser($user)->setName('Semaine 49');
        foreach ([$category, $store, $milk, $receipt, $list] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/courses/offers');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $offer = ['_token' => $token, 'product' => $milk->getPublicId(), 'store' => $store->getPublicId(), 'unitPrice' => '0,79', 'unit' => 'piece', 'startsOn' => (new \DateTime('-1 day'))->format('Y-m-d'), 'endsOn' => (new \DateTime('-2 days'))->format('Y-m-d'), 'note' => 'avec la carte'];
        // Une fin avant le debut est refusee.
        $crawler = $this->client->request('POST', '/courses/offers', $offer);
        self::assertStringContainsString('la fin après le début', (string) json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true)['error'][0]);
        // Un jour qui n'existe pas, ou une annee mal tapee, aussi.
        foreach ([['startsOn' => '0026-11-07', 'endsOn' => date('Y-m-d')], ['startsOn' => '2026-02-31', 'endsOn' => date('Y-m-d')], ['startsOn' => date('Y-m-d'), 'endsOn' => '2199-01-01']] as $dates) {
            $crawler = $this->client->request('POST', '/courses/offers', $dates + $offer);
            self::assertStringContainsString('des jours qui existent, entre 2000 et 2099', (string) json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true)['error'][0]);
        }
        $this->client->request('POST', '/courses/offers', ['endsOn' => (new \DateTime('+5 days'))->format('Y-m-d')] + $offer);
        self::assertResponseRedirects('/courses/offers');
        self::assertCount(1, $this->entityManager->getRepository(CourseOffer::class)->findAll());

        // Liste de courses: 3 laits et un article libre, ajoutes comme le fait l'ecran de preparation.
        $listUrl = '/courses/shopping-lists/' . $list->getPublicId();
        $crawler = $this->client->request('GET', $listUrl);
        self::assertResponseIsSuccessful();
        $config = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Semaine 49', $config['state']['list']['name']);
        $add = function (array $body) use ($config, $list): array {
            $this->client->request('POST', '/courses/shop/add', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $config['token']], (string) json_encode(['list' => $list->getPublicId()] + $body));

            return json_decode((string) $this->client->getResponse()->getContent(), true);
        };
        $add(['key' => 'p' . $milk->getPublicId(), 'quantity' => 3]);
        $state = $add(['label' => 'Piles LR6']);
        $lines = array_column($state['items'], null, 'name');
        // L'offre a 0,79 remplace le prix du ticket (0,98): 3 x 0,79 = 2,37.
        $price = $lines['Lait']['prices'][$store->getPublicId()];
        self::assertSame([2.37, 'offer'], [$price['total'], $price['src']]);
        self::assertSame(['Piles LR6'], $state['unpriced']);
        self::assertSame([2.37, ['Piles LR6']], [$state['routes'][0]['total'], $state['routes'][0]['missing']]);

        // La vue d'ensemble des prix et la page du produit s'affichent.
        $this->client->request('GET', '/courses/analytics');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/courses/analytics?product=' . $milk->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('offre saisie, valable jusqu', $crawler->filter('main')->text());
        self::assertStringContainsString('0,98 € / l', $crawler->filter('main')->text());
    }

    /**
     * Le formulaire de profil d'import ne demande pas de « séparateur » (le fichier est lu d'apres ses en-tetes).
     *
     * La colonne existe en base, avec sa valeur par defaut.
     */
    public function testAnImportProfileIsCreatedWithoutAskingForADelimiter(): void
    {
        $user = $this->user('profil');
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/import-profiles/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name$="[delimiter]"]'));
        $form = $crawler->filter('form[name="course_import_profile"]')->form([
            'course_import_profile[name]' => 'Export Drive',
            'course_import_profile[mappingLabel]' => 'Produit',
            'course_import_profile[mappingTotal]' => 'Montant',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/import-profiles');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Export Drive', $crawler->filter('main')->text());
        $profiles = $this->entityManager->getRepository(\App\Entity\CourseImportProfile::class)->findBy(['user' => $user]);
        self::assertCount(1, $profiles);
        self::assertSame(['label' => 'Produit', 'total' => 'Montant'], $profiles[0]->getMapping());
        self::assertSame(';', $profiles[0]->getDelimiter());
    }

    private function user(string $username): User
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $this->entityManager->persist($user);
        $this->entityManager->persist($account);
        $this->entityManager->flush();
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();

        return $user;
    }
}
