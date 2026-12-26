<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\EventSubscriber\PeriodicSyncRememberSubscriber;
use App\Security\SecondStep;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * La relecture application fermee (Periodic Background Sync) et la session: l'appareil qui a « se souvenir de moi » le
 * voit repartir pour sa duree entiere a chaque relecture; rien d'autre ne change
 * (App\EventSubscriber\PeriodicSyncRememberSubscriber).
 *
 * Le declenchement lui-meme est joue dans tests/e2e/periodic-sync.spec.js. Tout est invente.
 */
final class PeriodicSyncSessionTest extends WebTestCase
{
    private const PASSWORD = 'mot-de-passe-invente';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        foreach (['lea', 'sam'] as $username) {
            $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setEmailVerified(true);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
            $entityManager->persist($user);
        }
        $entityManager->flush();
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testEachPeriodicReadStartsTheRememberMeCookieAgain(): void
    {
        $this->password('lea', true);
        $first = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($first);

        // Page ouverte: la liste est lue sans toucher au cookie.
        $this->manifest(false);
        self::assertResponseIsSuccessful();
        self::assertNull($this->remembered());

        sleep(1);
        $this->manifest(true);
        self::assertResponseIsSuccessful();
        $renewed = $this->remembered();
        self::assertNotNull($renewed);
        self::assertGreaterThan((int) $first->getExpiresTime(), $renewed->getExpiresTime());
        self::assertTrue($renewed->isHttpOnly());

        // Seulement pour la liste d'adresses: l'en-tete ailleurs ne fait rien.
        $this->client->request('GET', '/account', [], [], $this->periodicHeaders());
        self::assertNull($this->remembered());
    }

    public function testAfterTheSessionIsGoneThePeriodicReadGoesOnWithoutGivingFullAccess(): void
    {
        $this->password('lea', true);
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->manifest(true);
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->remembered());

        // La session ainsi recreee reste « se souvenir de moi »: le mot de passe est toujours demande.
        $this->client->request('GET', '/bank/sync/reconnect');
        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testWithoutRememberMeNothingChanges(): void
    {
        $this->password('lea', false);
        $this->manifest(true);
        self::assertResponseIsSuccessful();
        self::assertNull($this->remembered());
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));

        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->manifest(true);
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->remembered());
    }

    /** Sa reponse peut arriver apres la reconnexion: elle n'efface pas le cookie de la nouvelle session. */
    public function testABackgroundRequestOfAnExpiredSessionLeavesTheSessionCookieAlone(): void
    {
        $cookies = function (string $url, array $headers, bool $expired = true): array {
            $this->client->getCookieJar()->clear();
            if ($expired) {
                $this->client->getCookieJar()->set(new Cookie('MOCKSESSID', 'session-perimee'));
            }
            $this->client->request('GET', $url, [], [], $headers);

            return array_map(static fn (HttpCookie $cookie): string => $cookie->getName(), $this->client->getResponse()->headers->getCookies());
        };
        foreach (['/offline/ping', '/offline/manifest', '/courses/shop/token'] as $url) {
            self::assertNotContains('MOCKSESSID', $cookies($url, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), $url);
            self::assertResponseStatusCodeSame(401);
        }
        // Page demandee d'avance par le navigateur, ou relue pour la copie: elle n'ouvre pas non plus de session, qui
        // remplacerait celle du formulaire de connexion affiche (« Jeton CSRF invalide »).
        foreach ([['HTTP_SEC_PURPOSE' => 'prefetch'], ['HTTP_SEC_PURPOSE' => 'prefetch;prerender'], ['HTTP_X_MAISONNEE_COPIE' => '1']] as $headers) {
            self::assertNotContains('MOCKSESSID', $cookies('/courses/products', $headers, false), json_encode($headers));
            self::assertResponseStatusCodeSame(401);
        }
        // Une page ouverte directement mene toujours a la connexion.
        self::assertContains('MOCKSESSID', $cookies('/courses/products', [], false));
        self::assertResponseRedirects();
    }

    /**
     * Un cookie « se souvenir de moi » perime n'est efface que par une page affichee, jamais par une requete de fond.
     */
    public function testABackgroundRequestDoesNotEraseTheRememberMeCookie(): void
    {
        $erased = function (string $url, array $headers): bool {
            $this->client->getCookieJar()->clear();
            $this->client->getCookieJar()->set(new Cookie('REMEMBERME', 'cookie-perime'));
            $this->client->request('GET', $url, [], [], $headers);

            return $this->remembered() !== null;
        };
        foreach ([['/offline/ping', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']], ['/search/index', ['HTTP_ACCEPT' => 'application/json']], ['/courses/products', ['HTTP_SEC_PURPOSE' => 'prefetch']], ['/courses/products', ['HTTP_X_MAISONNEE_COPIE' => '1']]] as [$url, $headers]) {
            self::assertFalse($erased($url, $headers), $url . json_encode($headers));
            self::assertResponseStatusCodeSame(401);
        }
        self::assertTrue($erased('/courses/products', []));
    }

    /**
     * Une relecture de fond arrivee entre la page demandee et le mot de passe ne change pas la page ou la connexion
     * ramene.
     */
    public function testSigningInLeadsToThePageTheUserAskedForNotToABackgroundRead(): void
    {
        $reads = ['/courses/products' => ['HTTP_X_MAISONNEE_COPIE' => '1'], '/courses/analytics' => ['HTTP_SEC_PURPOSE' => 'prefetch'], '/search/index' => ['HTTP_ACCEPT' => 'application/json'], '/offline/manifest' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
            // Contenu d'une page: image, piece jointe, cadre, script.
            '/courses/pictures/01ARZ3NDEKTSV4RRFFQ69G5FAV' => ['HTTP_SEC_FETCH_DEST' => 'image'], '/courses/receipts/01ARZ3NDEKTSV4RRFFQ69G5FAV/image/0' => ['HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_ACCEPT' => 'image/avif,*/*;q=0.8'], '/bank/transactions' => ['HTTP_SEC_FETCH_DEST' => 'iframe'], '/nanny' => ['HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_SEC_FETCH_MODE' => 'cors'],
        ];
        foreach ($reads as $url => $headers) {
            $this->client->restart();
            $this->client->request('GET', '/bank');
            $this->client->request('GET', $url, [], [], $headers);
            self::assertResponseStatusCodeSame(401);
            $this->password('lea', false);
            self::assertSame('/bank', parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_PATH), $url);
        }
        // Sans page demandee: l'accueil, jamais la lecture de fond.
        $this->client->restart();
        $this->client->request('GET', '/login');
        $this->client->request('GET', '/search/index', [], [], $reads['/search/index']);
        $this->password('lea', false);
        self::assertSame('/', parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_PATH));

        // Une page ouverte par l'utilisateur est retenue, aussi quand le service worker la demande pour lui
        // (public/sw.js, display).
        foreach ([['HTTP_SEC_FETCH_DEST' => 'document'], ['HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_SEC_FETCH_MODE' => 'navigate'], ['HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_X_MAISONNEE_PAGE' => '1']] as $headers) {
            $this->client->restart();
            $this->client->request('GET', '/bank/transactions', [], [], $headers + ['HTTP_ACCEPT' => 'text/html,*/*;q=0.8']);
            self::assertResponseRedirects();
            $this->password('lea', false);
            self::assertSame('/bank/transactions', parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_PATH), json_encode($headers));
        }

        // Entre le mot de passe et le code de la seconde etape, de meme.
        $secondStep = static::getContainer()->get(SecondStep::class);
        $secret = $secondStep->newSecret();
        $secondStep->enable($this->user('lea'), $secret);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        foreach ($reads as $url => $headers) {
            $this->client->restart();
            $this->password('lea', false);
            $this->client->request('GET', '/bank');
            self::assertResponseRedirects('/2fa');
            $this->client->request('GET', $url, [], [], $headers);
            self::assertResponseStatusCodeSame(401);
            self::assertSame('/bank', parse_url((string) $this->client->getRequest()->getSession()->get('_security.main.target_path'), PHP_URL_PATH), $url);
        }
    }

    /**
     * Le navigateur oublie son cache (pages, photos) a la deconnexion, a chaque connexion et a la suppression du
     * compte.
     */
    public function testTheBrowserCacheIsClearedWhenAnAccountLeavesOrArrives(): void
    {
        $cleared = fn (): ?string => $this->client->getResponse()->headers->get('Clear-Site-Data');
        $this->password('lea', true);
        self::assertSame('"cache"', $cleared());
        $crawler = $this->client->request('GET', '/account');
        self::assertNull($cleared());
        $this->client->click($crawler->filter('a[href*="/logout"]')->link());
        self::assertResponseRedirects();
        self::assertSame('"cache"', $cleared());

        $this->password('sam', false);
        $crawler = $this->client->request('GET', '/account');
        $this->client->submit($crawler->filter('form[data-pwa-purge]')->form(), ['delete_account[currentPassword]' => 'pas-le-bon']);
        self::assertNull($cleared());
        $crawler = $this->client->request('GET', '/account');
        $this->client->submit($crawler->filter('form[data-pwa-purge]')->form(), ['delete_account[currentPassword]' => self::PASSWORD]);
        self::assertResponseRedirects();
        self::assertSame('"cache"', $cleared());
    }

    /**
     * Suppression du compte demandee par le script de la page: la reponse dit si elle est faite, et il n'efface
     * l'appareil qu'alors.
     */
    public function testTheScriptOfThePageIsToldWhetherTheAccountIsDeleted(): void
    {
        $this->password('lea', false);
        $send = function (string $password): array {
            $form = $this->client->request('GET', '/account')->filter('form[data-pwa-purge]')->form(['delete_account[currentPassword]' => $password]);
            $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

            return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
        };
        self::assertSame(['deleted' => false, 'message' => 'Mot de passe actuel incorrect.'], $send('pas-le-bon'));
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->client->getResponse()->headers->get('Clear-Site-Data'));
        self::assertSame(['deleted' => true, 'redirect' => '/'], $send(self::PASSWORD));
        self::assertResponseIsSuccessful();
        self::assertSame('"cache"', $this->client->getResponse()->headers->get('Clear-Site-Data'));
        // La session est close: la page demande de se connecter.
        $this->client->request('GET', '/account');
        self::assertResponseRedirects();
    }

    public function testTheSecondStepIsNeverSkipped(): void
    {
        // Cookie pose avant l'activation de la seconde etape: il ne vaut plus.
        $this->password('lea', true);
        $secondStep = static::getContainer()->get(SecondStep::class);
        $secondStep->enable($this->user('lea'), $secondStep->newSecret());
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->manifest(true);
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->remembered()?->getValue());

        // Mot de passe donne mais pas le code: ni liste, ni cookie.
        $this->client->restart();
        $this->password('lea', true);
        $this->manifest(true);
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->remembered());
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testTheCookieOfAnotherAccountIsNotRenewed(): void
    {
        $this->password('lea', true);
        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);
        $this->client->restart();
        $this->password('sam', false);
        $this->client->getCookieJar()->set(new Cookie('REMEMBERME', $cookie->getValue()));

        $this->manifest(true);
        self::assertResponseIsSuccessful();
        self::assertNull($this->remembered());
    }

    public function testTheWorkerAndTheScreensAgreeOnTheNames(): void
    {
        $root = dirname(__DIR__, 2);
        $worker = (string) file_get_contents($root . '/public/sw.js');
        self::assertStringContainsString("const PERIODIC_HEADER = '" . PeriodicSyncRememberSubscriber::HEADER . "';", $worker);
        self::assertStringContainsString("addEventListener('periodicsync'", $worker);
        self::assertSame(1, preg_match("#^const PERIODIC_TAG = '([^']+)';#m", $worker, $tag));
        foreach (['pwa_controller', 'offline_page_controller'] as $controller) {
            self::assertStringContainsString("const PERIODIC_TAG = '" . $tag[1] . "';", (string) file_get_contents($root . '/assets/controllers/' . $controller . '.js'), $controller);
        }

        $this->password('lea', false);
        $crawler = $this->client->request('GET', '/offline');
        $line = $crawler->filter('[data-offline-page-target="periodic"]');
        self::assertCount(1, $line);
        self::assertSame('0', $line->attr('data-remembered'));
    }

    /** @return array<string, string> */
    private function periodicHeaders(): array
    {
        return ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_MAISONNEE_PERIODIQUE' => '1'];
    }

    private function manifest(bool $periodic): void
    {
        $this->client->request('GET', '/offline/manifest', [], [], $periodic ? $this->periodicHeaders() : ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    /** Le cookie « se souvenir de moi » pose par la derniere reponse, ou null. */
    private function remembered(): ?HttpCookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME') {
                return $cookie;
            }
        }

        return null;
    }

    private function password(string $username, bool $remember): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('input[name="_username"]')->closest('form');
        self::assertInstanceOf(Crawler::class, $form);
        $loginForm = $form->form(['_username' => $username, '_password' => self::PASSWORD]);
        if ($remember) {
            $loginForm['_remember_me']->setValue('on');
        }
        $this->client->submit($loginForm);
        self::assertResponseRedirects();
    }

    private function user(string $username): User
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $user = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
