<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\BankTransaction;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Verifie le chemin complet du module Courses sans dependre du binaire Tesseract : un
 * App\Entity\CourseReceipt "pending_review" est seede directement (comme le ferait
 * App\Service\Course\CourseReceiptImportService apres extraction), puis on passe par l'ecran de
 * relecture/confirmation HTTP pour verifier que la App\Entity\BankTransaction agregee (et sa
 * ventilation eventuelle) est correctement creee dans Bank Manager.
 */
final class CourseExperienceTest extends WebTestCase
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

    public function testConfirmingASingleCategoryReceiptCreatesTheAggregatedBankTransaction(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('single-category');
        $courseCategory = $this->courseCategory($user, $foodCategory, 'Epicerie salee');
        $store = $this->store($user, 'Carrefour Melun');
        $product = $this->product($user, 'Pain de mie', $courseCategory);
        $receipt = $this->pendingReceipt($user, [
            ['label' => 'Pain de mie', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 2.35, 'product' => $product, 'category' => $courseCategory],
        ]);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $this->paid([
            '_token' => $token,
            'account' => $account->getPublicId(),
            'purchaseDate' => '2026-08-01',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'lines' => [
                0 => [
                    'rawLabel' => 'Pain de mie',
                    'product' => $product->getPublicId(),
                    'newProductName' => '',
                    'category' => $courseCategory->getPublicId(),
                    'quantity' => '1',
                    'unit' => 'piece',
                    'unitPrice' => '',
                    'lineTotal' => '2.35',
                ],
            ],
        ]));

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        /** @var CourseReceiptRepository $receipts */
        $receipts = static::getContainer()->get(CourseReceiptRepository::class);
        $confirmed = $receipts->findOneForUserByPublicId($user, $receipt->getPublicId());
        self::assertNotNull($confirmed);
        self::assertTrue($confirmed->isConfirmed());
        self::assertNotNull($this->transactionOf($confirmed));

        $transaction = $this->transactionOf($confirmed);
        self::assertSame(-2.35, $transaction->getAmount());
        self::assertSame($foodCategory->getPublicId(), $transaction->getCategory()?->getPublicId());
        self::assertSame($account->getPublicId(), $transaction->getAccount()?->getPublicId());

        /** @var BankTransactionRepository $transactions */
        $transactions = static::getContainer()->get(BankTransactionRepository::class);
        self::assertCount(1, $transactions->findRecentForUser($user, 10));
    }

    public function testConfirmingLinesAcrossTwoParentCategoriesSplitsTheBankTransaction(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('multi-category');
        $hygieneParent = (new BankCategory())->setUser($user)->setName('Hygiene')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($hygieneParent);
        $foodCourseCategory = $this->courseCategory($user, $foodCategory, 'Epicerie salee');
        $hygieneCourseCategory = $this->courseCategory($user, $hygieneParent, 'Hygiene & Beaute');
        $store = $this->store($user, 'Leclerc Drive');
        $bread = $this->product($user, 'Pain de mie', $foodCourseCategory);
        $soap = $this->product($user, 'Savon', $hygieneCourseCategory);
        $receipt = $this->pendingReceipt($user, [
            ['label' => 'Pain de mie', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 2.00, 'product' => $bread, 'category' => $foodCourseCategory],
            ['label' => 'Savon', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 3.00, 'product' => $soap, 'category' => $hygieneCourseCategory],
        ]);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $this->paid([
            '_token' => $token,
            'account' => $account->getPublicId(),
            'purchaseDate' => '2026-08-01',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'lines' => [
                0 => ['rawLabel' => 'Pain de mie', 'product' => $bread->getPublicId(), 'newProductName' => '', 'category' => $foodCourseCategory->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '2.00'],
                1 => ['rawLabel' => 'Savon', 'product' => $soap->getPublicId(), 'newProductName' => '', 'category' => $hygieneCourseCategory->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '3.00'],
            ],
        ]));

        self::assertResponseRedirects();

        /** @var CourseReceiptRepository $receipts */
        $receipts = static::getContainer()->get(CourseReceiptRepository::class);
        $confirmed = $receipts->findOneForUserByPublicId($user, $receipt->getPublicId());
        $transaction = $this->transactionOf($confirmed);
        self::assertNotNull($transaction);
        self::assertSame(-5.0, $transaction->getAmount());

        /** @var BankTransactionSplitRepository $splitRepository */
        $splitRepository = static::getContainer()->get(BankTransactionSplitRepository::class);
        $splits = $splitRepository->findForTransaction($transaction);
        self::assertCount(2, $splits);

        // La somme des lignes doit etre strictement egale au montant de la transaction (regle deja
        // imposee par BankTransactionSplitManager::replace(), on la reverifie ici bout en bout).
        self::assertSame(-5.0, array_sum(array_map(static fn ($s) => $s->getAmount(), $splits)));

        $byCategory = [];
        foreach ($splits as $split) {
            $byCategory[$split->getCategory()->getPublicId()] = $split->getAmount();
        }
        self::assertSame(-2.0, $byCategory[$foodCategory->getPublicId()] ?? null);
        self::assertSame(-3.0, $byCategory[$hygieneParent->getPublicId()] ?? null);
    }

    /**
     * Meme verification qu'au-dessus mais avec 3 categories meres distinctes (comme sur un vrai ticket de
     * supermarche melangeant alimentaire, hygiene et animalerie), pour s'assurer que la ventilation ne
     * suppose pas implicitement un maximum de 2 groupes.
     */
    public function testConfirmingLinesAcrossThreeParentCategoriesSplitsTheBankTransactionCorrectly(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('three-category');
        $hygieneParent = (new BankCategory())->setUser($user)->setName('Hygiene')->setType(BankCategory::TYPE_EXPENSE);
        $petParent = (new BankCategory())->setUser($user)->setName('Animaux')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($hygieneParent);
        $this->entityManager->persist($petParent);
        $foodCourseCategory = $this->courseCategory($user, $foodCategory, 'Epicerie salee');
        $hygieneCourseCategory = $this->courseCategory($user, $hygieneParent, 'Hygiene & Beaute');
        $petCourseCategory = $this->courseCategory($user, $petParent, 'Animalerie');
        $store = $this->store($user, 'Super U Gundershoffen');
        $bread = $this->product($user, 'Pain de mie', $foodCourseCategory);
        $soap = $this->product($user, 'Savon', $hygieneCourseCategory);
        $catFood = $this->product($user, 'Croquettes chat', $petCourseCategory);
        $receipt = $this->pendingReceipt($user, [
            ['label' => 'Pain de mie', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 2.00, 'product' => $bread, 'category' => $foodCourseCategory],
            ['label' => 'Savon', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 3.00, 'product' => $soap, 'category' => $hygieneCourseCategory],
            ['label' => 'Croquettes chat', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 8.90, 'product' => $catFood, 'category' => $petCourseCategory],
        ]);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $this->paid([
            '_token' => $token,
            'account' => $account->getPublicId(),
            'purchaseDate' => '2026-08-01',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'lines' => [
                0 => ['rawLabel' => 'Pain de mie', 'product' => $bread->getPublicId(), 'newProductName' => '', 'category' => $foodCourseCategory->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '2.00'],
                1 => ['rawLabel' => 'Savon', 'product' => $soap->getPublicId(), 'newProductName' => '', 'category' => $hygieneCourseCategory->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '3.00'],
                2 => ['rawLabel' => 'Croquettes chat', 'product' => $catFood->getPublicId(), 'newProductName' => '', 'category' => $petCourseCategory->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '8.90'],
            ],
        ]));

        self::assertResponseRedirects();

        /** @var CourseReceiptRepository $receipts */
        $receipts = static::getContainer()->get(CourseReceiptRepository::class);
        $confirmed = $receipts->findOneForUserByPublicId($user, $receipt->getPublicId());
        $transaction = $this->transactionOf($confirmed);
        self::assertNotNull($transaction);
        self::assertSame(-13.90, $transaction->getAmount());

        /** @var BankTransactionSplitRepository $splitRepository */
        $splitRepository = static::getContainer()->get(BankTransactionSplitRepository::class);
        $splits = $splitRepository->findForTransaction($transaction);
        self::assertCount(3, $splits);
        self::assertEqualsWithDelta(-13.90, array_sum(array_map(static fn ($s) => $s->getAmount(), $splits)), 0.001);

        $byCategory = [];
        foreach ($splits as $split) {
            $byCategory[$split->getCategory()->getPublicId()] = $split->getAmount();
        }
        self::assertSame(-2.0, $byCategory[$foodCategory->getPublicId()] ?? null);
        self::assertSame(-3.0, $byCategory[$hygieneParent->getPublicId()] ?? null);
        self::assertSame(-8.9, $byCategory[$petParent->getPublicId()] ?? null);
    }

    /**
     * Sur un ticket DEJA confirme, on peut corriger le produit associe a une ligne (le libelle du ticket
     * a ete associe au mauvais produit). L'alias magasin+libelle -> produit doit etre mis a jour, mais la
     * App\Entity\BankTransaction et sa ventilation deja creees ne doivent surtout pas etre modifiees
     * (memes montants, meme categorie) puisque seul le rattachement produit change.
     */
    public function testReassigningAProductOnAConfirmedLineUpdatesTheAliasWithoutTouchingTheBankTransaction(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('reassign-product');
        $courseCategory = $this->courseCategory($user, $foodCategory, 'Epicerie salee');
        $store = $this->store($user, 'Carrefour Melun');
        $wrongProduct = $this->product($user, 'Gateau chocolat', $courseCategory);
        $correctProduct = $this->product($user, 'Gelatine Vahine', $courseCategory);
        $receipt = $this->pendingReceipt($user, [
            ['label' => 'Gelatine Vahine ST 9 feuilles', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 1.36, 'product' => $wrongProduct, 'category' => $courseCategory],
        ]);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $this->paid([
            '_token' => $token,
            'account' => $account->getPublicId(),
            'purchaseDate' => '2026-08-01',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'lines' => [
                0 => ['rawLabel' => 'Gelatine Vahine ST 9 feuilles', 'product' => $wrongProduct->getPublicId(), 'newProductName' => '', 'category' => $courseCategory->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '1.36'],
            ],
        ]));
        self::assertResponseRedirects();

        /** @var CourseReceiptRepository $receipts */
        $receipts = static::getContainer()->get(CourseReceiptRepository::class);
        $confirmed = $receipts->findOneForUserByPublicId($user, $receipt->getPublicId());
        self::assertTrue($confirmed->isConfirmed());
        $transactionBefore = $this->transactionOf($confirmed);
        self::assertNotNull($transactionBefore);
        $originalAmount = $transactionBefore->getAmount();
        $originalCategoryId = $transactionBefore->getCategory()?->getPublicId();

        $line = $confirmed->getLines()->first();
        self::assertNotFalse($line);
        $reassignCrawler = $this->client->request('GET', '/courses/receipts/' . $confirmed->getPublicId());
        self::assertResponseIsSuccessful();
        $reassignToken = (string) $reassignCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', '/courses/receipts/' . $confirmed->getPublicId() . '/lines/' . $line->getPublicId() . '/product'))->attr('value');

        $this->client->request('POST', '/courses/receipts/' . $confirmed->getPublicId() . '/lines/' . $line->getPublicId() . '/product', [
            '_token' => $reassignToken,
            'product' => $correctProduct->getPublicId(),
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $reloaded = $receipts->findOneForUserByPublicId($user, $receipt->getPublicId());
        $reloadedLine = $reloaded->getLines()->first();
        self::assertSame($correctProduct->getPublicId(), $reloadedLine->getProduct()->getPublicId());

        // La transaction Bank et sa categorie/montant restent strictement inchanges.
        $transactionAfter = $this->transactionOf($reloaded);
        self::assertSame($originalAmount, $transactionAfter->getAmount());
        self::assertSame($originalCategoryId, $transactionAfter->getCategory()?->getPublicId());

        /** @var CourseProductAliasRepository $aliasRepository */
        $aliasRepository = static::getContainer()->get(CourseProductAliasRepository::class);
        $alias = $aliasRepository->findOneForUserStoreAndLabel($user, $store, CourseStoreAlias::normalize('Gelatine Vahine ST 9 feuilles'));
        self::assertNotNull($alias);
        self::assertSame($correctProduct->getPublicId(), $alias->getProduct()->getPublicId());
    }

    public function testTheReviewScreenComparesTheTicketTotalToItsLinesAndFlagsAPossibleDuplicate(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('review-totals');
        $category = $this->courseCategory($user, $foodCategory, 'Cremerie');
        $store = $this->store($user, 'Super U Exempleville');
        $milk = $this->product($user, 'Lait', $category);
        $line = ['label' => 'LAIT DEMI ECREME', 'quantity' => 3, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => 0.98, 'total' => 2.94, 'product' => $milk, 'category' => $category];

        // Ticket avec une remise: 2,94 de lignes pour 2,44 a payer.
        $receipt = $this->pendingReceipt($user, [$line]);
        $receipt->setDetectedTotal(2.44)->setTotalAmount(2.44);
        // Un ticket du meme jour et du meme montant est deja confirme.
        $other = $this->pendingReceipt($user, [$line]);
        $other->setStore($store)->setTotalAmount(2.44)->markConfirmed();
        // Un ticket lu sans total, un autre jour.
        $plain = $this->pendingReceipt($user, [$line]);
        $plain->setPurchaseDate(new \DateTime('2026-08-02'));
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        self::assertResponseIsSuccessful();
        self::assertSame('2.44', $crawler->filter('#review-total')->attr('value'));
        self::assertStringContainsString('Lu sur le ticket : 2,44 €', $crawler->filter('dl dd')->first()->text());
        self::assertStringContainsString('Doublon possible', $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('a[href$="/courses/receipts/' . $other->getPublicId() . '"]'));
        // Quantite et prix a l'unite lisibles sur le ticket confirme.
        $shown = $this->client->request('GET', '/courses/receipts/' . $other->getPublicId());
        self::assertStringContainsString('0,98 € / pièce', $shown->filter('tbody tr')->text());

        // Ticket lu sans total: la comparaison ne s'affiche pas comme un ecart, et pas d'alerte de doublon.
        $crawler = $this->client->request('GET', '/courses/receipts/' . $plain->getPublicId() . '/review');
        self::assertSame('', $crawler->filter('#review-total')->attr('value'));
        self::assertStringContainsString('Non lu sur le ticket', $crawler->filter('dl dd')->first()->text());
        self::assertStringNotContainsString('Doublon possible', $crawler->filter('main')->text());
    }

    public function testConfirmingReusesProductsAndStoresOfTheSameNameAndRefusesAMissingDate(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('review-reuse');
        $category = $this->courseCategory($user, $foodCategory, 'Cremerie');
        $this->store($user, 'Super U Exempleville');
        $milk = $this->product($user, 'Lait demi-écrémé', $category);
        $receipt = $this->pendingReceipt($user, [
            ['label' => 'LAIT', 'quantity' => 1, 'unit' => CourseProduct::UNIT_PIECE, 'unitPrice' => null, 'total' => 0.98, 'product' => $milk, 'category' => $category],
        ]);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        $payload = [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'account' => $account->getPublicId(),
            'purchaseDate' => '',
            'store' => '',
            // Ni la casse, ni les accents, ni la ponctuation ne font un nouveau magasin ou un nouveau produit (decision du 04/12/2026).
            'newStoreName' => 'SUPER-U  exempleville',
            'lines' => [
                ['rawLabel' => 'LAIT UHT', 'product' => '', 'newProductName' => 'LAIT DEMI ECREME', 'category' => $category->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '0.98'],
                ['rawLabel' => 'BEURRE DOUX', 'product' => '', 'newProductName' => 'Beurre doux', 'category' => $category->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '2.45'],
                ['rawLabel' => 'BEURRE DOUX 250G', 'product' => '', 'newProductName' => 'beurre-doux.', 'category' => $category->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '2.45'],
            ],
        ];

        // Sans date d'achat: refus, rien n'est ecrit, la saisie est conservee.
        $crawler = $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $this->paid($payload));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Indiquez la date d', (string) $crawler->filter('#flash-messages')->attr('data-flashes'));
        self::assertSame('Beurre doux', $crawler->filter('input[name="lines[1][newProductName]"]')->attr('value'));
        self::assertCount(0, static::getContainer()->get(BankTransactionRepository::class)->findRecentForUser($user, 10));

        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $this->paid(['purchaseDate' => '2026-08-03'] + $payload));
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $names = array_map(fn (CourseProduct $product): string => $this->encryption->decrypt($product->getEncryptedName()), $this->entityManager->getRepository(CourseProduct::class)->findAll());
        sort($names);
        // « LAIT DEMI ECREME » a repris le produit existant; « Beurre doux » n'a ete cree qu'une fois.
        self::assertSame(['Beurre doux', 'Lait demi-écrémé'], $names);
        self::assertCount(1, $this->entityManager->getRepository(CourseStore::class)->findAll());
    }

    public function testASpreadsheetIsReadFromItsHeadersAndAnEmptyReadingSaysSo(): void
    {
        [$user] = $this->baseFixture('upload-sheet');
        $this->client->loginUser($user);
        $directory = sys_get_temp_dir() . '/course-test-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . '/drive.csv', "Produit;Quantite;Prix unitaire;Total\nLait demi ecreme 1L;3;0,98;2,94\nBananes vrac;0,845;1,99;1,68\n");
        file_put_contents($directory . '/vide.txt', "Bonjour\nMerci de votre visite\n");

        $crawler = $this->client->request('GET', '/courses/upload');
        $form = $crawler->filter('main form')->form();
        $this->fileField($form)->upload($directory . '/drive.csv');
        $this->client->submit($form);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSame(['Lait demi ecreme 1L', 'Bananes vrac'], $crawler->filter('[data-review-row] input[name$="[rawLabel]"]')->each(static fn ($input): string => (string) $input->attr('value')));
        self::assertSame(['3', '0.845'], $crawler->filter('[data-review-row] input[name$="[quantity]"]')->each(static fn ($input): string => (string) $input->attr('value')));

        // Le meme fichier envoye une seconde fois: rien n'est enregistre, l'ecran renvoie au premier ticket.
        $countReceipts = fn (): int => (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM course_receipt');
        self::assertSame(1, $countReceipts());
        $firstId = explode('/', $this->client->getRequest()->getPathInfo())[3];
        $crawler = $this->client->request('GET', '/courses/upload');
        $form = $crawler->filter('main form')->form();
        $this->fileField($form)->upload($directory . '/drive.csv');
        $crawler = $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-duplicate-upload]'));
        self::assertStringContainsString('Ce fichier a déjà été envoyé le', $crawler->filter('[data-duplicate-upload]')->text());
        self::assertCount(1, $crawler->filter('[data-duplicate-upload] a[href="/courses/receipts/' . $firstId . '"]'));
        self::assertSame(1, $countReceipts(), 'Aucun second ticket sans que l\'utilisateur le demande.');

        // « Envoyer quand meme »: le fichier garde en attente est repris sans etre choisi a nouveau.
        $this->client->submit($crawler->filter('[data-duplicate-upload] form')->form());
        self::assertResponseRedirects();
        self::assertSame(2, $countReceipts());
        // Le jeton ne sert qu'une fois.
        $this->client->submit($crawler->filter('[data-duplicate-upload] form')->form());
        self::assertResponseRedirects('/courses/upload');
        self::assertSame(2, $countReceipts());

        $crawler = $this->client->request('GET', '/courses/upload');
        $form = $crawler->filter('main form')->form();
        $this->fileField($form)->upload($directory . '/vide.txt');
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);
        self::assertArrayNotHasKey('success', $flashes);
        self::assertStringContainsString('aucune ligne de produit', $flashes['warning'][0]);
        self::assertStringContainsString('Aucune ligne de produit', $crawler->filter('main')->text());

        array_map('unlink', glob($directory . '/*') ?: []);
        rmdir($directory);
    }

    /**
     * Remise sur une ligne, consigne et remise sur tout le ticket: la Banque recoit le montant
     * reellement paye, et un ticket dont les lignes ne tombent pas juste avec le total est refuse.
     */
    public function testDiscountsDepositAndAdjustmentGiveTheAmountReallyPaid(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('discounts');
        $drinksParent = (new BankCategory())->setUser($user)->setName('Boissons')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($drinksParent);
        $food = $this->courseCategory($user, $foodCategory, 'Epicerie');
        $drinks = $this->courseCategory($user, $drinksParent, 'Boissons');
        $store = $this->store($user, 'Kaufland Exempelstadt');
        $chicken = $this->product($user, 'Sauté de poulet', $food);
        $soda = $this->product($user, 'Limonade', $drinks);
        $receipt = $this->pendingReceipt($user, []);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        $lines = [
            ['kind' => 'product', 'rawLabel' => 'Sauté de poulet', 'product' => $chicken->getPublicId(), 'category' => $food->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '5.65', 'lineTotal' => '5.65', 'discount' => '1.16'],
            ['kind' => 'product', 'rawLabel' => 'Limonade', 'product' => $soda->getPublicId(), 'category' => $drinks->getPublicId(), 'quantity' => '2', 'unit' => 'piece', 'unitPrice' => '1.39', 'lineTotal' => '2.78'],
            ['kind' => 'deposit', 'rawLabel' => 'Pfandartikel', 'category' => $drinks->getPublicId(), 'quantity' => '2', 'lineTotal' => '0.50'],
            ['kind' => 'adjustment', 'rawLabel' => 'K Card Rabatt', 'category' => '', 'lineTotal' => '-0.77'],
        ];
        $payload = [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'purchaseDate' => '2026-08-04',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'lines' => $lines,
            'payments' => [['kind' => 'card', 'amount' => '7.00', 'account' => $account->getPublicId(), 'operation' => 'new']],
        ];

        // 5,65 - 1,16 + 2,78 + 0,50 - 0,77 = 7,00. Avec un total a payer de 7,50, le ticket est refuse.
        $crawler = $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', ['totalToPay' => '7.50'] + $payload);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('n\'est pas égale au total à payer', $this->flashes($crawler));
        self::assertCount(0, static::getContainer()->get(BankTransactionRepository::class)->findRecentForUser($user, 10));

        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', ['totalToPay' => '7.00'] + $payload);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $confirmed = static::getContainer()->get(CourseReceiptRepository::class)->findOneForUserByPublicId($user, $receipt->getPublicId());
        self::assertSame(7.0, $confirmed->getTotalAmount());
        $transaction = $this->transactionOf($confirmed);
        self::assertSame(-7.0, $transaction->getAmount());
        // Epicerie 4,49 et Boissons 3,28 avant l'ajustement de -0,77, reparti au prorata: 4,04 et 2,96.
        $byCategory = [];
        foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($transaction) as $split) {
            $byCategory[$split->getCategory()->getName()] = $split->getAmount();
        }
        self::assertSame(['Alimentation' => -4.05, 'Boissons' => -2.95], $byCategory);

        // Le prix normal reste celui du produit, la remise est gardee a part.
        $first = $confirmed->getLines()->first();
        self::assertSame(5.65, $first->getUnitPrice());
        self::assertSame(1.16, $first->getDiscountAmount());
        self::assertSame(4.49, $first->getPaidAmount());
    }

    /**
     * Paiement en deux parties: le bon d'achat reste hors Banque, la carte est rattachee a l'operation
     * deja presente (verifiee), qui garde montant, date et libelle. Archiver le ticket lui rend sa categorie.
     */
    public function testAVoucherStaysOutsideTheBankAndTheCardPartIsAttachedToTheExistingOperation(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('attach');
        $misc = (new BankCategory())->setUser($user)->setName('Divers')->setType(BankCategory::TYPE_EXPENSE);
        $hygieneParent = (new BankCategory())->setUser($user)->setName('Hygiene')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($misc);
        $this->entityManager->persist($hygieneParent);
        $food = $this->courseCategory($user, $foodCategory, 'Epicerie');
        $hygiene = $this->courseCategory($user, $hygieneParent, 'Hygiene');
        $store = $this->store($user, 'Auchan Exempleville');
        $cheese = $this->product($user, 'Mimolette', $food);
        $soap = $this->product($user, 'Savon', $hygiene);
        $existing = $this->bankOperation($user, $account, $misc, -52.65, '2026-09-07', 'CB AUCHAN 0509')->markVerified();
        $otherAmount = $this->bankOperation($user, $account, $misc, -52.66, '2026-09-06', 'CB AUTRE');
        $tooFar = $this->bankOperation($user, $account, $misc, -52.65, '2026-06-01', 'CB ANCIEN');
        $receipt = $this->pendingReceipt($user, []);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        // L'ecran propose l'operation du meme montant proche de la date, pas les autres.
        $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/bank-candidates', ['account' => $account->getPublicId(), 'amount' => '52.65', 'date' => '2026-09-05']);
        $candidates = json_decode((string) $this->client->getResponse()->getContent(), true)['candidates'];
        self::assertSame([$existing->getPublicId(), $tooFar->getPublicId()], array_column($candidates, 'id'));
        self::assertSame([true, false], array_column($candidates, 'proposed'));
        self::assertTrue($candidates[0]['verified']);
        self::assertSame('CB AUCHAN 0509', $candidates[0]['label']);

        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        $payload = [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'purchaseDate' => '2026-09-05',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'totalToPay' => '57.65',
            'lines' => [
                ['kind' => 'product', 'rawLabel' => 'MIMOLETTE EXTRA VI..', 'product' => $cheese->getPublicId(), 'category' => $food->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '46.12'],
                ['kind' => 'product', 'rawLabel' => 'SAVON', 'product' => $soap->getPublicId(), 'category' => $hygiene->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '11.53'],
            ],
            'payments' => [
                ['kind' => 'voucher', 'amount' => '5.00', 'account' => 'outside', 'operation' => ''],
                ['kind' => 'card', 'amount' => '52.65', 'account' => $account->getPublicId(), 'operation' => ''],
            ],
        ];

        // Sans choix entre rattacher et creer: refus.
        $crawler = $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $payload);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('choisissez l\'opération de la Banque à rattacher', $this->flashes($crawler));

        // Une operation d'un autre montant ne peut pas porter ce paiement.
        $payload['payments'][1]['operation'] = $otherAmount->getPublicId();
        $crawler = $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $payload);
        self::assertStringContainsString('Les deux montants doivent être égaux', $this->flashes($crawler));

        $payload['payments'][1]['operation'] = $existing->getPublicId();
        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/review', $payload);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $transactions = static::getContainer()->get(BankTransactionRepository::class);
        // Aucune operation creee: toujours les trois du depart.
        self::assertCount(3, $transactions->findRecentForUser($user, 10));
        $attached = $transactions->findOneForUserByPublicId($user, $existing->getPublicId());
        self::assertSame(-52.65, $attached->getAmount());
        self::assertSame('2026-09-07', $attached->getDate()->format('Y-m-d'));
        self::assertSame('CB AUCHAN 0509', $this->encryption->decrypt($attached->getEncryptedLabel()));
        self::assertTrue($attached->isVerified());
        $splits = [];
        foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($attached) as $split) {
            $splits[$split->getCategory()->getName()] = $split->getAmount();
        }
        // 52,65 reparti au prorata de 46,12 et 11,53 (80 % et 20 %).
        self::assertSame(['Alimentation' => -42.12, 'Hygiene' => -10.53], $splits);

        $confirmed = static::getContainer()->get(CourseReceiptRepository::class)->findOneForUserByPublicId($user, $receipt->getPublicId());
        self::assertSame(57.65, $confirmed->getTotalAmount());
        self::assertSame(52.65, $confirmed->getBankedAmount());
        self::assertCount(2, $confirmed->getPayments());

        // Depuis la Banque, l'operation montre son ticket; elle n'est plus proposee a un autre ticket.
        $page = $this->client->request('GET', '/bank/transactions/' . $existing->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('a[href="/courses/receipts/' . $receipt->getPublicId() . '"]'));

        // Archiver le ticket: l'operation reste, retrouve sa categorie d'avant et perd sa ventilation.
        $shown = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
        $this->client->request('POST', '/courses/receipts/' . $receipt->getPublicId() . '/archive', ['_token' => (string) $shown->filter('form[action$="/archive"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects();
        $this->entityManager->clear();
        $restored = $transactions->findOneForUserByPublicId($user, $existing->getPublicId());
        self::assertNotNull($restored);
        self::assertSame('Divers', $restored->getCategory()?->getName());
        self::assertCount(0, static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($restored));
    }

    /**
     * Un ticket confirme se corrige: l'operation creee par le ticket suit le nouveau montant; archive,
     * le ticket archive son operation dans la Banque. Un ticket se saisit aussi sans fichier.
     */
    public function testAConfirmedReceiptCanBeCorrectedAndAManualReceiptNeedsNoFile(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('correct');
        $food = $this->courseCategory($user, $foodCategory, 'Epicerie');
        $store = $this->store($user, 'Lidl Exempleville');
        $bread = $this->product($user, 'Pain', $food);
        $this->client->loginUser($user);

        // Saisie a la main: un ticket vide est cree et ouvre l'ecran de relecture.
        $list = $this->client->request('GET', '/courses/receipts');
        $this->client->request('POST', '/courses/receipts/new', ['_token' => (string) $list->filter('form[action="/courses/receipts/new"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $reviewUrl = $this->client->getRequest()->getPathInfo();
        $publicId = explode('/', $reviewUrl)[3];
        $line = ['kind' => 'product', 'rawLabel' => 'Pain', 'product' => $bread->getPublicId(), 'category' => $food->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '1.20'];
        $payload = [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'purchaseDate' => '2026-08-10',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'totalToPay' => '1.20',
            'lines' => [$line],
            'payments' => [['kind' => 'card', 'amount' => '1.20', 'account' => $account->getPublicId(), 'operation' => 'new']],
        ];
        $this->client->request('POST', $reviewUrl, $payload);
        self::assertResponseRedirects('/courses/receipts/' . $publicId);

        // Chaque requete redemarre le noyau: les depots sont repris du conteneur courant a chaque lecture.
        $transactions = static fn (): BankTransactionRepository => static::getContainer()->get(BankTransactionRepository::class);
        $receipts = static fn (): CourseReceiptRepository => static::getContainer()->get(CourseReceiptRepository::class);
        $created = $this->transactionOf($receipts()->findOneForUserByPublicId($user, $publicId));
        self::assertSame(-1.2, $created->getAmount());

        // Correction: le montant passe a 1,35 en gardant l'operation actuelle.
        $crawler = $this->client->request('GET', '/courses/receipts/' . $publicId . '/edit');
        self::assertResponseIsSuccessful();
        self::assertSame($created->getPublicId(), $crawler->filter('[data-payment-row]')->attr('data-selected-operation'));

        // L'ecran demande les operations pour le nouveau montant: l'operation actuelle du ticket reste
        // proposee, avec son ecart, au lieu de disparaitre de la liste (elle n'a plus « le bon montant »).
        $this->client->request('GET', '/courses/receipts/' . $publicId . '/bank-candidates', ['amount' => '1.35', 'date' => '2026-08-10', 'current' => $created->getPublicId()]);
        self::assertResponseIsSuccessful();
        $offered = json_decode((string) $this->client->getResponse()->getContent(), true)['candidates'];
        self::assertCount(1, $offered);
        self::assertSame($created->getPublicId(), $offered[0]['id']);
        self::assertTrue($offered[0]['current']);
        self::assertSame('−0,15', $offered[0]['difference']);
        self::assertTrue($offered[0]['editable'], 'Creee par le ticket et non figee: elle prendra le nouveau montant.');
        // Au meme montant, aucun ecart n'est annonce.
        $this->client->request('GET', '/courses/receipts/' . $publicId . '/bank-candidates', ['amount' => '1.20', 'date' => '2026-08-10', 'current' => $created->getPublicId()]);
        $same = json_decode((string) $this->client->getResponse()->getContent(), true)['candidates'];
        self::assertCount(1, $same);
        self::assertNull($same[0]['difference']);
        $payload['_token'] = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $payload['totalToPay'] = '1.35';
        $payload['lines'][0]['lineTotal'] = '1.35';
        $payload['payments'][0] = ['kind' => 'card', 'amount' => '1.35', 'account' => $account->getPublicId(), 'operation' => $created->getPublicId()];
        $this->client->request('POST', '/courses/receipts/' . $publicId . '/edit', $payload);
        self::assertResponseRedirects();
                self::assertCount(1, $transactions()->findRecentForUser($user, 10));
        $updated = $transactions()->findOneForUserByPublicId($user, $created->getPublicId());
        self::assertSame(-1.35, $updated->getAmount());
        self::assertSame(1.35, $receipts()->findOneForUserByPublicId($user, $publicId)->getTotalAmount());

        // Archivage: l'operation creee par le ticket est archivee dans la Banque, pas supprimee. Elle ne
        // compte plus (absente des operations courantes) mais existe toujours.
        $shown = $this->client->request('GET', '/courses/receipts/' . $publicId);
        self::assertStringContainsString('est archivée', (string) $shown->filter('form[action$="/archive"]')->attr('data-confirm-text-value'));
        $this->client->request('POST', '/courses/receipts/' . $publicId . '/archive', ['_token' => (string) $shown->filter('form[action$="/archive"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects();
        self::assertCount(0, $transactions()->findRecentForUser($user, 10));
        $archivedOperation = $transactions()->findOneBy(['publicId' => $created->getPublicId()]);
        self::assertNotNull($archivedOperation, 'L\'operation existe toujours dans la Banque.');
        self::assertTrue($archivedOperation->isArchived());
        self::assertSame(-1.35, $archivedOperation->getAmount());
        $archivedReceipt = $receipts()->findOneForUserByPublicId($user, $publicId);
        self::assertTrue($archivedReceipt->isArchived());
        self::assertNull($archivedReceipt->getPayments()->first()->getBankTransaction(), 'Le ticket archive ne porte plus l\'operation.');
    }

    /**
     * app:courses:remap-categories rattache une categorie de Courses a sa categorie de la Banque: les
     * operations des tickets deja confirmes doivent suivre, sinon tout le passe reste dans l'ancienne.
     * Depuis le 04/12/2026, elle ne touche qu'une famille sans categorie de la Banque ou dont la categorie
     * est archivee: un rattachement en service, meme different du defaut, est celui de l'utilisateur.
     */
    public function testRemappingCourseCategoriesRedoesTheDistributionOfConfirmedReceipts(): void
    {
        [$user, $account, $foodCategory] = $this->baseFixture('remap');
        // « Animalerie » pointe vers une categorie de la Banque choisie a la main.
        $beasts = (new BankCategory())->setUser($user)->setName('Bêtes')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($beasts);
        $this->entityManager->flush();
        $pets = $this->courseCategory($user, $beasts, 'Animalerie');
        $store = $this->store($user, 'Lidl Exempleville');
        $kibble = $this->product($user, 'Croquettes', $pets);
        $this->client->loginUser($user);

        $list = $this->client->request('GET', '/courses/receipts');
        $this->client->request('POST', '/courses/receipts/new', ['_token' => (string) $list->filter('form[action="/courses/receipts/new"] input[name="_token"]')->attr('value')]);
        $crawler = $this->client->followRedirect();
        $reviewUrl = $this->client->getRequest()->getPathInfo();
        $publicId = explode('/', $reviewUrl)[3];
        $this->client->request('POST', $reviewUrl, [
            '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'purchaseDate' => '2026-08-10',
            'store' => $store->getPublicId(),
            'newStoreName' => '',
            'totalToPay' => '12.00',
            'lines' => [['kind' => 'product', 'rawLabel' => 'Croquettes', 'product' => $kibble->getPublicId(), 'category' => $pets->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '12.00']],
            'payments' => [['kind' => 'card', 'amount' => '12.00', 'account' => $account->getPublicId(), 'operation' => 'new']],
        ]);
        self::assertResponseRedirects('/courses/receipts/' . $publicId);
        $operation = fn (): BankTransaction => $this->transactionOf(static::getContainer()->get(CourseReceiptRepository::class)->findOneForUserByPublicId($user, $publicId));
        self::assertSame('Bêtes', $operation()->getCategory()?->getName());

        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application($this->client->getKernel()))->find('app:courses:remap-categories'));
        // Tant que « Bêtes » est en service, le rattachement choisi a la main est garde.
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Aucun rattachement à changer', $tester->getDisplay());
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('Bêtes', $operation()->getCategory()?->getName());

        // « Bêtes » est archivee dans la Banque: la famille n'a plus de categorie en service, elle reprend celle par defaut.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->getRepository(BankCategory::class)->find($beasts->getId())->archive();
        $manager->flush();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Animalerie : « Bêtes » -> « Animaux »', $tester->getDisplay());
        self::assertStringContainsString('1 ticket(s) confirmé(s)', $tester->getDisplay());
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('Animaux', $operation()->getCategory()?->getName(), 'L\'operation deja ecrite suit le nouveau rattachement.');

        // Une seconde passe ne change plus rien.
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Aucun rattachement à changer', $tester->getDisplay());
    }

    /** @return array{User, BankAccount, BankCategory} */
    private function baseFixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryptionOrPlaceholder('Compte courant'))->setType(BankAccount::TYPE_CURRENT);
        $foodCategory = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($user);
        $this->entityManager->persist($account);
        $this->entityManager->persist($foodCategory);
        $this->entityManager->flush();

        return [$user, $account, $foodCategory];
    }

    private function courseCategory(User $user, BankCategory $parent, string $name): CourseCategory
    {
        $category = (new CourseCategory())->setUser($user)->setName($name)->setParentCategory($parent)->setColor('#ea580c')->setIcon('tag');
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function store(User $user, string $name): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '');
        $this->entityManager->persist($store);
        $this->entityManager->flush();

        return $store;
    }

    private function product(User $user, string $name, CourseCategory $category): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->entityManager->persist($product);
        $this->entityManager->flush();

        return $product;
    }

    /** @param array<int,array{label:string,quantity:float|int,unit:string,unitPrice:?float,total:float,product:CourseProduct,category:CourseCategory}> $lines */
    private function pendingReceipt(User $user, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())
            ->setUser($user)
            ->setSourceFormat(CourseReceipt::SOURCE_PHOTO)
            ->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-08-01'))
            ->setTotalAmount(array_sum(array_column($lines, 'total')));

        foreach ($lines as $data) {
            $line = (new CourseReceiptLine())
                ->setUser($user)
                ->setEncryptedRawLabel($this->encryption->encrypt($data['label']) ?? '')
                ->setProduct($data['product'])
                ->setCategory($data['category'])
                ->setQuantity($data['quantity'])
                ->setUnit($data['unit'])
                ->setUnitPrice($data['unitPrice'])
                ->setLineTotal($data['total'])
                ->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
            $receipt->addLine($line);
        }

        $this->entityManager->persist($receipt);
        $this->entityManager->flush();

        return $receipt;
    }

    /**
     * Complete une saisie de relecture a l'ancienne (un compte) par le total a payer et un paiement
     * par carte du montant des lignes, sur une nouvelle operation.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function paid(array $payload): array
    {
        $account = (string) ($payload['account'] ?? '');
        unset($payload['account']);
        $total = 0.0;
        foreach ($payload['lines'] ?? [] as $line) {
            $total += (float) ($line['lineTotal'] ?? 0) - (float) ($line['discount'] ?? 0);
        }
        $amount = number_format($total, 2, '.', '');

        return $payload + ['totalToPay' => $amount, 'payments' => [['kind' => 'card', 'amount' => $amount, 'account' => $account, 'operation' => 'new']]];
    }

    /** Messages affiches apres une action, tous niveaux confondus. */
    private function flashes(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }

    private function transactionOf(?CourseReceipt $receipt): ?BankTransaction
    {
        self::assertNotNull($receipt);
        foreach ($receipt->getPayments() as $payment) {
            if ($payment->getBankTransaction() !== null) {
                return $payment->getBankTransaction();
            }
        }

        return null;
    }

    private function bankOperation(User $user, BankAccount $account, BankCategory $category, float $amount, string $date, string $label): BankTransaction
    {
        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setAccount($account)
            ->setCategory($category)
            ->setDate(new \DateTime($date))
            ->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
            ->setSignedAmount(abs($amount), BankTransaction::TYPE_EXPENSE)
            ->setStatus(BankTransaction::STATUS_REAL)
            ->setSource(BankTransaction::SOURCE_IMPORT);
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        return $transaction;
    }

    private function fileField(\Symfony\Component\DomCrawler\Form $form): \Symfony\Component\DomCrawler\Field\FileFormField
    {
        $field = $form->get('course_receipt_upload[file]');
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\FileFormField::class, $field);

        return $field;
    }

    private function encryptionOrPlaceholder(string $value): string
    {
        return $this->encryption->encrypt($value) ?? '';
    }
}
