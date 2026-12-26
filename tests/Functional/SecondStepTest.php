<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\SecondStep;
use App\Security\SecondStepSubject;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Seconde etape de connexion: activation dans le compte (QR code, mot de passe, premier code), code demande apres le
 * mot de passe mais pas au retour par « se souvenir de moi », codes de secours a usage unique, code deja servi refuse,
 * limite d'essais, retrait par l'utilisateur, par l'administrateur et par la commande.
 *
 * Tout est invente.
 */
final class SecondStepTest extends WebTestCase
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
        $this->forget();
        foreach (['lea', 'chef'] as $username) {
            $this->secondStep()->clearFailures($this->user($username));
        }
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

    public function testItIsTurnedOnFromTheAccountWithThePasswordAndAFirstCode(): void
    {
        $this->password('lea');
        $crawler = $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Non activée', $crawler->filter('#seconde-etape')->text());

        // Le secret est prepare dans la session: rien n'est encore active.
        $this->client->submit($crawler->filter('#seconde-etape form')->form());
        self::assertResponseRedirects('/account/second-step/setup');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertCount(1, $crawler->filter('[role="img"] svg'));
        $secret = str_replace(' ', '', trim($crawler->filter('p.font-mono')->text()));
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32,}$/', $secret);
        self::assertFalse($this->secondStep()->isEnabled($this->user('lea')));

        // Mauvais mot de passe, puis mauvais code: toujours pas activee.
        $form = static fn (Crawler $page) => $page->filter('form[action="/account/second-step/enable"]')->form();
        $this->client->submit($form($crawler), ['password' => 'pas-le-bon', 'code' => $this->code($secret)]);
        self::assertResponseRedirects('/account/second-step/setup');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Mot de passe incorrect', $this->flashes($crawler));
        $this->client->submit($form($crawler), ['password' => self::PASSWORD, 'code' => $this->wrong($secret)]);
        self::assertResponseRedirects('/account/second-step/setup');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Ce code n\'est pas le bon', $this->flashes($crawler));
        self::assertFalse($this->secondStep()->isEnabled($this->user('lea')));

        // Mot de passe et code justes: activee, et les dix codes de secours sont montres une seule fois.
        $this->client->submit($form($crawler), ['password' => self::PASSWORD, 'code' => $this->code($secret)]);
        self::assertResponseRedirects('/account/second-step/codes');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $codes = $crawler->filter('ul[aria-label="Codes de secours"] li')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $code);
        }
        $this->client->request('GET', '/account/second-step/codes');
        self::assertResponseRedirects('/account');

        // Dans la base: le secret est chiffre, et des codes de secours il n'y a que des empreintes.
        $row = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAssociative('SELECT totp_secret, backup_codes FROM user WHERE username = ?', ['lea']);
        self::assertStringStartsWith('v1:', (string) $row['totp_secret']);
        self::assertStringNotContainsString($secret, (string) $row['totp_secret']);
        $hashes = json_decode((string) $row['backup_codes'], true);
        self::assertCount(10, $hashes);
        foreach ($hashes as $hash) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        }
        foreach ($codes as $code) {
            self::assertStringNotContainsString($code, (string) $row['backup_codes']);
            self::assertStringNotContainsString(str_replace('-', '', $code), (string) $row['backup_codes']);
        }
        $crawler = $this->client->request('GET', '/account');
        self::assertStringContainsString('Activée', $crawler->filter('#seconde-etape')->text());
        self::assertStringContainsString('Codes de secours encore utilisables : 10 sur 10', $crawler->filter('#seconde-etape')->text());
        // La session en cours reste ouverte: le code ne sera demande qu'a la prochaine connexion par mot de passe.
        $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
    }

    public function testTheCodeIsAskedAfterThePasswordButNotWhenRememberMeBringsTheUserBack(): void
    {
        [$secret] = $this->enable('lea');

        // Mot de passe juste: pas encore entre. Toute page renvoie a l'ecran du code.
        $this->password('lea');
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
        self::assertNull($this->user('lea')->getLastLoginAt());
        foreach (['/courses/settings', '/account', '/', '/admin'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/2fa', null, $path);
        }
        // Une requete de fond recoit un 401 en JSON, pas la page du code.
        $this->client->xmlHttpRequest('GET', '/courses/settings');
        self::assertResponseStatusCodeSame(401);
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['sessionExpired']);

        // L'ecran du code: ni menu, ni identite, ni cloche.
        $crawler = $this->client->request('GET', '/2fa');
        self::assertResponseIsSuccessful();
        // Pas encore connecte: la page ne porte pas la marque « rendue pour un utilisateur connecte » (le service
        // worker n'en garde rien, et n'en conclut pas que ce compte est la).
        self::assertFalse($this->client->getResponse()->headers->has(\App\EventSubscriber\OfflineCopySubscriber::HEADER));
        self::assertStringContainsString('Seconde étape', $crawler->filter('h1')->text());
        self::assertCount(0, $crawler->filter('a[href="/account"], a[href="/notifications"]'));

        // Code faux: retour a l'ecran du code.
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->wrong($secret)]);
        self::assertResponseRedirects('/2fa');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Ce code n\'est pas le bon', $crawler->filter('[role="alert"]')->text());
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/2fa');

        // Sans le jeton du formulaire, meme un code juste est refuse.
        $this->client->request('POST', '/2fa_check', ['_auth_code' => $this->code($secret)]);
        self::assertResponseRedirects('/2fa');
        $crawler = $this->client->followRedirect();
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/2fa');

        // Code juste: entre, a la page demandee; « se souvenir de moi » n'est pose qu'a ce moment.
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->code($secret)]);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/2fa', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        self::assertNotNull($this->user('lea')->getLastLoginAt());
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        // L'ecran du code n'existe plus une fois entre.
        $this->client->request('GET', '/2fa');
        self::assertResponseStatusCodeSame(403);

        // Session perdue, cookie « se souvenir de moi » garde: retour sans mot de passe et sans code.
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSame('lea', trim($this->client->getCrawler()->filter('#seconde-etape')->count() > 0 ? 'lea' : ''));

        // Deconnexion puis nouveau mot de passe: le code est redemande, et celui qui vient de servir est refuse.
        $this->client->restart();
        $this->password('lea');
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->code($secret)]);
        self::assertResponseRedirects('/2fa');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('vient déjà de servir', $crawler->filter('[role="alert"]')->text());
        // Abandon possible: retour a la connexion.
        $this->client->request('GET', (string) $crawler->selectLink('Annuler et revenir à la connexion')->attr('href'));
        self::assertResponseRedirects();
        $this->client->request('GET', '/account');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        // Un compte sans seconde etape entre avec son seul mot de passe.
        $this->client->restart();
        $this->password('chef');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
    }

    /** Le cookie « se souvenir de moi » n'est pose que si la case est cochee. */
    public function testRememberMeCookieOnlyWhenTheBoxIsTicked(): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('input[name="_username"]')->closest('form')->form(['_username' => 'chef', '_password' => self::PASSWORD]));
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));

        $this->client->restart();
        $this->password('chef');
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    /** Activer ou retirer la seconde etape rend caducs les cookies « se souvenir de moi ». */
    public function testRememberMeCookiesStopWorkingWhenTheSecondStepIsTurnedOnOrOff(): void
    {
        $toLogin = function (): void {
            $this->client->getCookieJar()->expire('MOCKSESSID');
            $this->client->request('GET', '/account');
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        };
        // Sans seconde etape: le cookie pose a la connexion ramene le compte sans mot de passe.
        $this->password('lea');
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();

        // La seconde etape est activee: ce cookie ne vaut plus rien, il faut le mot de passe puis le code.
        [$secret] = $this->enable('lea');
        $toLogin();

        // Connexion complete: nouveau cookie, qui tombe a son tour quand la seconde etape est retiree.
        $this->client->restart();
        $this->password('lea');
        $this->client->submit($this->codeForm($this->client->request('GET', '/2fa')), ['_auth_code' => $this->code($secret)]);
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->getCookieJar()->expire('MOCKSESSID');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        $this->secondStep()->disable($this->user('lea'));
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $toLogin();
    }

    public function testABackupCodeWorksOnceAndWrongCodesAreCounted(): void
    {
        [$secret, $codes] = $this->enable('lea');

        // Un code de secours remplace le code a six chiffres (tape sans tiret et en minuscules), une seule fois.
        $this->password('lea');
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => strtolower(str_replace('-', '', $codes[0]))]);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/2fa', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(9, $this->secondStep()->backupCodesLeft($this->user('lea')));
        $this->client->restart();
        $this->password('lea');
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => $codes[0]]);
        self::assertResponseRedirects('/2fa');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Ce code n\'est pas le bon', $crawler->filter('[role="alert"]')->text());

        // Cinq codes faux pour ce compte (celui-ci compris): plus aucun code n'est examine, meme juste.
        for ($i = 0; $i < 4; ++$i) {
            $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->wrong($secret)]);
            self::assertResponseRedirects('/2fa');
            $crawler = $this->client->followRedirect();
        }
        self::assertGreaterThan(0, $this->secondStep()->blockedMinutes($this->user('lea')));
        foreach ([$this->code($secret), $codes[1]] as $good) {
            $this->client->submit($this->codeForm($crawler), ['_auth_code' => $good]);
            self::assertResponseRedirects('/2fa');
            $crawler = $this->client->followRedirect();
            self::assertStringContainsString('Trop de codes faux', $crawler->filter('[role="alert"]')->text());
        }
        self::assertSame(9, $this->secondStep()->backupCodesLeft($this->user('lea')));
        // De la meme adresse comme d'une autre, le mot de passe passe (depuis scheb/2fa-bundle 7.17, les codes ont leur
        // propre compte d'essais, qu'une connexion ne remet pas a zero), mais le compte reste ferme aux codes, meme
        // justes.
        foreach (['127.0.0.1', '203.0.113.9'] as $address) {
            $this->client->restart();
            $this->client->setServerParameter('REMOTE_ADDR', $address);
            $this->password('lea');
            $crawler = $this->client->request('GET', '/2fa');
            $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->code($secret)]);
            self::assertResponseRedirects('/2fa');
            self::assertStringContainsString('Trop de codes faux', $this->client->followRedirect()->filter('[role="alert"]')->text());
            self::assertGreaterThan(0, $this->secondStep()->blockedMinutes($this->user('lea')));
        }
        $this->client->request('GET', '/2fa');

        // Le delai passe (ici: compteur remis a zero), un code juste ouvre de nouveau et efface les essais.
        $this->secondStep()->clearFailures($this->user('lea'));
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->code($secret)]);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/2fa', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(0, $this->secondStep()->blockedMinutes($this->user('lea')));
    }

    /**
     * Cinq minutes au plus entre le mot de passe et le code (scheb/2fa-bundle 7.17): ensuite, le mot de passe est
     * redemande.
     */
    public function testTheCodeScreenExpiresAndThePasswordIsAskedAgain(): void
    {
        [$secret] = $this->enable('lea');
        try {
            foreach ([true, false] as $byOpeningTheScreen) {
                Clock::set(new NativeClock());
                $this->client->restart();
                $this->password('lea');
                $crawler = $this->client->request('GET', '/2fa');
                Clock::set(new MockClock('+4 minutes'));
                $this->client->request('GET', '/2fa');
                self::assertResponseIsSuccessful();
                Clock::set(new MockClock('+6 minutes'));
                if ($byOpeningTheScreen) {
                    $this->client->request('GET', '/2fa');
                } else {
                    $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->code($secret)]);
                }
                self::assertResponseRedirects();
                self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
                // La page de connexion dit pourquoi, une seule fois; une page demandee d'avance ne fait pas perdre la
                // phrase.
                $this->client->request('GET', '/login', [], [], ['HTTP_SEC_PURPOSE' => 'prefetch']);
                $login = $this->client->request('GET', '/login');
                self::assertSame('L\'écran du code est resté ouvert plus de 5 minutes : saisissez de nouveau votre mot de passe.', trim($login->filter('[data-code-expired]')->text()));
                self::assertCount(0, $login->filter('[role="alert"]'));
                self::assertCount(0, $this->client->request('GET', '/login')->filter('[data-code-expired]'));
                $this->client->request('GET', '/account');
                self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
            }
        } finally {
            Clock::set(new NativeClock());
        }
        // Une nouvelle connexion suffit.
        $this->password('lea');
        $this->client->submit($this->codeForm($this->client->request('GET', '/2fa')), ['_auth_code' => $this->code($secret)]);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/2fa', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheUserRenewsHisBackupCodesAndTurnsItOffWithHisPasswordAndAValidCode(): void
    {
        [$secret, $codes] = $this->enable('lea');
        $this->password('lea');
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($this->codeForm($crawler), ['_auth_code' => $this->code($secret)]);
        $crawler = $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        $renew = static fn (Crawler $page) => $page->filter('form[action="/account/second-step/codes"]')->form();
        $remove = static fn (Crawler $page) => $page->filter('form[action="/account/second-step/disable"]')->form();

        // Nouveaux codes: mot de passe et code valide exiges; les anciens ne valent plus rien.
        $this->client->submit($renew($crawler), ['password' => 'pas-le-bon', 'code' => $this->code($secret)]);
        self::assertResponseRedirects('/account');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Mot de passe incorrect : les codes de secours ne sont pas changés', $this->flashes($crawler));
        self::assertTrue($this->secondStep()->isBackupCode($this->user('lea'), $codes[0]));
        $this->client->submit($renew($crawler), ['password' => self::PASSWORD, 'code' => $this->code($secret)]);
        self::assertResponseRedirects('/account/second-step/codes');
        $crawler = $this->client->followRedirect();
        $fresh = $crawler->filter('ul[aria-label="Codes de secours"] li')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertCount(10, $fresh);
        self::assertSame([], array_intersect($fresh, $codes));
        self::assertFalse($this->secondStep()->isBackupCode($this->user('lea'), $codes[0]));
        self::assertTrue($this->secondStep()->isBackupCode($this->user('lea'), $fresh[0]));

        // Retrait: refuse sans le bon mot de passe ou sans code valide.
        $crawler = $this->client->request('GET', '/account');
        $this->client->submit($remove($crawler), ['password' => 'pas-le-bon', 'code' => $this->code($secret)]);
        self::assertResponseRedirects('/account');
        $this->client->submit($remove($crawler), ['password' => self::PASSWORD, 'code' => $this->wrong($secret)]);
        self::assertResponseRedirects('/account');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Ce code n\'est pas le bon : la seconde étape reste activée', $this->flashes($crawler));
        self::assertTrue($this->secondStep()->isEnabled($this->user('lea')));
        // Un code de secours est un code valide: il est alors consomme... et tout est efface avec le retrait.
        $this->client->submit($remove($crawler), ['password' => self::PASSWORD, 'code' => $fresh[0]]);
        self::assertResponseRedirects('/account');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Seconde étape de connexion retirée', $this->flashes($crawler));
        $row = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAssociative('SELECT totp_secret, backup_codes FROM user WHERE username = ?', ['lea']);
        self::assertSame([null, null], [$row['totp_secret'], $row['backup_codes']]);

        // Le mot de passe suffit de nouveau.
        $this->client->restart();
        $this->password('lea');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
    }

    /**
     * Le mot de passe redemande a un utilisateur connecte n'est pas essayable sans fin: cinq mots de passe
     * faux, et plus aucun n'est examine pendant un moment, meme le bon, sur tous les ecrans qui le redemandent.
     */
    public function testAPasswordAskedAgainIsNoLongerExaminedAfterFiveWrongTries(): void
    {
        $this->password('lea');
        $crawler = $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        $delete = static fn (Crawler $page) => $page->filter('form[name="delete_account"]')->form();
        for ($try = 1; $try <= 5; ++$try) {
            $crawler = $this->client->submit($delete($crawler), ['delete_account[currentPassword]' => 'pas-le-bon-' . $try]);
            self::assertStringContainsString('Mot de passe actuel incorrect', $crawler->filter('form[name="delete_account"]')->text(), 'essai ' . $try);
        }
        // Le sixieme essai porte le bon mot de passe: il n'est plus examine, le compte n'est pas supprime.
        $crawler = $this->client->submit($delete($crawler), ['delete_account[currentPassword]' => self::PASSWORD]);
        self::assertStringContainsString('Trop de mots de passe faux', $crawler->filter('form[name="delete_account"]')->text());
        $this->user('lea');

        // Le meme compteur vaut pour le changement de mot de passe...
        $crawler = $this->client->request('GET', '/account');
        $change = ['change_password[currentPassword]' => self::PASSWORD, 'change_password[newPassword][first]' => 'un-nouveau-mot-de-passe', 'change_password[newPassword][second]' => 'un-nouveau-mot-de-passe'];
        $crawler = $this->client->submit($crawler->filter('form[name="change_password"]')->form(), $change);
        self::assertStringContainsString('Trop de mots de passe faux', $crawler->filter('form[name="change_password"]')->text());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->user('lea'), self::PASSWORD));
        // ... et pour l'activation de la seconde etape.
        $this->client->submit($this->client->request('GET', '/account')->filter('form[action="/account/second-step/start"]')->form());
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form[action="/account/second-step/enable"]')->form(), ['password' => self::PASSWORD, 'code' => '000000']);
        self::assertStringContainsString('Trop de mots de passe faux', $this->flashes($this->client->followRedirect()));
        self::assertFalse($this->secondStep()->isEnabled($this->user('lea')));

        // Le delai passe (ici: les essais comptes sont oublies): le bon mot de passe est accepte de nouveau.
        static::getContainer()->get('cache.rate_limiter')->clear();
        $crawler = $this->client->request('GET', '/account');
        $this->client->submit($crawler->filter('form[name="change_password"]')->form(), $change);
        self::assertResponseRedirects('/account');
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->user('lea'), 'un-nouveau-mot-de-passe'));
    }

    public function testALostPhoneIsHandledByTheAdministratorOrFromTheServer(): void
    {
        $this->enable('lea');

        // Panneau d'administration: le bouton n'existe que pour un compte qui a active la seconde etape.
        $this->password('chef');
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('tbody tr')->reduce(static fn (Crawler $node): bool => str_starts_with(trim($node->filter('th')->text()), 'lea'));
        self::assertStringContainsString('active', $row->filter('td')->eq(3)->text());
        // Le compte est rendu deux fois (cartes sur telephone, tableau sur ordinateur).
        self::assertCount(1, $crawler->filter('table form[action$="/second-step-reset"]'));
        $this->client->submit($row->filter('form[action$="/second-step-reset"]')->form());
        self::assertResponseRedirects('/admin');
        self::assertFalse($this->secondStep()->isEnabled($this->user('lea')));
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('form[action$="/second-step-reset"]'));

        // Commande du serveur: meme effet; elle dit quand il n'y a rien a faire ou que le compte n'existe pas.
        $this->enable('lea');
        $command = new CommandTester((new Application(static::$kernel))->find('app:user:2fa-reset'));
        self::assertSame(0, $command->execute(['username' => 'lea']));
        self::assertStringContainsString('retirée pour « lea »', $command->getDisplay());
        self::assertFalse($this->secondStep()->isEnabled($this->user('lea')));
        self::assertSame(0, $command->execute(['username' => 'lea']));
        self::assertStringContainsString('rien à faire', $command->getDisplay());
        self::assertSame(1, $command->execute(['username' => 'personne']));

        $this->client->restart();
        $this->password('lea');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
    }

    private function secondStep(): SecondStep
    {
        return static::getContainer()->get(SecondStep::class);
    }

    /** Apres une page, les services sont neufs: le compte est relu a chaque fois. */
    private function user(string $username): User
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $user = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /**
     * Active la seconde etape sans passer par l'ecran.
     *
     * @return array{0: string, 1: list<string>} le secret et les codes de secours en clair
     */
    private function enable(string $username): array
    {
        $secret = $this->secondStep()->newSecret();
        $codes = $this->secondStep()->enable($this->user($username), $secret);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return [$secret, $codes];
    }

    /** Le code a six chiffres du moment. */
    private function code(string $secret): string
    {
        return static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser(new SecondStepSubject('lea', $secret))->now();
    }

    /** Un code a six chiffres qui n'est pas valable en ce moment (ni dans la tolerance d'horloge). */
    private function wrong(string $secret): string
    {
        $totp = static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser(new SecondStepSubject('lea', $secret));
        $valid = [$totp->at(time() - 45), $totp->at(time() - 15), $totp->at(time()), $totp->at(time() + 15), $totp->at(time() + 45)];
        for ($candidate = 0; ; ++$candidate) {
            $code = str_pad((string) $candidate, 6, '0', \STR_PAD_LEFT);
            if (!in_array($code, $valid, true)) {
                return $code;
            }
        }
    }

    /** Oublie les codes deja servis et les essais comptes (caches communs aux tests). */
    private function forget(): void
    {
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    /** Les messages de la page (lus par un script, ils sont poses dans un attribut). */
    private function flashes(Crawler $page): string
    {
        return implode(' | ', array_merge(...array_values(json_decode((string) $page->filter('#flash-messages')->attr('data-flashes'), true) ?: [[]])));
    }

    /** Premiere etape: identifiant et mot de passe. */
    private function password(string $username): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('input[name="_username"]')->closest('form')->form(['_username' => $username, '_password' => self::PASSWORD, '_remember_me' => true]));
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function codeForm(Crawler $page): \Symfony\Component\DomCrawler\Form
    {
        return $page->filter('form[action="/2fa_check"]')->form();
    }
}
