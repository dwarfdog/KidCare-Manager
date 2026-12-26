<?php

namespace App\Tests\Functional;

use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\External\CourseChainLogoService;
use App\Service\Course\External\CourseExternalException;
use App\Service\Course\External\CourseExternalPriceService;
use App\Service\Course\Recognition\CourseLineHinter;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Ce qui part vers un service exterieur, demande par demande, quand un ticket, un article, un type ou un magasin porte
 * quelque chose de personnel: rien de cela n'y est. Tout est invente.
 */
final class CourseOutgoingTextTest extends KernelTestCase
{
    private const PERSONAL = ['Client : Jean DUPONTEL', 'Carte fidélité 2990123456789', 'jean.dupontel@example.fr', 'Adhérent DUPONTEL Jean'];
    /** Annonces d'une personne qui ont la forme d'un nom d'article. */
    private const ANNOUNCED = ['Livraison chez Jean DUPONTEL', 'Colis pour Jean DUPONTEL', 'Contact sur place : Jean DUPONTEL', 'Bonjour Dupontel'];
    private const TRACES = '/dupontel|2990123456789|example\.fr/i';

    /**
     * Classes de src qui parlent a un service exterieur sans passer par le masquage, et pourquoi. Toute autre doit
     * recevoir CourseReceiptRedactor et s'en servir.
     */
    private const WITHOUT_REDACTOR = [
        'AnthropicBatchClient' => 'transport: envoie ce que CourseTidyBatch lui donne',
        'AnthropicGateway' => 'transport: envoie ce que les clients lui donnent',
        'AnthropicProductClient' => 'transport: envoie ce que son appelant a prepare',
        'AnthropicReceiptClient' => 'transport: envoie ce que son appelant a prepare',
        'CourseAiBatchClientInterface' => 'contrat',
        'CourseAiClientInterface' => 'contrat',
        'CourseProductAiClientInterface' => 'contrat',
        'CourseLabelAiReader' => 'photo d\'une etiquette de rayon et consigne fixe: aucun texte de ticket',
        'CourseTidyBatch' => 'envoie la demande faite par CourseCatalogueTidier::batchRequest()',
        'CourseBarcodeLookup' => 'un code-barres',
        'CourseNearbyStoreService' => 'des coordonnees, un rayon ou une commune saisie pour cette recherche',
        'CourseHttp' => 'transport',
        'CourseOpenFoodFactsClient' => 'transport: un code-barres, ou les mots filtres par son appelant',
        'CourseOpenPricesClient' => 'un code-barres et un identifiant OpenStreetMap',
        'CourseOsmClient' => 'une commune saisie pour cette recherche, des coordonnees, un rayon',
        'EnableBankingClient' => 'la Banque: aucun texte de ticket',
        'SchoolHolidayProvider' => 'une zone scolaire',
        'CourseExternalController' => 'ne lit que la liste des genres de magasin de CourseOsmClient',
        'EmailVerificationService' => 'le lien de verification, envoye a l\'adresse du compte: aucun texte de ticket',
    ];

    private EntityManagerInterface $manager;
    private BankEncryptionService $encryption;
    private User $user;
    private ReceiptReviewFixture $fixture;

    protected function setUp(): void
    {
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('envoi')->setPassword('test-password')->setEmail('envoi@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->fixture = new ReceiptReviewFixture($this->manager, $this->encryption, static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        $this->fixture->fill(5, 4);
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->manager->flush();
        FakeProductAiClient::$calls = FakeProductAiClient::$asked = [];
        FakeProductAiClient::$asker = static fn (): ?array => null;
        FakeProductAiClient::$responder = static fn (): array => [];
        FakeOpenServicesHttpClient::$requests = FakeOpenServicesHttpClient::$responses = [];
    }

    protected function tearDown(): void
    {
        FakeProductAiClient::$asker = FakeProductAiClient::$responder = null;
        FakeProductAiClient::$calls = FakeProductAiClient::$asked = [];
        FakeOpenServicesHttpClient::$requests = FakeOpenServicesHttpClient::$responses = [];
        parent::tearDown();
    }

    /** Les lignes non reconnues d'un ticket: une ligne personnelle n'est ni comptee ni envoyee. */
    public function testALineOfTheReceiptThatNamesSomeoneIsNotSent(): void
    {
        $receipt = $this->pending(['MR PROPRE CITRON', ...self::PERSONAL, 'Madame Dupontel']);
        // Le nom seul sur sa ligne, sous « Client : »: le ticket entier le dit.
        $receipt->setEncryptedOcrRawText($this->encryption->encrypt("MAGASIN EXEMPLE\nTicket client\nMR PROPRE CITRON 3,20\nClient :\nMadame Dupontel 3,20\nTOTAL 3,20"));
        $this->fixture->type('Compte de Jean DUPONTEL', 'kg');
        $this->fixture->article('RIZ LONG', $this->fixture->category('Épicerie salée'), $this->fixture->type('Compte de Jean DUPONTEL', 'kg'));
        $this->manager->flush();
        $hinter = $this->hinter();
        self::assertSame(5, $hinter->heldBack($receipt));
        self::assertSame(1, $hinter->unanswered($this->user, $receipt, ['MR PROPRE CITRON', ...self::PERSONAL, 'Madame Dupontel']));
        $hinter->ask($this->user, $receipt);
        $sent = $this->asked();
        self::assertStringContainsString('MR PROPRE CITRON', $sent);
        self::assertDoesNotMatchRegularExpression(self::TRACES, $sent);
    }

    /** Un document juge ne pas etre un ticket: aucune de ses lignes ne part, a la demande comme d'office. */
    public function testNoLineOfADocumentThatIsNotAReceiptIsSent(): void
    {
        $receipt = $this->pending(['MR PROPRE CITRON'])->setReadingNotes([CourseAiReader::NOT_A_RECEIPT]);
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setProductResearchAuto(true);
        $this->manager->flush();
        self::assertSame(0, $this->hinter()->unanswered($this->user, $receipt, ['MR PROPRE CITRON']));
        $this->hinter()->ask($this->user, $receipt);
        $this->hinter()->automatic($this->user, $receipt);
        self::assertSame([], FakeProductAiClient::$asked);
        // Une partie seulement n'est pas un ticket, et les lignes sont celles du serveur: aucune ne part.
        $receipt->setReadingNotes([CourseAiReader::PART_NOT_A_RECEIPT]);
        self::assertSame(0, $this->hinter()->unanswered($this->user, $receipt, ['MR PROPRE CITRON']));
        $this->hinter()->ask($this->user, $receipt);
        self::assertSame([], FakeProductAiClient::$asked);
        // Le meme ticket sans la remarque: sa ligne part.
        $receipt->setReadingNotes([]);
        $this->hinter()->ask($this->user, $receipt);
        self::assertStringContainsString('MR PROPRE CITRON', $this->asked());
    }

    /**
     * Une fois le ticket confirme, ses lignes retenues ne partent pas non plus par la recherche d'articles, le rangement
     * ou les prix du jour, ni sous le nom de l'article cree a partir d'elles; un libelle qu'un vrai ticket porte aussi part.
     */
    /** @dataProvider unrecognised */
    public function testTheLinesOfADocumentThatIsNotAReceiptLeaveInNoLaterRequest(array $notes, ?string $text): void
    {
        $family = $this->fixture->category('Épicerie salée');
        $rice = $this->fixture->article('RIZ LONG', $family, $this->fixture->type('Riz', 'kg'));
        $rent = $this->fixture->article('LOYER GARAGE', $family);
        $shop = $this->fixture->stores['kehl'];
        $this->withLines($shop, [['Loyer garage', $rent], ['VIREMENT ASSURANCE', $rice], ['RIZ LONG', $rice]])->setReadingNotes($notes)->setEncryptedOcrRawText($text !== null ? $this->encryption->encrypt($text) : null)->markConfirmed();
        $this->confirmed($shop, [['RIZ LONG', $rice], ['RIZ GRAIN', $rice]]);
        $list = (new CourseShoppingList())->setUser($this->user)->setName('Liste');
        $list->addItem((new CourseShoppingListItem())->setGroup($rice->getGroup())->setDesiredQuantity(1)->setUnit('piece'));
        $list->addItem((new CourseShoppingListItem())->setProduct($rent)->setDesiredQuantity(1)->setUnit('piece'));
        $this->manager->persist($list);
        $this->manager->flush();
        $traces = '/loyer|garage|virement|assurance/i';

        $researcher = static::getContainer()->get(CourseProductResearcher::class);
        self::assertNotContains($rent, $researcher->pending($this->user));
        $researcher->research($this->user, [$rice, $rent]);
        self::assertStringContainsString('1 article n\'a pas été envoyé à Claude', implode(' ', $researcher->errors()));
        $research = (string) json_encode(FakeProductAiClient::$calls, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('RIZ GRAIN', $research);
        self::assertDoesNotMatchRegularExpression($traces, $research);

        static::getContainer()->get(CourseCatalogueTidier::class)->tidy($this->user);
        static::getContainer()->get(CourseDayPriceFinder::class)->refresh($this->user, $list, [$shop->getPublicId()]);
        self::assertStringContainsString('RIZ LONG', $this->asked());
        self::assertStringContainsString('"usual_name":"Riz"', $this->asked());
        self::assertDoesNotMatchRegularExpression($traces, $this->asked());
    }

    /** @return iterable<string, array{list<string>, ?string}> remarques du ticket, et texte lu */
    public function unrecognised(): iterable
    {
        yield 'juge a la lecture' => [[CourseAiReader::PART_NOT_A_RECEIPT], null];
        yield 'document entier' => [[CourseAiReader::NOT_A_RECEIPT], null];
        yield 'jamais juge: son texte le juge' => [[], "Garage Exemple\nLoyer garage 3,20\nVIREMENT ASSURANCE 3,20\nRIZ LONG 3,20\nTOTAL 9,60"];
    }

    /** La recherche d'articles: libelles de ticket, nom de la fiche, types, et mots cherches dans Open Food Facts. */
    public function testTheResearchSendsNoPersonalLabel(): void
    {
        $family = $this->fixture->category('Épicerie salée');
        $kept = $this->fixture->article('RIZ LONG', $family, $this->fixture->type('Compte de Jean DUPONTEL', 'kg'));
        $withheld = $this->fixture->article(self::PERSONAL[0], $family);
        $announced = array_map(fn (string $name): CourseProduct => $this->fixture->article($name, $family), self::ANNOUNCED);
        $this->confirmed($this->fixture->stores['kehl'], [['RIZ LONG', $kept], [self::PERSONAL[3], $kept], ...array_map(static fn (string $label): array => [$label, $kept], self::ANNOUNCED)]);
        $this->manager->flush();
        $answers = [];
        FakeProductAiClient::$responder = static function (string $instruction, callable $search) use (&$answers): array {
            $answers[] = $search('riz Jean.dupontel@example.fr');
            $search('riz long');

            return [];
        };
        $researcher = static::getContainer()->get(CourseProductResearcher::class);
        self::assertNotContains($withheld, $researcher->pending($this->user));
        $researcher->research($this->user, [$kept, $withheld, ...$announced]);
        self::assertCount(1, FakeProductAiClient::$calls);
        $sent = (string) json_encode(FakeProductAiClient::$calls, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('RIZ LONG', $sent);
        self::assertDoesNotMatchRegularExpression(self::TRACES, $sent);
        self::assertStringContainsString('was not run', $answers[0]);
        $requests = rawurldecode(implode(' ', FakeOpenServicesHttpClient::$requests));
        self::assertStringContainsString('riz', $requests);
        self::assertDoesNotMatchRegularExpression(self::TRACES, $requests);
        self::assertStringContainsString('5 articles n\'ont pas été envoyés à Claude', implode(' ', $researcher->errors()));
        // La recherche automatique, qui ne prend que pending(), le dit aussi: a la commande et dans les Réglages.
        $aside = '5 articles jamais recherchés ne sont pas envoyés à Claude : leur nom porte un nom de personne ou un numéro personnel';
        self::assertStringContainsString($aside, (string) $researcher->setAside($this->user));
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:research-products'));
        $command->execute(['--limit' => 1]);
        self::assertStringContainsString($aside, (string) preg_replace('/\s+/', ' ', $command->getDisplay()));
        FakeProductAiClient::$calls = array_slice(FakeProductAiClient::$calls, 0, 1);
        // Seul article demande: rien ne part.
        $researcher->research($this->user, [$withheld]);
        self::assertCount(1, FakeProductAiClient::$calls);
    }

    /** Le rangement du catalogue, immediat et par lot: articles, libelles, marques, types, et enseigne. */
    public function testTheTidySendsNoPersonalLabelNorShopName(): void
    {
        $family = $this->fixture->category('Épicerie salée');
        $shop = $this->shop('Chez Dupontel Exempleville', null);
        $kept = $this->fixture->article('RIZ LONG', $family, null, 'Compte de Jean DUPONTEL');
        foreach ([self::PERSONAL[1], ...self::ANNOUNCED] as $name) {
            $this->fixture->article($name, $family);
        }
        $this->fixture->article('PATES', $family, $this->fixture->type('Livraison à Jean DUPONTEL', 'kg'));
        $this->confirmed($shop, [['RIZ LONG GRAIN', $kept], [self::PERSONAL[3], $kept], ...array_map(static fn (string $label): array => [$label, $kept], self::ANNOUNCED)]);
        $this->manager->flush();
        $tidier = static::getContainer()->get(CourseCatalogueTidier::class);
        $tidier->tidy($this->user);
        $sent = $this->asked();
        $products = array_map(static fn (CourseProduct $product): int => (int) $product->getId(), $this->manager->getRepository(CourseProduct::class)->findBy(['user' => $this->user]));
        $batch = $tidier->batchRequest($this->user, $family, $products, [], 'claude-opus-5-5');
        self::assertNotNull($batch);
        foreach ([$sent, (string) json_encode($batch['request'], JSON_UNESCAPED_UNICODE)] as $text) {
            self::assertStringContainsString('RIZ LONG', $text);
            self::assertStringContainsString('RIZ LONG GRAIN', $text);
            self::assertStringContainsString('PATES', $text);
            self::assertDoesNotMatchRegularExpression(self::TRACES, $text);
        }
        // Les numeros de la reponse suivent les articles envoyes.
        self::assertSame(substr_count($batch['request']['instruction'], '"id":"a'), count($batch['products']));
        // Un morceau qui n'a que des articles retenus ne fait pas de demande.
        $withheld = array_values(array_diff($products, $batch['products']));
        self::assertNull($tidier->batchRequest($this->user, $family, $withheld, [], 'claude-opus-5-5'));
    }

    /** Les prix du jour: un magasin sans enseigne est dit « unknown », sans son nom ni sa commune. */
    public function testTheDayPricesSendNeitherAShopNameNorAPersonalWord(): void
    {
        $family = $this->fixture->category('Épicerie salée');
        $shop = $this->shop('Chez Dupontel Exempleville', null);
        $rice = $this->fixture->article('RIZ LONG', $family, $this->fixture->type('Riz', 'kg'), 'Compte de Jean DUPONTEL');
        $other = $this->fixture->article('PATES', $family, $this->fixture->type('Livraison à Jean DUPONTEL', 'kg'));
        $this->confirmed($shop, [['RIZ LONG', $rice], ['PATES', $other]]);
        $list = (new CourseShoppingList())->setUser($this->user)->setName('Liste');
        foreach ([$rice, $other] as $article) {
            $list->addItem((new CourseShoppingListItem())->setGroup($article->getGroup())->setDesiredQuantity(1)->setUnit('piece'));
        }
        $this->manager->persist($list);
        $this->manager->flush();
        static::getContainer()->get(CourseDayPriceFinder::class)->refresh($this->user, $list, [$shop->getPublicId()]);
        $sent = $this->asked();
        self::assertStringContainsString('"chain":"unknown"', $sent);
        self::assertStringContainsString('"usual_name":"Riz"', $sent);
        self::assertStringNotContainsString('town', $sent);
        self::assertDoesNotMatchRegularExpression('/dupontel|exempleville/i', $sent);
    }

    /** Les logos: seul le nom d'une enseigne part, jamais celui d'un magasin sans enseigne. */
    public function testALogoIsNotSearchedWithAShopName(): void
    {
        $this->shop('Chez Dupontel Exempleville', null);
        $this->shop('Lidl Exempleville', 'Lidl');
        $this->manager->flush();
        $result = static::getContainer()->get(CourseChainLogoService::class)->fetchMissing($this->user, true);
        $requests = implode(' ', FakeOpenServicesHttpClient::$requests);
        self::assertStringContainsString('search=Lidl', $requests);
        self::assertDoesNotMatchRegularExpression('/dupontel|exempleville/i', $requests);
        self::assertContains('Chez Dupontel Exempleville', $result['missing']);
    }

    /** La recherche d'un code-barres par des mots: les mots personnels sont refuses avec un message. */
    public function testWordsTypedForABarcodeAreCheckedToo(): void
    {
        $service = static::getContainer()->get(CourseExternalPriceService::class);
        $service->searchBarcode('riz long');
        $sent = FakeOpenServicesHttpClient::$requests;
        self::assertNotSame([], $sent);
        try {
            $service->searchBarcode(self::PERSONAL[0]);
            self::fail('Des mots personnels ne partent pas.');
        } catch (CourseExternalException $exception) {
            self::assertStringContainsString('Rien n\'a été envoyé à Open Food Facts', $exception->getMessage());
        }
        self::assertSame($sent, FakeOpenServicesHttpClient::$requests);
    }

    /**
     * Garde: une classe qui recoit un client d'un service exterieur doit aussi recevoir le masquage et s'en servir, ou
     * figurer dans la liste avec sa raison. Le reperage se fait sur le nom des types dans le code de la classe, quoi qu'il
     * suive: parametre, union, import renomme, classe concrete.
     */
    public function testEveryCallerOfAnOutsideServiceUsesTheRedactor(): void
    {
        $seen = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file instanceof \SplFileInfo && $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (self::outsideTypes($code) === []) {
                continue;
            }
            $name = $file->getBasename('.php');
            $seen[] = $name;
            if (isset(self::WITHOUT_REDACTOR[$name])) {
                continue;
            }
            self::assertMatchesRegularExpression('/CourseReceiptRedactor \$redactor\b/', $code, $name . ' appelle un service extérieur sans recevoir CourseReceiptRedactor.');
            self::assertMatchesRegularExpression('/\$this->redactor->(?:clean|hidesLabel)\(/', $code, $name . ' reçoit CourseReceiptRedactor sans s\'en servir.');
        }
        foreach ([CourseAiReader::class, CourseCatalogueTidier::class, CourseDayPriceFinder::class, CourseProductResearcher::class, CourseLineHinter::class, CourseChainLogoService::class, CourseExternalPriceService::class] as $class) {
            self::assertContains((new \ReflectionClass($class))->getShortName(), $seen);
        }
        self::assertSame([], array_values(array_diff(array_keys(self::WITHOUT_REDACTOR), $seen)), 'Une classe de la liste n\'existe plus ou n\'appelle plus rien.');
    }

    /**
     * Types d'un client exterieur nommes dans un code PHP, hors commentaires; et services du conteneur demandes par leur nom.
     *
     * @return list<string>
     */
    private static function outsideTypes(string $code): array
    {
        $found = [];
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])
                && preg_match('/(?:^|\\\\)(?:HttpClientInterface|\w*HttpClient|MailerInterface|TransportInterface|ChatterInterface|TexterInterface|NotifierInterface|Anthropic\w*(?:Client|Gateway)|Course(?:Product)?Ai\w*ClientInterface|CourseHttp|CourseOpenFoodFactsClient|CourseOpenPricesClient|CourseOsmClient)$|^\\\\?(?:Psr\\\\Http\\\\Client|GuzzleHttp|Anthropic)\\\\/', $token->text) === 1) {
                $found[] = $token->text;
            } elseif ($token->is(\T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"](?:http_client|psr18\.http_client|mailer|notifier|chatter|texter)(?:\.[\w.]+)?[\'"]$/', $token->text) === 1) {
                $found[] = $token->text;
            }
        }

        return $found;
    }

    public function testEveryWayOfReceivingAnOutsideClientIsSeen(): void
    {
        foreach (['function a(HttpClientInterface|null $c) {}', 'function a(?HttpClientInterface $c) {}', 'function a(ScopingHttpClient $c) {}', 'function a(\Symfony\Component\HttpClient\ScopingHttpClient $c) {}', 'function a(AnthropicProductClient $c) {}', 'function a(AnthropicBatchClient $c) {}', 'use Symfony\Contracts\HttpClient\HttpClientInterface as Http; function a(Http $c) {}',
            'function a(\Psr\Http\Client\ClientInterface $c) {}', 'use Psr\Http\Client\ClientInterface; function a(ClientInterface $c) {}', 'new \Anthropic\Client($k);', 'use Anthropic\Client as C; new C($k);', 'function a(MailerInterface $m) {}', '$this->container->get("http_client")->request("GET", $u);', '$c->get("mailer.mailer");'] as $code) {
            self::assertNotSame([], self::outsideTypes('<?php ' . $code), $code);
        }
        foreach (['// HttpClientInterface $c', 'function a(CourseAiException $e) {}', '$a = "le client http_client";', '$mailer = 1;'] as $code) {
            self::assertSame([], self::outsideTypes('<?php ' . $code), $code);
        }
    }

    /**
     * Fichiers de src qui ouvrent eux-memes une connexion, et pourquoi. Tout autre passe par un client recu en parametre,
     * que testEveryCallerOfAnOutsideServiceUsesTheRedactor() connait.
     */
    private const OPENS_A_CONNECTION = [
        'AnthropicGateway' => 'le client HTTP du SDK d\'Anthropic, avec son delai',
        'CourseBackgroundReader' => 'lance la console de l\'application, sur le meme serveur',
        'CourseReceiptFilePreparer' => 'lance un convertisseur d\'images installe sur le serveur',
        'ImageTextExtractor' => 'lance Tesseract, installe sur le serveur',
        'PdfTextExtractor' => 'lance Ghostscript, installe sur le serveur',
    ];

    /**
     * Classes qui lisent ou ecrivent un fichier dont le chemin est calcule: il vient d'un envoi, d'un dossier du serveur ou
     * d'une option de commande, jamais d'une adresse. Une autre classe est refusee tant que ses chemins ne sont pas verifies.
     */
    private const LOCAL_FILES = [
        'BankAttachmentManager',
        'BankIncomingStore',
        'CourseAttachmentManager',
        'CourseAttachmentStorage',
        'CourseCatalogueTidier',
        'CourseCorpusCommand',
        'CourseEncryptTextsCommand',
        'CourseImageRestorer',
        'CourseLabelController',
        'CourseLabelPhotoStore',
        'CourseLabelReader',
        'CoursePendingUploadStore',
        'CoursePictureService',
        'CourseReceiptColumnSplitter',
        'CourseReceiptImageMasker',
        'CourseReceiptImportService',
        'CourseReceiptViewer',
        'CourseTicketFilesCommand',
        'CourseTidyCatalogueCommand',
        'DatabaseBackupCommand',
        'ImportController',
        'NannyDocumentManager',
        'OfflineManifest',
        'PlainTextExtractor',
    ];

    /** Aucune classe n'ouvre une connexion par un autre chemin que les clients connus. */
    public function testNoClassOpensAConnectionByItself(): void
    {
        $opening = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && ($found = array_values(array_filter(self::connections((string) file_get_contents($file->getPathname())), static fn (string $how): bool => !str_ends_with($how, self::COMPUTED) || !in_array($file->getBasename('.php'), self::LOCAL_FILES, true)))) !== []) {
                $opening[$file->getBasename('.php')] = $found;
            }
        }
        self::assertSame([], array_diff_key($opening, self::OPENS_A_CONNECTION), 'Une classe ouvre une connexion sans passer par un client connu.');
        self::assertSame([], array_diff_key(self::OPENS_A_CONNECTION, $opening), 'Une classe de la liste n\'ouvre plus de connexion.');
    }

    public function testEveryWayOfOpeningAConnectionIsSeen(): void
    {
        foreach (['HttpClient::create()', '\\Symfony\\Component\\HttpClient\\HttpClient::createForBaseUri($u)', 'new CurlHttpClient()', 'new NativeHttpClient()', 'new \\GuzzleHttp\\Client()', 'new Psr18Client()', 'new \\SoapClient($u)', 'curl_init($u)', '\\curl_multi_init()', 'fsockopen($h, 443)', 'pfsockopen($h)',
            'stream_socket_client($u)', 'stream_context_create([])', 'socket_create(1, 1, 1)', 'get_headers($u)', "file_get_contents('https://exemple.test/')", "fopen(\"http://exemple.test\", 'r')", "copy('https://exemple.test/a', \$p)", "simplexml_load_file('https://exemple.test/a')", "file_get_contents('https://' . \$host)",
            "file_get_contents(self::URL . \$code); const URL = 'https://exemple.test/'", "file_get_contents(sprintf('https://%s/', \$host))",
            'exec("curl https://exemple.test")', 'shell_exec($c)', '`curl $u`', 'proc_open($c, [], $p)', 'new Process(["curl", $u])', 'Process::fromShellCommandline($c)', 'mail($a, $b, $c)', 'new \\SplFileObject("https://exemple.test")', '$f = "curl_init"; $f($u)', '$f = $names[0]; $f($u)', 'call_user_func($f, $u)',
            '(new \\ReflectionFunction("curl_init"))->invoke($u)', "array_map('file_get_contents', \$urls)", "\$u = 'htt' . 'ps://exemple.test'; file_get_contents(\$u)", 'gethostbyname($h)', 'dns_get_record($h)', "new \\PDO('mysql:host=exemple.test')", 'imap_open($m, $u, $p)', 'ldap_connect($h)',
            "file_put_contents('ftp://exemple.test/a', \$c)", "include 'https://exemple.test/a.php'", 'require $path', 'file_get_contents($product->getUrl())', 'file_get_contents($url)', "file_get_contents(<<<A\nhttps://exemple.test\nA)", "define('ADRESSE', 'https://exemple.test'); file_get_contents(ADRESSE)", 'mb_send_mail($a, $b, $c)', 'new \\CurlHandle()', 'curl_init(...)', 'file_get_contents(...)',
            '$d->load("https://exemple.test")', '$r->open("https://exemple.test")', 'imagecreatefromjpeg("https://exemple.test")', '$u = "https://exemple.test"; file_get_contents($u)', '$this->url = "https://exemple.test"; fopen($this->url, "r")'] as $code) {
            self::assertNotSame([], self::connections('<?php ' . $code . ';'), $code);
        }
        foreach (['file_get_contents($path)', 'copy($a, $b)', 'getimagesize($this->path($x))', 'new \\SplFileObject($path)'] as $code) {
            self::assertStringEndsWith(self::COMPUTED, self::connections('<?php ' . $code . ';')[0] ?? '', $code);
        }
        foreach (['file_get_contents(__DIR__ . "/liste.json")', 'require __DIR__ . "/liste.php"', 'file_put_contents("php://output", $text)', "\$type = 'mail'", "fopen('php://temp', 'r+')", "// curl_init()\n\$a = 1", "\$text = 'curl_init()'", "\$link = 'https://exemple.test/'", '$this->copy($a)', '$client->fopen($a)', '$connection->exec($sql)', '$d->load($path)', '$f = static fn (int $a): int => $a; $f(1)', 'function a(callable $f) { $f(1); }', 'function a(\\Closure $f) { $f(1); }', 'imagecreatefromstring($content)'] as $code) {
            self::assertSame([], self::connections('<?php ' . $code . ';'), $code);
        }
    }

    /**
     * Ouvertures de connexion d'un code PHP, hors commentaires et chaines. Un fichier lu par une fonction du systeme de
     * fichiers en est une quand son argument est une adresse, ou une constante ou une variable du meme code qui en porte
     * une. Un programme lance, et une fonction appelee par une variable qui n'est ni une fonction du meme code ni un
     * parametre declare comme tel, en sont une aussi: ce qu'ils font ne se lit pas dans le code. Un chemin calcule est rendu
     * a part (COMPUTED): seules les classes de LOCAL_FILES en ont.
     *
     * @return list<string>
     */
    private static function connections(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $token): bool => !$token->isIgnorable()));
        preg_match_all('/const\s+(?:\w+\s+)?(\w+)\s*=\s*[\'"]https?:/i', $code, $constants);
        preg_match_all('/\$(?:this->)?(\w+)\s*=\s*[\'"]https?:/i', $code, $variables);
        preg_match_all('/\$(\w+)\s*=\s*(?:static\s+)?(?:fn|function)\b|(?:callable|\\\\?Closure)(?:\|null)?\s+\$(\w+)|\$(\w+)\s*=\s*[\w\\\\$>-]+(?:::|->)?\w*\(\.\.\.\)/', $code, $callables);
        $callables = array_filter(array_merge($callables[1], $callables[2], $callables[3]));
        preg_match_all('/define\(\s*[\'"](\w+)[\'"]\s*,\s*[\'"]\w+:\/\//i', $code, $defined);
        $carriers = array_merge($constants[1], $defined[1], $variables[1], array_map(static fn (string $name): string => '$' . $name, $variables[1]));
        $found = [];
        foreach ($tokens as $index => $token) {
            if ($token->is([\T_INCLUDE, \T_INCLUDE_ONCE, \T_REQUIRE, \T_REQUIRE_ONCE])) {
                $found = [...$found, ...self::reads($tokens, $index, $carriers, $token->text)];
            } elseif ($token->is(\T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"]\\\\*(?:' . self::NETWORK_NAMES . '|' . self::FILE_NAMES . ')[\'"]$/i', $token->text) === 1 && !in_array(trim($token->text, '\'"'), ['file', 'copy', 'mail', 'exec', 'system'], true)) {
                $found[] = $token->text;
            } elseif ($token->text === '`') {
                $found[] = 'commande';
            } elseif ($token->is(\T_VARIABLE) && ($tokens[$index + 1]->text ?? '') === '(' && ($tokens[$index - 1]->text ?? '') !== '::' && !in_array(substr($token->text, 1), $callables, true)) {
                $found[] = $token->text . '()';
            }
            if (!$token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $name = strtolower((string) preg_replace('/^.*\\\\/', '', $token->text));
            $before = $tokens[$index - 1]->text ?? '';
            $after = $tokens[$index + 1]->text ?? '';
            if ($before === 'new' && (str_contains(strtolower($token->text), 'guzzlehttp') || preg_match('/^(?:\w*httpclient|psr18client|httplugclient|soapclient|curlhandle|pdo|mysqli|reflectionfunction)$/', $name) === 1)) {
                $found[] = 'new ' . $name;
            } elseif ($name === 'process' && ($before === 'new' || $after === '::')) {
                $found[] = 'process';
            } elseif ($name === 'httpclient' && $after === '::') {
                $found[] = $name . '::' . $tokens[$index + 2]->text;
            } elseif ($after === '(' && (($before === 'new' && $name === 'splfileobject') || (in_array($before, ['->', '?->', '::'], true) && in_array($name, ['load', 'loadhtmlfile', 'open'], true)))) {
                $found = [...$found, ...$name === 'splfileobject' ? self::reads($tokens, $index, $carriers, $name) : (self::opensAddress($tokens, $index, $carriers) ? [$name] : [])];
            } elseif ($after === '(' && !in_array($before, ['->', '?->', '::', 'function', 'new'], true)) {
                if (preg_match('/^(?:' . self::NETWORK_NAMES . ')$/', $name) === 1) {
                    $found[] = $name;
                } elseif (preg_match('/^(?:' . self::FILE_NAMES . ')$/', $name) === 1) {
                    $found = [...$found, ...self::reads($tokens, $index, $carriers, $name)];
                }
            }
        }

        return $found;
    }

    private const COMPUTED = ' (chemin calcule)';
    private const NETWORK_NAMES = 'curl_\w+|p?fsockopen|stream_socket_\w+|stream_context_\w+|socket_\w+|get_headers|ftp_\w+|ssh2_\w+|imap_\w+|ldap_\w+|gethostby\w+|dns_\w+|checkdnsrr|getmxrr|mysqli_\w+|pg_p?connect|mail|mb_send_mail|exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec|call_user_func(?:_array)?';
    private const FILE_NAMES = 'imagecreatefrom(?!string)\w+|exif_read_data|exif_thumbnail|file_get_contents|fopen|file|copy|readfile|file_put_contents|simplexml_load_file|getimagesize|hash_file|md5_file|sha1_file|parse_ini_file';

    /**
     * Un appel qui ouvre un fichier: son nom quand il vise une adresse, son nom et COMPUTED quand son chemin ne se lit pas
     * dans le code, rien quand le chemin est ecrit en toutes lettres.
     *
     * @param list<\PhpToken> $tokens
     * @param list<string> $carriers
     *
     * @return list<string>
     */
    private static function reads(array $tokens, int $index, array $carriers, string $name): array
    {
        if (self::opensAddress($tokens, $index, $carriers)) {
            return [$name];
        }
        $isInclude = $tokens[$index]->is([\T_INCLUDE, \T_INCLUDE_ONCE, \T_REQUIRE, \T_REQUIRE_ONCE]);
        $path = '';
        for ($depth = $isInclude ? 1 : 0, $at = $index + 1; isset($tokens[$at]) && $tokens[$at]->text !== ';'; ++$at) {
            $depth += match ($tokens[$at]->text) { '(', '[' => 1, ')', ']' => -1, default => 0 };
            // Le chemin est le premier argument, sauf pour copy() et hash_file().
            if ($depth === 0 || (!$isInclude && $depth === 1 && $tokens[$at]->text === ',' && !in_array($name, ['copy', 'hash_file'], true))) {
                break;
            }
            $path .= $tokens[$at]->is([\T_VARIABLE, \T_STRING, \T_ELLIPSIS, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) ? $tokens[$at]->text . ' ' : '';
        }

        // Un argument dont le nom dit une adresse n'est jamais admis, meme dans une classe de LOCAL_FILES.
        return $path === '' ? [] : [preg_match('/ur[il]|href|link|host/i', $path) === 1 ? $name : $name . self::COMPUTED];
    }

    /**
     * Vrai quand un argument de l'appel est une adresse, ou l'un des noms qui en portent une.
     *
     * @param list<\PhpToken> $tokens
     * @param list<string> $carriers
     */
    private static function opensAddress(array $tokens, int $index, array $carriers): bool
    {
        for ($depth = 0, $at = $index + 1; isset($tokens[$at]); ++$at) {
            $depth += match ($tokens[$at]->text) { '(' => 1, ')' => -1, default => 0 };
            if ($tokens[$at]->text === ';') {
                return false;
            }
            if (preg_match('/^[\'"]?(?:https?|ftps?|sftp|ssl|tls|tcp|udp|ssh2[\w.]*):/i', $tokens[$at]->text) === 1 || in_array($tokens[$at]->text, $carriers, true)) {
                return true;
            }
            if ($depth === 0 && $tokens[$at]->text === ')') {
                return false;
            }
        }

        return false;
    }

    /** Un libelle d'article ordinaire n'est pas retenu, une civilite devant un prix non plus. */
    public function testOrdinaryLabelsStillLeave(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['Lait', 'MR PROPRE', 'Livraison à domicile', 'FILM ADHERENT 3560070123456', 'Mme Loïk', 'Bonjour printemps', 'Strasbourg', 'CLUB SANDWICH', 'Base pizza'] as $label) {
            self::assertFalse($redactor->hidesLabel($label), $label);
        }
        foreach ([...self::PERSONAL, 'Compte de Jean DUPONTEL', 'Livraison à Mme DUPONTEL', '06 12 34 56 78', 'FR76 3000 4000 0500 0001 2345 678'] as $label) {
            self::assertTrue($redactor->hidesLabel($label), $label);
        }
    }

    private function hinter(): CourseLineHinter
    {
        return static::getContainer()->get(CourseLineHinter::class);
    }

    private function asked(): string
    {
        self::assertNotSame([], FakeProductAiClient::$asked);

        return implode("\n", array_column(FakeProductAiClient::$asked, 'instruction'));
    }

    private function shop(string $name, ?string $chain): CourseStore
    {
        $store = (new CourseStore())->setUser($this->user)->setEncryptedName((string) $this->encryption->encrypt($name))->setChain($chain)->setCountry('FR')->setUsual(true);
        $this->manager->persist($store);

        return $store;
    }

    /** @param list<string> $labels */
    private function pending(array $labels): CourseReceipt
    {
        $receipt = $this->withLines($this->fixture->stores['kehl'], array_map(static fn (string $label): array => [$label, null], $labels));
        $receipt->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $this->manager->flush();

        return $receipt;
    }

    /** @param list<array{string, ?CourseProduct}> $lines */
    private function confirmed(CourseStore $store, array $lines): void
    {
        $this->withLines($store, $lines)->markConfirmed();
    }

    /** @param list<array{string, ?CourseProduct}> $lines */
    private function withLines(CourseStore $store, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('-3 days'))->setTotalAmount(3.2 * count($lines));
        foreach ($lines as [$label, $product]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel((string) $this->encryption->encrypt($label))->setProduct($product)->setCategory($product?->getCategory())
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(3.2)->setLineTotal(3.2)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $this->manager->persist($receipt);

        return $receipt;
    }
}
