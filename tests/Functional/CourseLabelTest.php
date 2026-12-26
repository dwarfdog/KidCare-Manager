<?php

namespace App\Tests\Functional;

use App\Entity\CourseAiUsage;
use App\Entity\CourseLabelReading;
use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseLabelAiReader;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\Label\CourseLabelPhotoStore;
use App\Service\UserAccountManager;
use App\Tests\Support\CatalogueFixture;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Process;

/**
 * « Photographier l'étiquette »: lecture en ligne, photo prise sans reseau et validee plus tard, contenu pour un prix
 * seulement ou pour la fiche, relecture par Claude (reponse fixee, aucun appel).
 *
 * Etiquettes dessinees et donnees inventees.
 */
final class CourseLabelTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token = '';
    private string $sent = '';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $metadata = $this->em()->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->em());
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        FakeReceiptAiClient::$response = null;
        FakeReceiptAiClient::$calls = [];
        try {
            $process = new Process([(string) (getenv('TESSERACT_BINARY_PATH') ?: 'tesseract'), '--list-langs']);
            $process->run();
            $languages = $process->getOutput() . $process->getErrorOutput();
        } catch (\Throwable) {
            $languages = '';
        }
        if (!str_contains($languages, 'fra') || !str_contains($languages, 'deu')) {
            self::markTestSkipped('Tesseract, avec le français et l\'allemand, n\'est pas installé ici.');
        }
    }

    protected function tearDown(): void
    {
        FakeReceiptAiClient::$response = null;
        parent::tearDown();
    }

    public function testALabelIsReadShownAndForgottenWithoutRecordingAnything(): void
    {
        $fixture = $this->account('etiquette');
        $before = $this->observations();
        $answer = $this->photo('/courses/labels/read', 'fr-barre', $fixture->articles['farine'], $fixture->stores['Lidl']->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertFileDoesNotExist($this->sent);
        self::assertSame($before, $this->observations());
        self::assertSame(0, $this->em()->getRepository(CourseLabelReading::class)->count([]));
        $reading = $answer['reading'];
        self::assertSame(['2,99', '3,99'], array_column($reading['prices'], 'value'));
        // Deux prix que rien ne nomme: aucun n'est dit etre « le » prix.
        self::assertSame(['un des prix lus sur l\'étiquette (l\'un d\'eux peut être barré)'], array_values(array_unique(array_column($reading['prices'], 'says'))));
        self::assertTrue($reading['promo']);
        self::assertSame('missing', $reading['contentState']);
        self::assertSame('250 g', $reading['content']['text']);
        self::assertStringContainsString('en français', $reading['by']);
        self::assertNull($answer['claude']);
        self::assertContains('2,99 € pour 250 g font 11,96 € / kg ; l\'étiquette indique 11,96 € / kg : cela concorde.', array_column($reading['prices'], 'check'));

        // Magasin allemand: lu en allemand, la consigne est dite et n'est pas un prix.
        $german = $this->photo('/courses/labels/read', 'de-pfand', $fixture->articles['lait'], $fixture->stores['Kaufland']->getPublicId())['reading'];
        self::assertSame(['2,94'], array_column($german['prices'], 'value'));
        self::assertSame('1,50 €', $german['deposit']);
        self::assertSame('different', $german['contentState']);
        self::assertStringContainsString('en allemand', $german['by']);
    }

    public function testWhatIsRefused(): void
    {
        $fixture = $this->account('refus');
        $article = $fixture->articles['farine'];
        $store = $fixture->stores['Lidl']->getPublicId();
        self::assertStringContainsString('Choisissez d\'abord le magasin', $this->photo('/courses/labels/read', 'fr-simple', $article, '')['error']);
        self::assertResponseStatusCodeSame(422);
        self::assertFileDoesNotExist($this->sent);

        // Un fichier qui n'est pas une photo.
        $text = tempnam(sys_get_temp_dir(), 'etiquette');
        file_put_contents((string) $text, 'pas une photo');
        $this->client->request('POST', '/courses/labels/read', ['product' => $article->getPublicId(), 'store' => $store], ['file' => new UploadedFile((string) $text, 'x.jpg', 'image/jpeg', null, true)], $this->headers());
        self::assertResponseStatusCodeSame(422);
        self::assertFileDoesNotExist((string) $text);

        // Jeton faux.
        $good = $this->token;
        $this->token = 'faux';
        $this->photo('/courses/labels/read', 'fr-simple', $article, $store);
        self::assertResponseStatusCodeSame(403);
        $this->token = $good;

        // L'article et le magasin d'un autre compte.
        $id = $article->getPublicId();
        $this->account('voisin');
        $this->photo('/courses/labels/read', 'fr-simple', $id, $store);
        self::assertResponseStatusCodeSame(404);
        self::assertFileDoesNotExist($this->sent);
        $this->client->request('POST', '/courses/products/' . $id . '/label-content', ['each' => '500', 'unit' => 'g'], [], $this->headers());
        self::assertResponseStatusCodeSame(404);
        // Refusee, avec la raison: l'appareil garde sa photo.
        self::assertStringContainsString('Cet article n\'existe plus', $this->photo('/courses/offline/label', 'fr-simple', $id, $store, ['id' => 'v-1'])['error']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testALabelTakenWithoutNetworkWaitsForTheUserThenIsDatedOfThePhoto(): void
    {
        $fixture = $this->account('horsligne');
        $article = $fixture->articles['farine'];
        $store = $fixture->stores['Lidl']->getPublicId();
        $before = $this->observations();
        $taken = new \DateTimeImmutable('-2 days 10:15');
        $extra = ['id' => 'e-1', 'at' => $taken->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'), 'account' => (string) $this->user('horsligne')->getId()];
        self::assertSame('applied', $this->photo('/courses/offline/label', 'fr-simple', $article, $store, $extra)['outcome']);
        self::assertFileDoesNotExist($this->sent);
        self::assertSame($before, $this->observations());
        // Renvoyee apres une coupure: une seule lecture.
        self::assertSame('applied', $this->photo('/courses/offline/label', 'fr-simple', $article, $store, $extra)['outcome']);
        self::assertFileDoesNotExist($this->sent);
        self::assertSame(1, $this->em()->getRepository(CourseLabelReading::class)->count([]));
        // Gardee par un autre compte: refusee.
        $this->photo('/courses/offline/label', 'fr-simple', $article, $store, ['id' => 'e-2', 'account' => '999999']);
        self::assertResponseStatusCodeSame(409);

        self::assertStringContainsString('1 prix d\'étiquette à valider', $this->plain($this->client->request('GET', '/courses')));
        $crawler = $this->client->request('GET', '/courses/labels');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-label-row]');
        self::assertCount(1, $row);
        self::assertStringContainsString($taken->format('d/m/Y à H:i'), $row->text());
        // Rien n'est prerempli: le prix lu est seulement montre a cote.
        self::assertSame('', (string) $row->filter('input[name="price"]')->attr('value'));
        self::assertSame(['1,89'], array_column(json_decode((string) $row->filter('[data-controller="course-label"]')->attr('data-course-label-reading-value'), true)['prices'], 'value'));

        $form = $row->selectButton('Enregistrer ce prix')->form();
        $this->client->submit($form, ['price' => '']);
        self::assertStringContainsString('Indiquez le prix vu en rayon', $this->html());
        $this->client->submit($form, ['price' => '1,89', 'unit' => 'piece']);
        self::assertStringContainsString('du ' . $taken->format('d/m/Y'), $this->html());
        $seen = $this->em()->getRepository(CoursePriceObservation::class)->findOneBy(['source' => CoursePriceObservation::SOURCE_SHELF]);
        self::assertNotNull($seen);
        self::assertSame([1.89, $taken->format('Y-m-d H:i')], [$seen->getUnitPrice(), $seen->getObservedOn()->format('Y-m-d') . ' ' . $seen->getRecordedAt()->format('H:i')]);
        self::assertSame(0, $this->em()->getRepository(CourseLabelReading::class)->count([]));
    }

    public function testAPendingLabelIsDismissedAndBelongsToItsAccount(): void
    {
        $fixture = $this->account('ecarte');
        $this->photo('/courses/offline/label', 'de-simple', $fixture->articles['tartiner'], $fixture->stores['Kaufland']->getPublicId(), ['id' => 'k-1']);
        $id = $this->em()->getRepository(CourseLabelReading::class)->findAll()[0]->getPublicId();
        $before = $this->observations();
        $this->account('curieux');
        self::assertCount(0, $this->client->request('GET', '/courses/labels')->filter('[data-label-row]'));
        foreach (['save', 'dismiss'] as $action) {
            $this->client->request('POST', '/courses/labels/' . $id . '/' . $action, ['_token' => $this->token, 'price' => '1']);
            self::assertResponseStatusCodeSame(404);
        }
        $this->login('ecarte');
        $this->client->request('POST', '/courses/labels/' . $id . '/dismiss', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/courses/labels/' . $id . '/dismiss', ['_token' => $this->token]);
        self::assertResponseRedirects('/courses/labels');
        self::assertSame(0, $this->em()->getRepository(CourseLabelReading::class)->count([]));
        self::assertGreaterThan(0, $before);
        self::assertSame(0, $this->em()->getRepository(CoursePriceObservation::class)->count(['source' => CoursePriceObservation::SOURCE_SHELF]));
    }

    public function testTheContentGoesToThePriceOnlyOrToTheArticle(): void
    {
        $fixture = $this->account('contenu');
        $article = $fixture->articles['mimolette'];
        $url = '/courses/products/' . $article->getPublicId();
        $price = ['_token' => $this->token, 'store' => $fixture->stores['Lidl']->getPublicId(), 'price' => '5,00', 'unit' => 'piece', 'contentCount' => '2', 'contentEach' => '250', 'contentUnit' => 'g'];
        $this->client->request('POST', $url . '/shelf-price', $price);
        self::assertResponseIsSuccessful();
        $seen = $this->em()->getRepository(CoursePriceObservation::class)->findOneBy(['source' => CoursePriceObservation::SOURCE_SHELF]);
        self::assertSame([['quantity' => 500.0, 'unit' => 'g'], 2.0], [$seen?->getContent(), $seen?->getUnitCount()]);
        self::assertSame(200.0, (float) $this->article($article)->getPackageQuantity());

        // En promotion: l'offre porte le contenu, et le releve des prix aussi.
        $this->client->request('POST', $url . '/shelf-price', ['promo' => '1'] + $price);
        self::assertResponseIsSuccessful();
        $offer = $this->em()->getRepository(CourseOffer::class)->findAll()[0];
        self::assertSame([['quantity' => 500.0, 'unit' => 'g'], 2.0], [$offer->getContent(), $offer->getUnitCount()]);
        self::assertSame(['quantity' => 500.0, 'unit' => 'g'], $this->em()->getRepository(CoursePriceObservation::class)->findOneBy(['source' => CoursePriceObservation::SOURCE_OFFER])?->getContent());
        self::assertStringContainsString('pour 2 × 250 g', $this->plain($this->client->request('GET', '/courses/offers')));

        $this->client->request('POST', $url . '/shelf-price', ['contentEach' => 'abc'] + $price);
        self::assertResponseStatusCodeSame(422);

        // « Corriger la fiche ».
        $this->client->request('POST', $url . '/label-content', ['count' => '2', 'each' => '250', 'unit' => 'g'], [], $this->headers());
        self::assertResponseIsSuccessful();
        self::assertSame([500.0, 2.0, 'g'], [(float) $this->article($article)->getPackageQuantity(), $this->article($article)->getUnitCount(), $this->article($article)->getContentUnit()]);
        $this->client->request('POST', $url . '/label-content', ['each' => '0', 'unit' => 'g'], [], $this->headers());
        self::assertResponseStatusCodeSame(422);
    }

    public function testClaudeIsAskedOnlyByTheButtonOnTheCheapestModelAndCountedApart(): void
    {
        self::assertSame('claude-haiku-5-5', CourseLabelAiReader::model());
        self::assertLessThan(0.01, CourseLabelAiReader::ceiling());
        $fixture = $this->account('claude');
        $article = $fixture->articles['farine'];
        $store = $fixture->stores['Lidl']->getPublicId();
        FakeReceiptAiClient::$response = ['prices' => [['amount' => 2.5, 'kind' => 'promotion', 'per' => 'piece'], ['amount' => 3.1, 'kind' => 'old', 'per' => 'piece'], ['amount' => 0, 'kind' => 'normal', 'per' => 'piece']], 'content' => '1 kg', 'base_price' => 2.5, 'base_unit' => 'kg', 'deposit' => 0];

        // Rien de lisible, sans budget: la raison est dite, rien ne part.
        $answer = $this->photo('/courses/labels/read', null, $article, $store);
        self::assertTrue($answer['reading']['empty']);
        self::assertFalse($answer['claude']['available']);
        $this->photo('/courses/labels/ask', null, $article, $store);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], FakeReceiptAiClient::$calls);

        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user('claude'))->setAiPlanChosen(5)->setAiPlanPaid(5);
        $this->em()->flush();
        $answer = $this->photo('/courses/labels/read', null, $article, $store);
        self::assertTrue($answer['claude']['available']);
        self::assertStringContainsString('Coût maximal de cette demande : moins de 0,01 €', $answer['claude']['text']);
        self::assertSame([], FakeReceiptAiClient::$calls);

        // La meme photo demandee deux fois en meme temps (double appui, deux onglets): une seule demande payante part.
        $blank = imagecreatetruecolor(400, 200);
        self::assertNotFalse($blank);
        imagefill($blank, 0, 0, 0xFFFFFF);
        ob_start();
        imagejpeg($blank);
        $lock = static::getContainer()->get(\App\Service\Course\CourseQueue::class)->taskLock('label_ask_' . $this->user('claude')->getId() . '_' . sha1((string) ob_get_clean()));
        self::assertTrue($lock->acquire());
        $answer = $this->photo('/courses/labels/ask', null, $article, $store);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('déjà', $answer['error']);
        self::assertSame([], FakeReceiptAiClient::$calls);
        $lock->release();

        $read = $this->photo('/courses/labels/ask', null, $article, $store);
        self::assertResponseIsSuccessful();
        self::assertFileDoesNotExist($this->sent);
        self::assertSame(['2,50', '3,10'], array_column($read['reading']['prices'], 'value'));
        self::assertSame('ancien prix, d\'après l\'étiquette', $read['reading']['prices'][1]['says']);
        self::assertSame('Lu par Claude', $read['reading']['by']);
        self::assertSame(['claude-haiku-5-5', 1], [FakeReceiptAiClient::$calls[0]['model'], FakeReceiptAiClient::$calls[0]['images']]);
        $usage = $this->em()->getRepository(CourseAiUsage::class)->findAll();
        self::assertCount(1, $usage);
        self::assertSame(CourseAiUsage::STATUS_OK, $usage[0]->getStatus());
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM course_ai_usage WHERE purpose = ?', ['label']));
        self::assertStringContainsString('étiquettes de rayon relues par Claude 1 demande', $this->plain($this->client->request('GET', '/courses/settings')));
    }

    public function testAnUnreadPhotoTakenWithoutNetworkIsKeptUntilTheUserDecides(): void
    {
        $fixture = $this->account('gardee');
        $article = $fixture->articles['farine'];
        $store = $fixture->stores['Lidl']->getPublicId();
        // Un prix lu: rien n'est garde.
        $this->photo('/courses/offline/label', 'fr-simple', $article, $store, ['id' => 'g-0']);
        self::assertNull($this->photos()->keptUntil($this->pending()[0]));
        $this->decide($this->pending()[0], 'dismiss');

        $ids = [];
        foreach (['g-1', 'g-2', 'g-3'] as $action) {
            self::assertSame('applied', $this->photo('/courses/offline/label', null, $article, $store, ['id' => $action])['outcome']);
            self::assertFileDoesNotExist($this->sent);
            $ids[] = array_values(array_diff($this->pending(), $ids))[0];
        }
        $files = glob($this->photos()->directory() . '/' . $ids[0] . '*') ?: [];
        self::assertCount(1, $files);
        self::assertStringStartsWith('v1:', (string) file_get_contents($files[0]), 'La photo est chiffree.');

        // L'ecran la montre, dit jusqu'a quand, et n'appelle pas Claude. Sans budget: la raison est dite.
        $row = $this->client->request('GET', '/courses/labels')->filter('[data-label-row="' . $ids[0] . '"]');
        self::assertStringContainsString('effacée le ' . (new \DateTimeImmutable('+30 days'))->format('d/m/Y'), $row->filter('[data-label-photo-note]')->text());
        self::assertFalse(json_decode((string) $row->filter('[data-controller="course-label"]')->attr('data-course-label-claude-value'), true)['available']);
        $this->client->request('GET', '/courses/labels/' . $ids[0] . '/photo');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('POST', '/courses/labels/' . $ids[0] . '/ask', [], [], $this->headers());
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], FakeReceiptAiClient::$calls);

        // Un autre compte ne voit ni ne demande rien.
        $this->account('indiscret');
        foreach ([['GET', 'photo'], ['POST', 'ask']] as [$method, $what]) {
            $this->client->request($method, '/courses/labels/' . $ids[0] . '/' . $what, [], [], $this->headers());
            self::assertResponseStatusCodeSame(404);
        }
        $this->login('gardee');

        // Claude: cout annonce, une seule demande; un appel en echec laisse la photo.
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user('gardee'))->setAiPlanChosen(5)->setAiPlanPaid(5);
        $this->em()->flush();
        FakeReceiptAiClient::$response = ['illisible' => \NAN];
        $row = $this->client->request('GET', '/courses/labels')->filter('[data-label-row="' . $ids[0] . '"]');
        self::assertStringContainsString('Coût maximal de cette demande', json_decode((string) $row->filter('[data-controller="course-label"]')->attr('data-course-label-claude-value'), true)['text']);
        self::assertSame([], FakeReceiptAiClient::$calls);
        $this->client->request('POST', '/courses/labels/' . $ids[0] . '/ask', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/courses/labels/' . $ids[0] . '/ask', [], [], $this->headers());
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('La photo reste gardée', (string) json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
        self::assertNotNull($this->photos()->keptUntil($ids[0]));

        FakeReceiptAiClient::$calls = [];
        FakeReceiptAiClient::$response = ['prices' => [['amount' => 2.5, 'kind' => 'normal', 'per' => 'piece']], 'content' => '1 kg', 'base_price' => 0, 'base_unit' => '', 'deposit' => 0];
        $before = $this->observations();
        // Une copie de la base, sur la meme machine, tient le verrou de la meme etiquette: la demande part quand meme.
        $foreign = static::getContainer()->get(\Symfony\Component\Lock\LockFactory::class)->createLock('course-label-ask-' . $ids[0]);
        self::assertTrue($foreign->acquire());
        try {
            $this->client->request('POST', '/courses/labels/' . $ids[0] . '/ask', [], [], $this->headers());
        } finally {
            $foreign->release();
        }
        self::assertResponseIsSuccessful();
        self::assertSame(['2,50'], array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['reading']['prices'], 'value'));
        self::assertNull($this->photos()->keptUntil($ids[0]));
        self::assertSame($before, $this->observations());
        $this->client->request('POST', '/courses/labels/' . $ids[0] . '/ask', [], [], $this->headers());
        self::assertResponseStatusCodeSame(409);
        self::assertCount(1, FakeReceiptAiClient::$calls);
        $row = $this->client->request('GET', '/courses/labels')->filter('[data-label-row="' . $ids[0] . '"]');
        self::assertCount(0, $row->filter('[data-label-photo]'));
        self::assertStringContainsString('Lu par Claude', (string) $row->filter('[data-controller="course-label"]')->attr('data-course-label-reading-value'));

        // Prix tape a la main, puis etiquette ecartee: la photo part avec la decision, pas avant.
        $this->decide($ids[1], 'save', ['price' => '']);
        self::assertNotNull($this->photos()->keptUntil($ids[1]));
        $this->decide($ids[1], 'save', ['price' => '1,95', 'unit' => 'piece']);
        self::assertNull($this->photos()->keptUntil($ids[1]));
        self::assertNotNull($this->photos()->keptUntil($ids[2]));
        $this->decide($ids[2], 'dismiss');
        self::assertNull($this->photos()->keptUntil($ids[2]));
    }

    public function testAKeptPhotoLeavesAfterThirtyDaysOrWithTheAccount(): void
    {
        $fixture = $this->account('oubli');
        $store = $fixture->stores['Lidl']->getPublicId();
        $this->photo('/courses/offline/label', null, $fixture->articles['farine'], $store, ['id' => 'o-1']);
        $id = $this->pending()[0];
        $path = $this->photos()->directory() . '/' . $id . '.bin';
        touch($path, time() - 29 * 86400);
        $this->client->request('GET', '/courses/labels');
        self::assertFileExists($path);
        touch($path, time() - 31 * 86400);
        clearstatcache();
        $row = $this->client->request('GET', '/courses/labels')->filter('[data-label-row]');
        self::assertFileDoesNotExist($path);
        // La ligne reste: le prix peut encore etre tape.
        self::assertCount(1, $row->filter('[data-label-photo-gone]'));
        self::assertCount(1, $row->filter('input[name="price"]'));

        $this->photo('/courses/offline/label', null, $fixture->articles['farine'], $store, ['id' => 'o-2']);
        $kept = array_values(array_diff($this->pending(), [$id]))[0];
        self::assertNotNull($this->photos()->keptUntil($kept));
        static::getContainer()->get(UserAccountManager::class)->deleteAccount($this->user('oubli'));
        self::assertNull($this->photos()->keptUntil($kept));
    }

    // Outils.

    private function photos(): CourseLabelPhotoStore
    {
        clearstatcache();

        return static::getContainer()->get(CourseLabelPhotoStore::class);
    }

    /** @return list<string> */
    private function pending(): array
    {
        return array_map(static fn (CourseLabelReading $reading): string => $reading->getPublicId(), $this->em()->getRepository(CourseLabelReading::class)->findBy([], ['id' => 'ASC']));
    }

    /** @param array<string, string> $fields */
    private function decide(string $id, string $action, array $fields = []): void
    {
        $this->client->request('POST', '/courses/labels/' . $id . '/' . $action, ['_token' => $this->token] + $fields);
        self::assertResponseRedirects('/courses/labels');
    }

    /**
     * Envoie une etiquette dessinee (null: une image vide).
     *
     * Le chemin du fichier envoye reste dans $sent.
     *
     * @param array<string, string> $extra
     *
     * @return array<string, mixed>
     */
    private function photo(string $url, ?string $label, CourseProduct|string $article, string $store, array $extra = []): array
    {
        $this->sent = (string) tempnam(sys_get_temp_dir(), 'etiquette');
        if ($label !== null) {
            copy(__DIR__ . '/../Fixtures/labels/' . $label . '.jpg', $this->sent);
        } else {
            $blank = imagecreatetruecolor(400, 200);
            self::assertNotFalse($blank);
            imagefill($blank, 0, 0, 0xFFFFFF);
            imagejpeg($blank, $this->sent);
        }
        $this->client->request('POST', $url, ['product' => $article instanceof CourseProduct ? $article->getPublicId() : $article, 'store' => $store] + $extra, ['file' => new UploadedFile($this->sent, 'etiquette.jpg', 'image/jpeg', null, true)], $this->headers());

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
    }

    private function account(string $username): CatalogueFixture
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $container = static::getContainer();
        $fixture = new CatalogueFixture($this->em(), $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user);
        $this->login($username);

        return $fixture;
    }

    private function login(string $username): void
    {
        $this->client->loginUser($this->user($username));
        $this->token = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
    }

    private function article(CourseProduct $article): CourseProduct
    {
        $this->em()->clear();

        return $this->em()->getRepository(CourseProduct::class)->findOneBy(['publicId' => $article->getPublicId()]) ?? throw new \LogicException('Article absent.');
    }

    private function user(string $username): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['username' => $username]) ?? throw new \LogicException('Compte absent.');
    }

    private function observations(): int
    {
        return $this->em()->getRepository(CoursePriceObservation::class)->count([]);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** La page ou mene la redirection, messages compris. */
    private function html(): string
    {
        $this->client->followRedirect();

        return html_entity_decode(stripslashes((string) $this->client->getResponse()->getContent()), ENT_QUOTES);
    }

    private function plain(Crawler $page): string
    {
        return (string) preg_replace('/[ \t\r\n]+/', ' ', $page->filter('body')->text());
    }
}
