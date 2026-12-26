<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\User;
use App\Security\SecondStep;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Un secret envoye dans un formulaire refuse (mot de passe, code, code de secours, cle, jeton) n'apparait nulle part dans
 * les pages rendues ensuite: ni attribut, ni champ, ni script. Tout est invente.
 */
final class SecretsNeverRedisplayedTest extends WebTestCase
{
    private const PASSWORD = 'mot-de-passe-juste-invente';
    private const WRONG = 'Secret-tape-7f3a9c';
    private const NEW = 'Nouveau-secret-51be20';
    private const CODE = '804613';
    private const BACKUP = 'QZWXK-7HVNR';
    private const TOKEN = 'jeton-invente-2c9d41';
    private const KEY = "-----BEGIN PRIVATE KEY-----\nTUlJRXZnSUJBREFOQmdrcWhraUc5\n-----END PRIVATE KEY-----";
    private const API = 'sk-ant-invente-api03-Zx81Lm';

    private KernelBrowser $client;
    /** @var array{0: bool, 1: mixed, 2: bool, 3: mixed} */
    private array $before;

    /** @var list<string> */
    private array $leaks = [];

    /** @var list<string> attribut « data-refused-form » de chaque page rendue par un envoi */
    private array $carried = [];

    protected function setUp(): void
    {
        $this->before = [array_key_exists('REGISTRATION_OPEN', $_ENV), $_ENV['REGISTRATION_OPEN'] ?? null, array_key_exists('REGISTRATION_OPEN', $_SERVER), $_SERVER['REGISTRATION_OPEN'] ?? null];
        $_ENV['REGISTRATION_OPEN'] = $_SERVER['REGISTRATION_OPEN'] = '1';
        $this->client = static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $user = (new User())->setUsername('lea')->setEmail('lea@example.test')->setEmailVerified(true);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $manager->persist($user);
        $manager->persist((new BankAccount())->setUser($user)->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT));
        $manager->flush();
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function tearDown(): void
    {
        unset($_ENV['REGISTRATION_OPEN'], $_SERVER['REGISTRATION_OPEN']);
        if ($this->before[0]) {
            $_ENV['REGISTRATION_OPEN'] = $this->before[1];
        }
        if ($this->before[2]) {
            $_SERVER['REGISTRATION_OPEN'] = $this->before[3];
        }
        if (getenv('CARRIED_OUTPUT')) {
            file_put_contents((string) getenv('CARRIED_OUTPUT'), $this->getName() . "\n" . implode("\n", $this->carried) . "\n", FILE_APPEND);
        }
        parent::tearDown();
    }

    public function testSigningInAndTheSecondStep(): void
    {
        $this->refused('/login', 'input[name="_username"]', ['_username' => 'lea', '_password' => self::WRONG], 'connexion');

        $this->enable();
        $this->signIn();
        foreach ([self::CODE, self::BACKUP] as $code) {
            $this->refused('/2fa', 'input[name="_auth_code"]', ['_auth_code' => $code], 'code de connexion');
        }
        $this->finish();
    }

    public function testRegistration(): void
    {
        $fields = ['registration_form[username]' => 'nouveau', 'registration_form[email]' => 'nouveau@example.test'];
        $this->refused('/register', 'form[name="registration_form"] input', $fields + ['registration_form[plainPassword]' => self::NEW], 'création, conditions non acceptées');
        $this->refused('/register', 'form[name="registration_form"] input', $fields + ['registration_form[plainPassword]' => self::NEW, 'registration_form[agreeTerms]' => '1', 'registration_form[_token]' => self::TOKEN], 'création, jeton refusé');
        self::assertSame(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->count([]));
        $this->finish();
    }

    public function testTheAccountPage(): void
    {
        $this->signIn();
        $password = 'form[action="/account/password"] input';
        $names = ['change_password[currentPassword]', 'change_password[newPassword][first]', 'change_password[newPassword][second]'];
        $this->refused('/account', $password, array_combine($names, [self::WRONG, self::NEW, self::NEW]), 'mot de passe, actuel faux');
        $this->refused('/account', $password, array_combine($names, [self::PASSWORD, self::NEW, self::NEW . 'x']), 'mot de passe, confirmation différente', [self::PASSWORD]);
        $this->refused('/account', $password, array_combine($names, [self::PASSWORD, self::NEW, self::NEW]) + ['change_password[_token]' => self::TOKEN], 'mot de passe, jeton refusé', [self::PASSWORD]);
        $this->refused('/account', 'form[action="/account/delete"] input', ['delete_account[currentPassword]' => self::WRONG], 'suppression, mot de passe faux');
        $this->refused('/account', 'form[action="/account/delete"] input', ['delete_account[currentPassword]' => self::PASSWORD, 'delete_account[_token]' => self::TOKEN], 'suppression, jeton refusé', [self::PASSWORD]);
        self::assertSame(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->count([]));

        // Activation de la seconde etape, puis codes et retrait.
        $this->client->submit($this->client->request('GET', '/account')->filter('form[action="/account/second-step/start"]')->form());
        $enable = 'form[action="/account/second-step/enable"] input';
        $this->refused('/account/second-step/setup', $enable, ['password' => self::WRONG, 'code' => self::CODE], 'activation, mot de passe faux');
        $this->refused('/account/second-step/setup', $enable, ['password' => self::PASSWORD, 'code' => self::CODE], 'activation, code faux', [self::PASSWORD]);
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->enable();
        foreach (['/account/second-step/codes', '/account/second-step/disable'] as $action) {
            $this->refused('/account', 'form[action="' . $action . '"] input', ['password' => self::WRONG, 'code' => self::BACKUP], $action . ', mot de passe faux');
            $this->refused('/account', 'form[action="' . $action . '"] input', ['password' => self::PASSWORD, 'code' => self::BACKUP], $action . ', code de secours faux', [self::PASSWORD]);
        }
        $this->finish();
    }

    public function testKeysAndTokens(): void
    {
        $this->signIn();
        $sync = 'form[action="/bank/sync/credential"] textarea[name="private_key"]';
        $this->refused('/bank/sync', $sync, ['application_id' => 'app-inventee', 'private_key' => self::KEY], 'clé de la banque refusée');
        $this->refused('/bank/sync', $sync, ['application_id' => 'app-inventee', 'private_key' => self::KEY, '_token' => self::TOKEN], 'clé de la banque, jeton refusé');
        // Envoi coupe: une page est rendue a l'adresse meme de l'envoi.
        $this->refused('/bank/sync', $sync, ['application_id' => 'app-inventee', 'private_key' => self::KEY], 'clé de la banque, envoi coupé', [], ['_form_start' => '1']);

        // La cle de Claude n'est demandee par aucun ecran: elle est dans les reglages du serveur.
        $settings = $this->client->request('GET', '/courses/settings');
        self::assertCount(0, $settings->filter('input[type="password"], input[name*="key"], input[name*="Key"], textarea'));
        // Champs inconnus, dans un formulaire refuse dont la page est rendue sans redirection.
        $unknown = ['_token' => self::TOKEN, 'claude_key' => self::API, 'private_key' => self::KEY, 'secret' => self::NEW, 'pin' => self::CODE, 'recovery' => self::BACKUP, 'pattern' => 'Texte gardé'];
        $this->refused('/courses/settings', 'form input[name="priceMaxAgeDays"]', ['priceMaxAgeDays' => '1'], 'réglages', [], array_diff_key($unknown, ['_token' => 1]));
        $page = $this->refused('/bank/category-rules', 'form input[name="pattern"]', ['pattern' => 'Texte gardé', 'minimum_amount' => 'douze'], 'règle refusée', [], array_diff_key($unknown, ['_token' => 1]));
        self::assertSame('Texte gardé', $page->filter('input[name="pattern"]')->attr('value'), 'Le texte tapé dans un champ visible reste.');
        $this->finish();
    }

    /**
     * Remplit le formulaire d'une page, l'envoie, suit les redirections et cherche chaque secret dans chaque page.
     *
     * @param array<string, string> $typed
     * @param list<string>          $more  autres secrets envoyes
     * @param array<string, string> $extra champs que le formulaire n'a pas
     */
    private function refused(string $url, string $field, array $typed, string $what, array $more = [], array $extra = []): Crawler
    {
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($what);
        $form = $page->filter($field)->first()->closest('form')?->form() ?? self::fail($what);
        $pairs = [];
        foreach ($typed + $form->getValues() as $name => $value) {
            $pairs[] = rawurlencode($name) . '=' . rawurlencode((string) $value);
        }
        parse_str(implode('&', $pairs), $values);
        $page = $this->client->request('POST', $form->getUri(), $extra + $values);
        for ($step = 0; ; ++$step) {
            $response = $this->client->getResponse();
            self::assertLessThan(500, $response->getStatusCode(), $what);
            $content = html_entity_decode((string) $response->getContent(), ENT_QUOTES | ENT_HTML5) . rawurldecode((string) $response->headers->get('Location'));
            $attribute = $page->filter('#contenu[data-refused-form]');
            if ($attribute->count() > 0) {
                // L'adresse et une liste de noms, rien d'autre.
                $kept = json_decode((string) $attribute->attr('data-refused-form'), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(['path', 'names'], array_keys($kept));
                self::assertTrue(array_is_list($kept['names']), $what);
                self::assertSame([], array_diff($kept['names'], array_keys($extra + $values)));
                $this->carried[] = $what . ' (' . $response->getStatusCode() . '): ' . $attribute->attr('data-refused-form');
            } else {
                $this->carried[] = $what . ' (' . $response->getStatusCode() . '): sans attribut';
            }
            foreach ([self::WRONG, self::NEW, self::CODE, self::BACKUP, self::TOKEN, self::API, 'TUlJRXZnSUJBREFOQmdrcWhraUc5', ...$more] as $secret) {
                if (str_contains($content, $secret)) {
                    $this->leaks[] = $what . ' (' . $response->getStatusCode() . '): ' . $secret;
                }
            }
            if (!$response->isRedirection() || $step > 3) {
                return $page;
            }
            $page = $this->client->followRedirect();
        }
    }

    private function finish(): void
    {
        self::assertSame([], $this->leaks);
    }

    private function signIn(): void
    {
        $form = $this->client->request('GET', '/login')->filter('input[name="_username"]')->closest('form')?->form() ?? self::fail('connexion');
        $this->client->submit($form, ['_username' => 'lea', '_password' => self::PASSWORD]);
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function enable(): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        $step = static::getContainer()->get(SecondStep::class);
        $step->enable($manager->getRepository(User::class)->findOneBy(['username' => 'lea']) ?? self::fail('compte'), $step->newSecret());
        $manager->flush();
    }
}
