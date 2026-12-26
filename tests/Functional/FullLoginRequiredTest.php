<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\SecondStep;
use App\Security\SecondStepSubject;
use App\Service\BankSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Le panneau d'administration, l'enregistrement de la cle de synchronisation bancaire et la connexion a une banque
 * demandent le mot de passe (et le code) saisis dans cette session.
 *
 * Un utilisateur revenu par « Se souvenir de moi sur cet appareil » est renvoye a la connexion, puis ramene a la page.
 * Tout est invente.
 */
final class FullLoginRequiredTest extends WebTestCase
{
    private const PASSWORD = 'mot-de-passe-invente';

    private KernelBrowser $client;
    /** @var array{0: bool, 1: mixed, 2: bool, 3: mixed} */
    private array $before;

    protected function setUp(): void
    {
        $this->before = [array_key_exists('ADMIN_ACCOUNT', $_ENV), $_ENV['ADMIN_ACCOUNT'] ?? null, array_key_exists('ADMIN_ACCOUNT', $_SERVER), $_SERVER['ADMIN_ACCOUNT'] ?? null];
        $_ENV['ADMIN_ACCOUNT'] = $_SERVER['ADMIN_ACCOUNT'] = 'chef';
        $this->client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        foreach (['lea', 'chef'] as $username) {
            $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setEmailVerified(true);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
            $entityManager->persist($user);
        }
        $entityManager->flush();
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_ACCOUNT'], $_SERVER['ADMIN_ACCOUNT']);
        if ($this->before[0]) {
            $_ENV['ADMIN_ACCOUNT'] = $this->before[1];
        }
        if ($this->before[2]) {
            $_SERVER['ADMIN_ACCOUNT'] = $this->before[3];
        }
        parent::tearDown();
    }

    public function testARememberedUserConfirmsTheirIdentityBeforeSavingTheKeyOrConnectingABank(): void
    {
        $this->password('lea', true);
        $this->remembered();

        $crawler = $this->client->request('GET', '/bank/sync');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action="/bank/sync/credential"]'), 'Pas de formulaire de cle sans mot de passe.');
        self::assertCount(1, $crawler->filter('a[href="/bank/sync/reconnect"]'));
        self::assertStringContainsString('Confirmer mon identité', $crawler->filter('a[href="/bank/sync/reconnect"]')->text());
        self::assertStringContainsString('Se souvenir de moi sur cet appareil', $crawler->filter('main')->text());

        // Un envoi direct (page restee ouverte) est renvoye a la connexion, et rien n'est enregistre.
        foreach (['/bank/sync/credential', '/bank/sync/connect'] as $path) {
            $this->client->request('POST', $path, ['application_id' => 'app-inventee', 'private_key' => 'cle', 'bank' => 'Banque', 'country' => 'FR']);
            $this->assertGoesToLogin($path);
        }
        self::assertNull(static::getContainer()->get(BankSyncService::class)->credential($this->user('lea')));

        // « Confirmer mon identité »: connexion, puis retour a l'ecran, cette fois avec le formulaire.
        $this->client->request('GET', '/bank/sync/reconnect');
        $this->assertGoesToLogin('/bank/sync/reconnect');
        $this->password('lea', false);
        self::assertStringEndsWith('/bank/sync/reconnect', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertResponseRedirects('/bank/sync');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action="/bank/sync/credential"]'));
        self::assertCount(0, $crawler->filter('a[href="/bank/sync/reconnect"]'));

        // Deja connecte par mot de passe: le bouton ramene directement a l'ecran.
        $this->client->request('GET', '/bank/sync/reconnect');
        self::assertResponseRedirects('/bank/sync');
    }

    public function testWithTheSecondStepTheCodeIsAskedTooThenBackToTheSyncPage(): void
    {
        $secondStep = static::getContainer()->get(SecondStep::class);
        $secret = $secondStep->newSecret();
        $backupCodes = $secondStep->enable($this->user('lea'), $secret);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        // Premiere connexion avec un code de secours (le code du moment servira a la seconde).
        $this->password('lea', true);
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($crawler->filter('form[action="/2fa_check"]')->form(), ['_auth_code' => $backupCodes[0]]);
        self::assertResponseRedirects();
        $this->remembered();

        $this->client->request('GET', '/bank/sync/reconnect');
        $this->assertGoesToLogin('/bank/sync/reconnect');
        $this->password('lea', false);
        $this->client->followRedirect();
        self::assertResponseRedirects('/2fa');
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form[action="/2fa_check"]')->form(), ['_auth_code' => $this->code($secret)]);
        self::assertStringEndsWith('/bank/sync/reconnect', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertResponseRedirects('/bank/sync');
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('form[action="/bank/sync/credential"]'));
    }

    public function testTheAdminPanelAsksForThePasswordAfterRememberMe(): void
    {
        $this->password('chef', true);
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $this->remembered();
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin');
        $this->assertGoesToLogin('/admin');
        $this->password('chef', false);
        self::assertStringEndsWith('/admin', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Un compte qui n'est pas administrateur reste refuse, meme connecte par mot de passe.
        $this->client->restart();
        $this->password('lea', false);
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }

    /** Session perdue, cookie « se souvenir de moi » garde: l'utilisateur est reconnu sans mot de passe. */
    private function remembered(): void
    {
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
    }

    private function assertGoesToLogin(string $path): void
    {
        self::assertResponseRedirects(null, null, $path);
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'), $path);
    }

    private function password(string $username, bool $remember): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $values = ['_username' => $username, '_password' => self::PASSWORD];
        $form = $crawler->filter('input[name="_username"]')->closest('form');
        self::assertInstanceOf(Crawler::class, $form);
        $loginForm = $form->form($values);
        if ($remember) {
            $loginForm['_remember_me']->setValue('on');
        }
        $this->client->submit($loginForm);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function user(string $username): User
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $user = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function code(string $secret): string
    {
        return static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser(new SecondStepSubject('lea', $secret))->now();
    }
}
