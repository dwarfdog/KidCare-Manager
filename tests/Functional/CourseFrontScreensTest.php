<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ecrans des propositions E (ticket en photo), F (ticket sous les yeux), D (code-barres) et A (sans reseau):
 * ce que le serveur rend pour que les scripts (assets/) trouvent leurs elements, le manifeste et le service worker.
 * Le comportement dans le navigateur (recadrage, camera, hors ligne) se controle par Playwright, pas ici.
 * Tout est invente.
 */
final class CourseFrontScreensTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $user = (new User())->setUsername('ecrans')->setPassword('test-password')->setEmail('ecrans@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->client->loginUser($user);
    }

    public function testTheUploadScreenOffersThePhotoButtonAndTheCroppingDialog(): void
    {
        $crawler = $this->client->request('GET', '/courses/upload');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller~="course-receipt-capture"]'));
        // Appareil photo arriere du telephone, hors du formulaire (jamais envoye tel quel).
        $camera = $crawler->filter('input[type=file][capture=environment][data-course-receipt-capture-target=camera]');
        self::assertCount(1, $camera);
        self::assertSame('', (string) $camera->attr('name'));
        // Le champ du formulaire reste celui de Symfony, repere par le script.
        self::assertCount(1, $crawler->filter('form input[type=file][data-course-receipt-capture-target=input]'));
        self::assertCount(1, $crawler->filter('[data-course-receipt-capture-target=dialog]'));
        self::assertSame('false', $crawler->filter('[data-controller~="course-receipt-capture"]')->attr('data-course-receipt-capture-shared-value'));

        // Fichier partage vers l'application: la page le reprend.
        $shared = $this->client->request('GET', '/courses/upload?partage=1');
        self::assertSame('true', $shared->filter('[data-controller~="course-receipt-capture"]')->attr('data-course-receipt-capture-shared-value'));
    }

    public function testEveryPageCarriesTheManifestAndTheInstallScript(): void
    {
        $crawler = $this->client->request('GET', '/courses');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('link[rel=manifest]'));
        self::assertCount(1, $crawler->filter('[data-controller="pwa"][data-pwa-worker-url-value$="sw.js"]'));
        // Le mode magasin propose de garder l'ecran allume.
        self::assertStringContainsString('Garder l\'écran allumé', $crawler->html());
    }

    public function testTheManifestAndTheServiceWorkerAreServedAsStaticFiles(): void
    {
        $public = static::getContainer()->getParameter('kernel.project_dir') . '/public';
        $manifest = json_decode((string) file_get_contents($public . '/manifest.webmanifest'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('/courses', $manifest['start_url']);
        self::assertSame('standalone', $manifest['display']);
        self::assertSame('/courses/upload/partage', $manifest['share_target']['action']);
        self::assertSame('POST', $manifest['share_target']['method']);
        foreach ($manifest['icons'] as $icon) {
            self::assertFileExists($public . $icon['src']);
        }
        $worker = (string) file_get_contents($public . '/sw.js');
        // Seules les pages de la liste sont gardees, jamais la Banque.
        self::assertStringContainsString('shopping-lists', $worker);
        self::assertStringNotContainsString('/bank', $worker);
    }

    public function testTheTicketViewerNeedsAnImageAndKeepsTheRowBoxes(): void
    {
        $twig = static::getContainer()->get('twig');
        $html = $twig->render('courses/_review_viewer.html.twig', ['viewer' => ['pages' => 2, 'imageUrl' => '/x/__PAGE__', 'priceCheckUrl' => '/p']]);
        self::assertStringContainsString('data-course-receipt-viewer-target="scroller"', $html);
        self::assertStringContainsString('1 / 2', $html);
        $one = $twig->render('courses/_review_viewer.html.twig', ['viewer' => ['pages' => 1]]);
        self::assertStringNotContainsString('Page suivante', $one);
    }

    public function testTheShelfPriceDialogAndItsAddressAreOnTheListScreen(): void
    {
        $crawler = $this->client->request('GET', '/courses');
        self::assertResponseIsSuccessful();
        // L'adresse de saisie du prix vu en rayon (identifiant nul a remplacer par celui de l'article).
        self::assertSame('/courses/products/00000000000000000000000000/shelf-price', $crawler->filter('[x-data=courseShop]')->attr('data-shelf-url'));
        $html = $crawler->html();
        self::assertStringContainsString('Prix vu en rayon', $html);
        self::assertStringContainsString('C\'est une promotion', $html);
        // Le lecteur de code-barres recoit l'adresse du prix vu en rayon et celle de la creation de fiche.
        $scan = $crawler->filter('[data-controller~="course-barcode"]');
        self::assertStringContainsString('/shelf-price', (string) $scan->attr('data-course-barcode-shelf-url-value'));
        self::assertSame('/courses/products/new', $scan->attr('data-course-barcode-new-product-url-value'));
    }

    public function testTheBarcodeDialogReceivesItsAddresses(): void
    {
        $html = static::getContainer()->get('twig')->render('courses/_scan_dialog.html.twig', ['scan' => [
            'lookup' => '/c/__CODE__', 'barcodeSet' => '/b/__ID__', 'sizeSet' => '/s/__ID__', 'pictureSet' => '/p/__ID__', 'token' => '/t',
            'shelfPrice' => '/sp/__ID__', 'newProduct' => '/n',
        ]]);
        self::assertStringContainsString('data-course-barcode-shelf-url-value="/sp/__ID__"', $html);
        self::assertStringContainsString('data-course-barcode-new-product-url-value="/n"', $html);
        self::assertStringContainsString('data-course-barcode-lookup-url-value="/c/__CODE__"', $html);
        self::assertStringContainsString('data-course-barcode-target="video"', $html);
        // Saisie du code a la main quand la camera n'est pas permise (adresse non sure, refus).
        self::assertStringContainsString('data-course-barcode-target="manualInput"', $html);
    }
}
