<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Le lot « mise en ligne »: inscription fermee et comptes crees par commande, limite d'essais de mot de
 * passe, deconnexion a jeton, en-tetes de securite. Tout se joue en HTTP. Tout est invente.
 */
final class OnlineSecurityTest extends WebTestCase
{
    private const PASSWORD = 'mot-de-passe-invente';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    /** @var array<string, array{0: bool, 1: mixed, 2: bool, 3: mixed}> */
    private array $before = [];
    /** Adresse du visiteur, differente a chaque essai: les compteurs d'essais d'un passage ne genent pas le suivant. */
    private string $address;

    protected function setUp(): void
    {
        $this->before['REGISTRATION_OPEN'] = [array_key_exists('REGISTRATION_OPEN', $_ENV), $_ENV['REGISTRATION_OPEN'] ?? null, array_key_exists('REGISTRATION_OPEN', $_SERVER), $_SERVER['REGISTRATION_OPEN'] ?? null];
        $this->address = sprintf('10.%d.%d.%d', random_int(1, 250), random_int(1, 250), random_int(1, 250));
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => [$inEnv, $env, $inServer, $server]) {
            unset($_ENV[$name], $_SERVER[$name]);
            if ($inEnv) {
                $_ENV[$name] = $env;
            }
            if ($inServer) {
                $_SERVER[$name] = $server;
            }
        }
        parent::tearDown();
    }

    public function testRegistrationIsClosedUnlessTheSettingOpensItAndAccountsAreCreatedByCommand(): void
    {
        $this->boot('');
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/register"]'));
        $this->client->request('POST', '/register', ['registration_form' => ['username' => 'intrus', 'plainPassword' => self::PASSWORD, 'agreeTerms' => '1']]);
        self::assertResponseRedirects('/login');
        self::assertNull($this->entityManager->getRepository(User::class)->findOneBy(['username' => 'intrus']));

        // Le compte se cree depuis le serveur.
        $command = (new Application(static::$kernel))->find('app:user:create');
        $tester = new CommandTester($command);
        self::assertSame(1, $tester->execute(['username' => 'nouveau', '--password' => 'court'], ['interactive' => false]));
        self::assertSame(0, $tester->execute(['username' => 'nouveau', '--password' => self::PASSWORD, '--email' => 'nouveau@example.test'], ['interactive' => false]));
        self::assertSame(1, $tester->execute(['username' => 'nouveau', '--password' => self::PASSWORD], ['interactive' => false]), 'Un login deja pris est refuse.');
        $created = $this->fresh('nouveau');
        self::assertSame(['ROLE_USER'], $created->getRoles());
        self::assertNotSame(self::PASSWORD, $created->getPassword());
        $this->login('nouveau', self::PASSWORD);
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        // REGISTRATION_OPEN=1 rouvre l'ecran.
        static::ensureKernelShutdown();
        $_ENV['REGISTRATION_OPEN'] = $_SERVER['REGISTRATION_OPEN'] = '1';
        $client = static::createClient();
        $crawler = $client->request('GET', '/register');
        self::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/login');
        self::assertGreaterThan(0, $crawler->filter('a[href="/register"]')->count());
    }

    public function testTooManyWrongPasswordsLockTheLoginForAWhile(): void
    {
        $this->boot('');
        $this->user('prudent');
        $this->user('voisin');

        for ($try = 1; $try <= 5; ++$try) {
            $this->login('prudent', 'mauvais-' . $try);
            self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        }
        // Le bon mot de passe est refuse lui aussi tant que le delai court.
        $this->login('prudent', self::PASSWORD);
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        $crawler = $this->client->followRedirect();
        self::assertStringNotContainsString('Invalid credentials', $crawler->filter('form')->text());

        // Un autre compte, depuis la meme adresse, se connecte.
        $this->client->restart();
        $this->login('voisin', self::PASSWORD);
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testLogoutNeedsItsTokenAndPagesCarryTheSecurityHeaders(): void
    {
        $this->boot('');
        $this->user('sortant');
        $this->login('sortant', self::PASSWORD);

        $crawler = $this->client->request('GET', '/courses/settings', [], [], ['REMOTE_ADDR' => $this->address]);
        self::assertResponseIsSuccessful();
        $headers = $this->client->getResponse()->headers;
        $policy = (string) $headers->get('Content-Security-Policy');
        foreach (["default-src 'self'", "frame-ancestors 'none'", "object-src 'none'", "form-action 'self'", "base-uri 'self'"] as $directive) {
            self::assertStringContainsString($directive, $policy);
        }
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));

        // Un lien de deconnexion sans jeton (pose sur un autre site) ne deconnecte pas.
        $this->client->catchExceptions(true);
        $this->client->request('GET', '/logout');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();

        // Le lien de la page, lui, porte le jeton.
        $link = $crawler->filter('a[href^="/logout?"]');
        self::assertGreaterThan(0, $link->count());
        $this->client->request('GET', (string) $link->first()->attr('href'));
        self::assertResponseRedirects();
        $this->client->request('GET', '/courses/settings');
        self::assertResponseRedirects('/login');
    }

    private function boot(string $registrationOpen): void
    {
        $_ENV['REGISTRATION_OPEN'] = $_SERVER['REGISTRATION_OPEN'] = $registrationOpen;
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    private function login(string $username, string $password): void
    {
        $crawler = $this->client->request('GET', '/login', [], [], ['REMOTE_ADDR' => $this->address]);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('input[name="_username"]')->closest('form')->form(['_username' => $username, '_password' => $password]);
        $this->client->submit($form, [], ['REMOTE_ADDR' => $this->address]);
        self::assertResponseRedirects();
    }

    private function fresh(string $username): User
    {
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function user(string $username): void
    {
        $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setEmailVerified(true);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}
