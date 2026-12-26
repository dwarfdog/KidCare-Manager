<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\User;
use App\EventSubscriber\OfflineCopySubscriber;
use App\Service\BankEncryptionService;
use App\Service\OfflineManifest;
use App\Twig\AppNavigationExtension;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * L'application sans reseau, cote serveur: la liste des adresses que l'appareil garde (/offline/manifest), la requete
 * qui dit si le serveur repond (/offline/ping), l'ecran « Hors ligne », la marque des reponses rendues pour un
 * utilisateur connecte, et ce que la barre du haut porte sur chaque page (fleche « Retour », bandeau du reseau).
 *
 * Le reste (service worker, bandeau, envoi des gestes) est joue dans tests/e2e/offline.spec.js.
 */
final class OfflineShellTest extends WebTestCase
{
    private KernelBrowser $client;
    private User $user;
    private BankAccount $account;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $this->user = (new User())->setUsername('horsligne')->setEmail('horsligne@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) $encryption->encrypt('Courant'))->setType(BankAccount::TYPE_CURRENT)
            ->setInitialBalance(500)->setInitialBalanceDate(new \DateTime('2025-01-01'));
        $entityManager->persist($this->user);
        $entityManager->persist($this->account);
        $entityManager->flush();
        $this->client->loginUser($this->user);
    }

    public function testTheManifestListsEveryMenuPageAndNothingThatMustNeverBeKept(): void
    {
        $manifest = $this->manifest();
        self::assertSame((string) $this->user->getId(), $manifest['account']);
        $pages = array_column($manifest['pages'], 'u');
        $data = array_column($manifest['data'], 'u');

        // « Mes courses » d'abord (ce qui sert en magasin), puis l'ecran de repli.
        self::assertSame(['/courses', '/offline', '/'], array_slice($pages, 0, 3));

        // Les groupes, dans l'ordre de lecture: les fiches produit et les photos des Courses passent avant la Banque
        // et la Nounou. Chaque adresse porte un groupe connu.
        self::assertSame(['files', 'base', 'courses', 'cards', 'images', 'bank', 'nanny'], array_column($manifest['groups'], 'k'));
        self::assertSame(array_values(OfflineManifest::GROUPS), array_column($manifest['groups'], 'label'));
        self::assertSame('Courses : fiches produit', OfflineManifest::GROUPS['cards']);
        $groupOf = [];
        foreach ([...$manifest['pages'], ...$manifest['data'], ...$manifest['images']] as $entry) {
            self::assertArrayHasKey('g', $entry, $entry['u']);
            self::assertArrayHasKey($entry['g'], OfflineManifest::GROUPS, $entry['u']);
            self::assertNotSame('files', $entry['g'], $entry['u']);
            $groupOf[$entry['u']] = $entry['g'];
        }
        self::assertSame('courses', $groupOf['/courses']);
        self::assertSame('base', $groupOf['/offline']);
        self::assertSame('base', $groupOf['/']);
        self::assertSame('base', $groupOf[static::getContainer()->get('router')->generate('app_notification_index')]);
        self::assertSame('bank', $groupOf['/bank']);
        self::assertSame('bank', $groupOf['/bank/accounts/' . $this->account->getPublicId()]);
        self::assertSame('bank', $groupOf['/bank/evolution']);
        self::assertSame('courses', $groupOf['/courses/products/new']);
        foreach ($groupOf as $url => $group) {
            if (str_starts_with($url, '/bank')) {
                self::assertSame('bank', $group, $url);
            }
            if (str_starts_with($url, '/courses/card/')) {
                self::assertSame('cards', $group, $url);
            }
        }

        // L'index de la recherche rapide repond « no-store » (donnees personnelles): jamais gardable, il n'est pas
        // dans la liste.
        self::assertNotContains('/search/index', [...$pages, ...$data]);
        $this->client->request('GET', '/search/index', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        // Toutes les rubriques du menu de chaque espace, sauf celles qui ne doivent jamais rester sur l'appareil.
        $this->client->request('GET', '/');
        $navigation = static::getContainer()->get(AppNavigationExtension::class)->navigation();
        $menu = [];
        foreach ($navigation['spaces'] as $space) {
            $menu[] = $space['url'];
            foreach ($space['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    if (is_string($item['url'] ?? null)) {
                        $menu[] = $item['url'];
                    }
                }
            }
        }
        self::assertGreaterThan(30, count($menu));
        $never = [];
        foreach (array_unique($menu) as $url) {
            if (OfflineManifest::neverKept($url)) {
                $never[] = $url;
                self::assertNotContains($url, $pages);
            } else {
                self::assertContains($url, $pages, 'Rubrique du menu absente de la liste : ' . $url);
            }
        }
        // La synchronisation bancaire (cle du prestataire) et l'envoi de tickets sont au menu, mais jamais gardes.
        self::assertContains('/bank/sync', $never);

        // Le detail de la periode en cours.
        $id = $this->account->getPublicId();
        $month = (new \DateTimeImmutable('first day of this month'));
        foreach (['/bank/accounts/' . $id, '/bank/transactions?range=last', '/bank/transactions?range=month', '/bank/report?month=' . $month->format('Y-m'), '/bank/report?month=' . $month->modify('-1 month')->format('Y-m'), '/bank/calendar?month=' . $month->format('Y-m')] as $url) {
            self::assertContains($url, $pages, $url);
        }
        self::assertContains('/bank/evolution', $data);
        self::assertContains('/courses/products/new', $pages);

        foreach ([...$pages, ...$data, ...array_column($manifest['images'], 'u')] as $url) {
            self::assertFalse(OfflineManifest::neverKept($url), $url);
            // Seule exception: le formulaire « Nouvel article » de Courses, qu'une lecture ne change pas, garde pour
            // creer un produit sans reseau (assets/controllers/course_product_queue_controller.js).
            if (preg_match('#^/courses/products/new(\?back=[^&]*)?$#', $url) === 1) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('#/(image|attachments|download|export|delete|remove|new|edit)(/|$|\?)#', $url, 'Adresse qui ne doit pas etre lue en arriere-plan : ' . $url);
        }
        // Fichiers compiles et icones: seulement des fichiers publics.
        self::assertContains('/manifest.webmanifest', $manifest['files']);
        foreach ($manifest['files'] as $file) {
            self::assertMatchesRegularExpression('#^/(build/|icons/|favicon\.png$|manifest\.webmanifest$)#', $file);
            self::assertDoesNotMatchRegularExpression('#\.(map|txt|ttf)$#', $file);
        }
    }

    public function testEveryListedAddressAnswersWithoutChangingAnything(): void
    {
        $manifest = $this->manifest();
        foreach ($manifest['pages'] as $entry) {
            // Comme le service worker: une lecture de fond, marquee.
            $this->client->request('GET', $entry['u'], [], [], ['HTTP_X_MAISONNEE_COPIE' => '1', 'HTTP_ACCEPT' => 'text/html']);
            $response = $this->client->getResponse();
            self::assertContains($response->getStatusCode(), [200, 302], $entry['u'] . ' => ' . $response->getStatusCode());
            if ($response->isRedirect()) {
                // Un renvoi reste dans l'application, jamais vers la connexion.
                self::assertStringNotContainsString('/login', (string) $response->headers->get('Location'), $entry['u']);
            } else {
                self::assertTrue($response->headers->has(OfflineCopySubscriber::HEADER), $entry['u']);
                // Une reponse « no-store » ne serait jamais gardee par le service worker.
                self::assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'), $entry['u']);
            }
        }
        foreach ($manifest['data'] as $entry) {
            $this->client->request('GET', $entry['u'], [], [], ['HTTP_X_MAISONNEE_COPIE' => '1', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            $response = $this->client->getResponse();
            self::assertSame(200, $response->getStatusCode(), $entry['u']);
            self::assertTrue($response->headers->has(OfflineCopySubscriber::HEADER), $entry['u']);
            self::assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'), $entry['u']);
        }
        // Certaines pages posent leurs reglages par defaut a leur toute premiere ouverture (categories, seuils
        // d'alerte), que ce soit par l'utilisateur ou par la lecture de fond. Une fois poses, relire ne change plus
        // rien.
        $before = $this->rowCounts(static::getContainer()->get(EntityManagerInterface::class));
        foreach ($manifest['pages'] as $entry) {
            $this->client->request('GET', $entry['u'], [], [], ['HTTP_X_MAISONNEE_COPIE' => '1', 'HTTP_ACCEPT' => 'text/html']);
        }
        self::assertSame($before, $this->rowCounts(static::getContainer()->get(EntityManagerInterface::class)), 'La lecture de fond ne doit rien creer ni supprimer.');
    }

    public function testTheServiceWorkerRefusesTheSameAddressesAsTheServer(): void
    {
        $worker = (string) file_get_contents(dirname(__DIR__, 2) . '/public/sw.js');
        self::assertSame(1, preg_match('#^const NEVER = /(.+)/;$#m', $worker, $found));
        self::assertSame(trim(OfflineManifest::NEVER, '#'), str_replace('\\/', '/', $found[1]));
        self::assertStringContainsString("const SIGNED = '" . OfflineCopySubscriber::HEADER . "';", $worker);
        foreach (['/login', '/logout', '/2fa', '/admin', '/admin/accounts', '/connect/x', '/bank/sync', '/bank/sync/credential', '/courses/receipts/01ARZ3NDEKTSV4RRFFQ69G5FAV/image/1', '/courses/receipts/01ARZ3NDEKTSV4RRFFQ69G5FAV/attachments/2', '/_profiler/abc', '/account/second-step', '/courses/shop/token', '/offline/ping'] as $url) {
            self::assertTrue(OfflineManifest::neverKept($url), $url);
        }
        foreach (['/', '/courses', '/courses/receipts/01ARZ3NDEKTSV4RRFFQ69G5FAV', '/bank', '/bank/synthese', '/nanny', '/offline', '/account'] as $url) {
            self::assertFalse(OfflineManifest::neverKept($url), $url);
        }
    }

    public function testPingSaysWhetherTheSessionStillHolds(): void
    {
        $this->client->request('GET', '/offline/ping', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        // Sans session: 401 pour une requete de fond (le bandeau propose de se reconnecter), jamais une page de
        // connexion gardee.
        $this->client->restart();
        foreach (['/offline/ping', '/offline/manifest'] as $url) {
            $this->client->request('GET', $url, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $url);
        }
        $this->client->request('GET', '/offline');
        self::assertResponseRedirects();
    }

    public function testOnlyAnswersMadeForASignedInUserCarryTheMark(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSame((string) $this->user->getId(), $this->client->getResponse()->headers->get(OfflineCopySubscriber::HEADER));

        // La meme adresse repond aussi sans session (page publique): sans la marque, elle ne remplace pas la copie de
        // l'utilisateur.
        $this->client->restart();
        $this->client->request('GET', '/');
        self::assertFalse($this->client->getResponse()->headers->has(OfflineCopySubscriber::HEADER));
        $this->client->request('GET', '/login');
        self::assertFalse($this->client->getResponse()->headers->has(OfflineCopySubscriber::HEADER));
    }

    public function testTheOfflineScreenAndWhatEveryPageCarries(): void
    {
        $crawler = $this->client->request('GET', '/offline');
        self::assertResponseIsSuccessful();
        self::assertSame('Hors ligne', trim($crawler->filter('h1')->text()));
        self::assertCount(1, $crawler->filter('button:contains("Synchroniser maintenant")'));
        self::assertCount(0, $crawler->filter('button:contains("Actualiser maintenant")'));
        self::assertCount(1, $crawler->filter('button:contains("Vider cet appareil")'));
        // Suivi de la synchronisation: etat, barre de progression accessible, detail par groupe.
        self::assertCount(1, $crawler->filter('[data-offline-page-target="stateTitle"]'));
        $bar = $crawler->filter('[data-offline-page-target="bar"][role="progressbar"]');
        self::assertCount(1, $bar);
        foreach (['aria-valuemin', 'aria-valuemax', 'aria-valuenow', 'aria-labelledby'] as $attribute) {
            self::assertNotNull($bar->attr($attribute), $attribute);
        }
        self::assertCount(1, $crawler->filter('#' . $bar->attr('aria-labelledby')));
        self::assertCount(1, $crawler->filter('ul[data-offline-page-target="groups"]'));
        self::assertStringContainsString('reprend où elle en était', $crawler->filter('[data-offline-page-target="sync"]')->text());
        self::assertGreaterThan(30, $crawler->filter('a[data-offline-page-target="link"]')->count());
        // L'entree « Hors ligne » du menu personnel.
        self::assertCount(1, $crawler->filter('[role="menu"] a[href="/offline"][aria-current="page"]'));

        foreach (['/', '/bank', '/courses', '/nanny', '/bank/accounts/' . $this->account->getPublicId()] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            // Fleche « Retour »: telephone seulement, cible tactile de 44 px, repli sur l'accueil de l'espace.
            $back = $crawler->filter('header a.app-back[data-controller="back"]');
            self::assertCount(1, $back, $url);
            self::assertStringContainsString('lg:hidden', (string) $back->attr('class'));
            self::assertStringContainsString('h-11 w-11', (string) $back->attr('class'));
            self::assertSame(match (true) {
                str_starts_with($url, '/bank') => '/bank',
                str_starts_with($url, '/courses') => '/courses',
                str_starts_with($url, '/nanny') => $back->attr('href'),
                default => '/',
            }, $back->attr('href'), $url);
            // Bandeau du reseau: une seule fois, lecture seule hors des Courses.
            $banner = $crawler->filter('header [data-controller="network"]');
            self::assertCount(1, $banner, $url);
            self::assertSame('/offline/ping', $banner->attr('data-network-ping-url-value'));
            self::assertSame(str_starts_with($url, '/courses') ? 'false' : 'true', $banner->attr('data-network-read-only-value'), $url);
        }
        // Le lien de retour de l'en-tete de page reste sur ordinateur; sur telephone la fleche le remplace.
        $crawler = $this->client->request('GET', '/bank/accounts/' . $this->account->getPublicId());
        foreach ($crawler->filter('.page-header a[data-page-back]')->each(static fn (Crawler $link): string => (string) $link->attr('class')) as $classes) {
            self::assertStringContainsString('hidden', $classes);
            self::assertStringContainsString('lg:inline-flex', $classes);
        }
    }

    public function testABackgroundReadLeavesTheMessagesForTheUsersNextPage(): void
    {
        $this->client->request('GET', '/offline');
        $session = $this->client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $session->getFlashBag()->add('success', 'Message à lire une fois');
        $session->save();

        $crawler = $this->client->request('GET', '/', [], [], ['HTTP_X_MAISONNEE_COPIE' => '1']);
        self::assertSame('[]', $crawler->filter('#flash-messages')->attr('data-flashes'));
        $crawler = $this->client->request('GET', '/');
        self::assertStringContainsString('Message à lire une fois', (string) json_encode(json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array{account: string, build: string, groups: list<array{k: string, label: string}>, pages: list<array{u: string, g: string, v?: string}>, data: list<array{u: string, g: string, v?: string, c?: string}>, images: list<array{u: string, g: string}>, files: list<string>}
     */
    private function manifest(): array
    {
        $this->client->request('GET', '/offline/manifest', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, int> */
    private function rowCounts(EntityManagerInterface $entityManager): array
    {
        $counts = [];
        $connection = $entityManager->getConnection();
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            if (!in_array($table, ['sessions', 'messenger_messages'], true)) {
                $counts[$table] = (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $connection->quoteIdentifier($table));
            }
        }
        ksort($counts);

        return $counts;
    }
}
