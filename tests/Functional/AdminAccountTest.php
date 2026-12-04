<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\AdminAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Statut administrateur d'un compte: il suit ADMIN_ACCOUNT a chaque connexion, dans les deux sens, et la
 * session ouverte porte tout de suite les bons roles. Tout est invente.
 */
final class AdminAccountTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    /** @var array{0: bool, 1: mixed, 2: bool, 3: mixed} */
    private array $before;

    protected function setUp(): void
    {
        $this->before = [array_key_exists('ADMIN_ACCOUNT', $_ENV), $_ENV['ADMIN_ACCOUNT'] ?? null, array_key_exists('ADMIN_ACCOUNT', $_SERVER), $_SERVER['ADMIN_ACCOUNT'] ?? null];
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

    public function testTheListIsReadAsWrittenCaseIncluded(): void
    {
        $admins = new AdminAccounts(' chef , second,,');
        self::assertSame(['chef', 'second'], $admins->logins());

        $chef = (new User())->setUsername('chef');
        self::assertSame('promoted', $admins->sync($chef));
        self::assertContains(AdminAccounts::ROLE, $chef->getRoles());
        self::assertNull($admins->sync($chef));

        // Une majuscule de difference: ce n'est pas le meme login.
        $other = (new User())->setUsername('Chef');
        self::assertNull($admins->sync($other));
        self::assertNotContains(AdminAccounts::ROLE, $other->getRoles());

        // Liste vide: aucun administrateur, et un ancien administrateur redevient un compte simple.
        $none = new AdminAccounts('');
        self::assertSame([], $none->logins());
        self::assertSame('demoted', $none->sync($chef));
        self::assertSame(['ROLE_USER'], $chef->getRoles());
    }

    public function testAListedAccountBecomesAdminWhenItLogsInAndTheOthersStaySimple(): void
    {
        $this->boot('chef, second');
        $this->user('chef', []);
        $this->user('simple', []);

        $this->login('chef');
        self::assertContains(AdminAccounts::ROLE, $this->fresh('chef')->getRoles());
        // La session n'est pas refermee a la page suivante pour cause de roles changes.
        $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();

        // Un autre visiteur: plus aucun cookie.
        $this->client->restart();
        $this->login('simple');
        self::assertSame(['ROLE_USER'], $this->fresh('simple')->getRoles());
        $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
    }

    public function testAnAdminNoLongerListedBecomesASimpleAccountAgainWhenItLogsIn(): void
    {
        $this->boot('');
        $this->user('ancien', [AdminAccounts::ROLE, 'ROLE_AUTRE']);

        $this->login('ancien');
        $roles = $this->fresh('ancien')->getRoles();
        self::assertNotContains(AdminAccounts::ROLE, $roles);
        // Un autre role du compte n'est pas touche.
        self::assertContains('ROLE_AUTRE', $roles);
        $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
    }

    /** Decision du 04/12/2026: l'identifiant d'un administrateur ne se prend ni a l'inscription ni en se renommant. */
    public function testAnAdministratorLoginIsTakenNeitherAtRegistrationNorByRenaming(): void
    {
        $open = [array_key_exists('REGISTRATION_OPEN', $_ENV), $_ENV['REGISTRATION_OPEN'] ?? null, array_key_exists('REGISTRATION_OPEN', $_SERVER), $_SERVER['REGISTRATION_OPEN'] ?? null];
        $_ENV['REGISTRATION_OPEN'] = $_SERVER['REGISTRATION_OPEN'] = '1';
        try {
            $this->boot('chef, second');
            $this->user('simple', []);
            $users = function (): array {
                $manager = static::getContainer()->get(EntityManagerInterface::class);
                $manager->clear();

                return array_map(static fn (User $user): string => (string) $user->getUsername(), $manager->getRepository(User::class)->findBy([], ['id' => 'ASC']));
            };

            $register = function (string $username): void {
                $crawler = $this->client->request('GET', '/register');
                self::assertResponseIsSuccessful();
                $form = $crawler->filter('form[name="registration_form"]')->form(['registration_form[username]' => $username, 'registration_form[plainPassword]' => 'mot-de-passe-invente', 'registration_form[agreeTerms]' => true]);
                $this->client->submit($form);
            };
            // Inscription sous l'identifiant d'un administrateur qui n'a pas encore de compte: refusee.
            $register('second');
            self::assertStringContainsString('Cet identifiant est réservé', (string) $this->client->getResponse()->getContent());
            self::assertSame(['simple'], $users());
            // Un autre identifiant passe (une majuscule de difference n'est pas le meme identifiant).
            $register('Second');
            self::assertResponseRedirects();
            self::assertSame(['simple', 'Second'], $users());

            // Se renommer en l'identifiant d'un administrateur: refuse, le compte garde son identifiant.
            $this->client->restart();
            $this->login('simple');
            $rename = function (string $username): void {
                $crawler = $this->client->request('GET', '/account');
                self::assertResponseIsSuccessful();
                $this->client->submit($crawler->filter('form[name="profile"]')->form(['profile[username]' => $username]));
            };
            $rename('chef');
            self::assertStringContainsString('Cet identifiant est réservé', (string) $this->client->getResponse()->getContent());
            self::assertSame(['simple', 'Second'], $users());
            $rename('simplement');
            self::assertResponseRedirects('/account');
            self::assertSame(['simplement', 'Second'], $users());

            // Un administrateur garde son identifiant quand il enregistre son profil.
            $this->user('chef', []);
            $this->client->restart();
            $this->login('chef');
            $rename('chef');
            self::assertResponseRedirects('/account');
            self::assertContains(AdminAccounts::ROLE, $this->fresh('chef')->getRoles());
        } finally {
            unset($_ENV['REGISTRATION_OPEN'], $_SERVER['REGISTRATION_OPEN']);
            if ($open[0]) {
                $_ENV['REGISTRATION_OPEN'] = $open[1];
            }
            if ($open[2]) {
                $_SERVER['REGISTRATION_OPEN'] = $open[3];
            }
        }
    }

    private function boot(string $adminAccount): void
    {
        $_ENV['ADMIN_ACCOUNT'] = $_SERVER['ADMIN_ACCOUNT'] = $adminAccount;
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    private function login(string $username): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('input[name="_username"]')->closest('form')->form(['_username' => $username, '_password' => 'mot-de-passe-invente']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function fresh(string $username): User
    {
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /** @param list<string> $roles */
    private function user(string $username, array $roles): void
    {
        $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setEmailVerified(true)->setRoles($roles);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'mot-de-passe-invente'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}
