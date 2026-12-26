<?php

namespace App\Tests\Functional;

use App\Entity\CourseAiUsage;
use App\Entity\User;
use App\Repository\CourseAiUsageRepository;
use App\Service\Course\Ai\AnthropicProductClient;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiBudgetException;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiPricing;
use App\Service\Course\Ai\CourseAiReader;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Budget Claude d'un compte et panneau d'administration: un compte ordinaire reste ferme tant que son palier n'est pas
 * paye, le cout maximal de chaque demande est reserve et le palier n'est jamais depasse, le mois civil repart de zero,
 * l'administrateur a un garde-fou.
 *
 * Tout est invente, aucune demande ne sort.
 */
final class CourseAiBudgetTest extends WebTestCase
{
    private KernelBrowser $client;
    /** @var array{0: bool, 1: mixed, 2: bool, 3: mixed} */
    private array $before;

    protected function setUp(): void
    {
        $this->before = [array_key_exists('ADMIN_ACCOUNT', $_ENV), $_ENV['ADMIN_ACCOUNT'] ?? null, array_key_exists('ADMIN_ACCOUNT', $_SERVER), $_SERVER['ADMIN_ACCOUNT'] ?? null];
        $_ENV['ADMIN_ACCOUNT'] = $_SERVER['ADMIN_ACCOUNT'] = 'chef';
        FakeReceiptAiClient::$response = null;
        FakeReceiptAiClient::$calls = [];
        $this->client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        foreach (['chef', 'simple'] as $username) {
            $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setEmailVerified(true);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'mot-de-passe-invente'));
            $entityManager->persist($user);
        }
        $entityManager->flush();
    }

    protected function tearDown(): void
    {
        FakeReceiptAiClient::$response = null;
        FakeReceiptAiClient::$calls = [];
        unset($_ENV['ADMIN_ACCOUNT'], $_SERVER['ADMIN_ACCOUNT']);
        if ($this->before[0]) {
            $_ENV['ADMIN_ACCOUNT'] = $this->before[1];
        }
        if ($this->before[2]) {
            $_SERVER['ADMIN_ACCOUNT'] = $this->before[3];
        }
        parent::tearDown();
    }

    /**
     * Deux reservations du meme compte passent l'une apres l'autre; la seconde n'attend jamais sans fin, et rien n'est
     * lance.
     */
    public function testAReservationNeverWaitsWithoutEndBehindAnother(): void
    {
        $chef = $this->user('chef');
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($chef)->setAiPlanChosen(15)->setAiPlanPaid(15);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $factory = static::getContainer()->get(\Symfony\Component\Lock\LockFactory::class);
        $lock = $factory->createLock(\App\Service\Course\CourseQueue::lockName($this->connection(), 'course-ai-budget-' . $chef->getId()), 60);
        self::assertTrue($lock->acquire());
        $budget = new CourseAiBudget(static::getContainer()->get(\App\Repository\CourseSettingsRepository::class), $this->connection(), static::getContainer()->get(EntityManagerInterface::class), $factory, 0.92, 0.3);
        $start = microtime(true);
        try {
            $budget->reserve($chef, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 0.40);
            self::fail('La reservation ne devait pas passer pendant une autre.');
        } catch (CourseAiBudgetException $exception) {
            self::assertStringContainsString('celle-ci n\'a pas été lancée', $exception->getMessage());
        }
        self::assertLessThan(3.0, microtime(true) - $start);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_ai_usage'));
        $lock->release();
        self::assertSame(CourseAiUsage::STATUS_RESERVED, $budget->reserve($chef, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 0.40)->getStatus());
    }

    public function testAnOrdinaryAccountStaysClosedUntilItsPlanIsMarkedPaidInTheAdminPanel(): void
    {
        // Sans palier: ferme, et une demande n'est pas lancee (le faux Claude ne recoit rien).
        $status = $this->budget()->status($this->user('simple'));
        self::assertSame([false, null, null, false, null, false], [$status['admin'], $status['chosen'], $status['paid'], $status['awaiting'], $status['limit'], $status['open']]);
        self::assertSame([['dollars' => 5, 'euros' => 4.6], ['dollars' => 10, 'euros' => 9.2], ['dollars' => 15, 'euros' => 13.8]], $status['plans']);
        FakeReceiptAiClient::$response = ['store_name' => 'Magasin', 'lines' => []];
        try {
            static::getContainer()->get(CourseAiReader::class)->read($this->user('simple'), null, self::ticket('PAIN 1,00'), null, '', '', CourseAiUsage::TRIGGER_MANUAL);
            self::fail('Sans palier paye, la lecture ne doit pas partir.');
        } catch (CourseAiBudgetException $exception) {
            self::assertStringContainsString('choisissez un palier', $exception->getMessage());
        }
        self::assertSame([], FakeReceiptAiClient::$calls);
        self::assertFalse(static::getContainer()->get(CourseAiReader::class)->canReadAutomatically($this->user('simple')));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_ai_usage'));

        // L'utilisateur choisit son palier dans les reglages: il attend d'etre paye, et reste ferme.
        $this->login('simple');
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Les fonctions de Claude sont fermées tant qu\'un palier n\'est pas choisi et payé', $crawler->filter('#budget-claude')->text());
        self::assertSame(['5', '10', '15'], $crawler->filter('#budget-claude input[name="plan"]')->each(static fn ($node): string => (string) $node->attr('value')));
        self::assertStringContainsString('9,20 €', $crawler->filter('#budget-claude')->text());
        $this->client->submit($crawler->filter('#budget-claude form')->form(['plan' => '10']));
        self::assertResponseRedirects('/courses/settings');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('en attente de paiement', $crawler->filter('#budget-claude')->text());
        $status = $this->budget()->status($this->user('simple'));
        self::assertSame([10, null, true, false], [$status['chosen'], $status['paid'], $status['awaiting'], $status['open']]);
        try {
            $this->budget()->reserve($this->user('simple'), 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 0.40);
            self::fail('Un palier choisi mais pas paye ne donne pas de budget.');
        } catch (CourseAiBudgetException $exception) {
            self::assertStringContainsString('en attente de paiement', $exception->getMessage());
        }
        // Un montant hors des paliers n'est pas pris.
        $this->client->request('POST', '/courses/settings/plan', ['_token' => (string) $crawler->filter('#budget-claude input[name="_token"]')->attr('value'), 'plan' => '500']);
        self::assertResponseRedirects('/courses/settings');
        self::assertSame(10, $this->budget()->status($this->user('simple'))['chosen']);

        // Le panneau d'administration est ferme a un compte simple, et absent de son menu.
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertCount(0, $crawler->filter('a[href="/admin"]'));

        // L'administrateur le voit: identifiant, palier choisi, attente, aucune adresse e-mail.
        $this->client->restart();
        $this->login('chef');
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a[href="/admin"]')->count());
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('@example.test', $page);
        $row = $crawler->filter('tbody tr')->reduce(static fn ($node): bool => str_starts_with(trim($node->filter('th')->text()), 'simple'));
        self::assertCount(1, $row);
        self::assertStringContainsString('10 $', $row->filter('td')->eq(0)->text());
        self::assertStringContainsString('en attente de paiement', $row->filter('td')->eq(0)->text());
        self::assertStringContainsString('aucun : Claude fermé', $row->filter('td')->eq(1)->text());
        $chefRow = $crawler->filter('tbody tr')->reduce(static fn ($node): bool => str_starts_with(trim($node->filter('th')->text()), 'chef'));
        self::assertStringContainsString('administrateur', $chefRow->filter('th')->text());
        self::assertCount(0, $chefRow->filter('form'));

        // « Marquer paye »: le palier s'ouvre, en entier.
        $this->client->submit($row->filter('form[action$="/plan-paid"]')->form());
        self::assertResponseRedirects('/admin');
        $status = $this->budget()->status($this->user('simple'));
        self::assertSame([10, 10, false, 10.0, 0.0, 10.0, true, 9.2], [$status['chosen'], $status['paid'], $status['awaiting'], $status['limit'], $status['spent'], $status['remaining'], $status['open'], $status['limitEuro']]);
        self::assertNotNull($status['paidAt']);

        // Le meme formulaire envoye une seconde fois (double appui): rien n'est reecrit, la date du paiement reste.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $settings = $manager->getRepository(\App\Entity\CourseSettings::class)->findOneBy(['user' => $this->user('simple')]);
        (new \ReflectionProperty(\App\Entity\CourseSettings::class, 'aiPlanPaidAt'))->setValue($settings, new \DateTime('2026-01-02 03:04:05'));
        $manager->flush();
        $this->client->submit($row->filter('form[action$="/plan-paid"]')->form());
        self::assertResponseRedirects('/admin');
        $again = $this->client->followRedirect();
        self::assertStringContainsString('déjà marqué payé', implode(' | ', array_merge(...array_values(json_decode((string) $again->filter('#flash-messages')->attr('data-flashes'), true) ?: [[]]))));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        $settings = $manager->getRepository(\App\Entity\CourseSettings::class)->findOneBy(['user' => $this->user('simple')]);
        self::assertSame([10, '2026-01-02'], [$settings->getAiPlanPaid(), $settings->getAiPlanPaidAt()?->format('Y-m-d')]);

        // Autre palier choisi: l'ancien reste actif tant que le nouveau n'est pas paye.
        self::assertTrue($this->budget()->choose($this->user('simple'), 15));
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $status = $this->budget()->status($this->user('simple'));
        self::assertSame([15, 10, true, 10.0, true], [$status['chosen'], $status['paid'], $status['awaiting'], $status['limit'], $status['open']]);
        $crawler = $this->client->request('GET', '/admin');
        $row = $crawler->filter('tbody tr')->reduce(static fn ($node): bool => str_starts_with(trim($node->filter('th')->text()), 'simple'));
        self::assertStringContainsString('Marquer 15 $ payé', $row->text());

        // « Retirer »: de nouveau ferme, l'historique reste.
        $this->client->submit($row->filter('form[action$="/plan-withdraw"]')->form());
        self::assertResponseRedirects('/admin');
        $status = $this->budget()->status($this->user('simple'));
        self::assertSame([15, null, null, false], [$status['chosen'], $status['paid'], $status['limit'], $status['open']]);

        // Un geste sans jeton valable est refuse.
        $this->client->request('POST', '/admin/accounts/' . $this->user('simple')->getId() . '/plan-paid', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->budget()->status($this->user('simple'))['paid']);
    }

    public function testTheMaximumCostIsReservedBeforeEachCallAndThePlanIsNeverExceeded(): void
    {
        $budget = $this->budget();
        $simple = $this->user('simple');
        $budget->choose($simple, 5);
        $budget->markPaid($simple);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        // Reservation: comptee tout de suite, au cout maximal.
        $first = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 3.0);
        self::assertSame([CourseAiUsage::STATUS_RESERVED, 3.0], [$first->getStatus(), $first->getEstimatedCost()]);
        self::assertSame(3.0, $budget->spent($simple));
        // Ce qui reste (2 $) ne couvre pas une demande qui peut couter 2,50 $: refusee, rien n'est ecrit.
        try {
            $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_PRODUCTS, CourseAiUsage::TRIGGER_AUTO, 2.5);
            self::fail('Une demande qui peut depasser le reste ne doit pas partir.');
        } catch (CourseAiBudgetException $exception) {
            self::assertStringContainsString('il reste 1,84 € sur 4,60 €', $exception->getMessage());
            self::assertStringContainsString('l\'estimation haute de cette demande est de 2,30 €', $exception->getMessage());
        }
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_ai_usage'));
        // Pile le reste: acceptee; le palier est alors plein et ferme.
        $second = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_TIDY, CourseAiUsage::TRIGGER_MANUAL, 2.0, 12);
        self::assertSame([5.0, false, 100], [$budget->spent($simple), $budget->isOpen($simple), $budget->status($simple)['percent']]);
        self::assertSame(12, $second->getProducts());

        // Le cout reel remplace la somme reservee.
        $first->setInputTokens(5000)->setOutputTokens(1000)->setStatus(CourseAiUsage::STATUS_OK)->setEstimatedCost(0.04);
        $budget->settle($first);
        self::assertSame(2.04, $budget->spent($simple));
        self::assertSame(['ok', '0.04', 5000], array_values($this->connection()->fetchAssociative('SELECT status, CAST(ROUND(estimated_cost, 4) AS TEXT) AS cost, input_tokens FROM course_ai_usage WHERE id = ?', [$first->getId()]) ?: []));
        // Un refus avant toute reponse ne coute rien.
        $budget->settleFailure($second, new CourseAiException('Claude a refusé la clé de l\'API.'));
        self::assertSame([0.04, CourseAiUsage::STATUS_ERROR, true], [$budget->spent($simple), $second->getStatus(), $budget->isOpen($simple)]);

        // Une reservation restee sans suite depuis plus de deux heures garde sa somme, mais n'est plus « en cours ».
        $orphan = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_PRICES, CourseAiUsage::TRIGGER_MANUAL, 1.0);
        $this->connection()->update('course_ai_usage', ['created_at' => (new \DateTimeImmutable('-3 hours'))->format('Y-m-d H:i:s')], ['id' => $orphan->getId()]);
        $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 0.5);
        self::assertSame(CourseAiUsage::STATUS_UNANSWERED, $this->connection()->fetchOne('SELECT status FROM course_ai_usage WHERE id = ?', [$orphan->getId()]));
        // Le 1er du mois a 1 h du matin, « il y a trois heures » tombe le mois d'avant: la somme n'y est alors plus
        // comptee.
        $orphanThisMonth = (new \DateTimeImmutable('-3 hours'))->format('Y-m') === (new \DateTimeImmutable())->format('Y-m');
        self::assertSame($orphanThisMonth ? 1.54 : 0.54, $budget->spent($simple));

        // Mois civil: ce qui date du mois dernier ne compte plus, rien ne se reporte.
        $this->connection()->executeStatement('UPDATE course_ai_usage SET created_at = ?', [(new \DateTimeImmutable('first day of last month'))->format('Y-m-d 12:00:00')]);
        self::assertSame([0.0, 5.0, true], [$budget->spent($simple), $budget->status($simple)['remaining'], $budget->isOpen($simple)]);

        // Une lecture de ticket reserve puis regle: 5 000 jetons envoyes, dont 1 500 relus en cache et 500 ecrits, et 1
        // 000 recus avec Opus 5.5, 0,0348 $.
        FakeReceiptAiClient::$response = ['store_name' => 'Magasin Exemple', 'chain' => null, 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 1.0, 'lines' => [['label' => 'PAIN', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 1.0, 'line_total' => 1.0, 'discount' => 0, 'barcode' => null]], 'payments' => [], 'notes' => ''];
        static::getContainer()->get(CourseAiReader::class)->read($simple, null, self::ticket('PAIN 1,00'), null, '', '', CourseAiUsage::TRIGGER_MANUAL);
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertSame(0.0348, $budget->spent($simple));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_ai_usage WHERE status = ?', [CourseAiUsage::STATUS_RESERVED]));
        self::assertSame([5000, 1500, 500], array_values($this->connection()->fetchAssociative('SELECT input_tokens, cache_read_tokens, cache_write_tokens FROM course_ai_usage ORDER BY id DESC LIMIT 1') ?: []));
        // Le ticket suivant commence par exactement le meme debut: c'est ce qui permet de le relire dans le cache.
        static::getContainer()->get(CourseAiReader::class)->read($simple, null, self::ticket('LAIT 2,00'), null, '', '', CourseAiUsage::TRIGGER_MANUAL);
        self::assertSame(FakeReceiptAiClient::$calls[0]['prefix'], FakeReceiptAiClient::$calls[1]['prefix']);
        // Le mois: deux demandes comptees; celles du mois dernier et celles sans compteur n'y sont pas.
        $budget->settleFailure($budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_LINES, CourseAiUsage::TRIGGER_MANUAL, 0.1), new CourseAiException('Clé refusée.'));
        self::assertSame(['calls' => 2, 'sent' => 10000, 'read' => 3000, 'written' => 1000, 'saving' => 0.0104], static::getContainer()->get(CourseAiUsageRepository::class)->cacheMonthSummary($simple, new \DateTimeImmutable()));
    }

    /** Sans reponse, le maximum reserve reste compte et la demande est montree comme telle. */
    public function testADemandWithoutReplyKeepsItsReservedMaximumAndIsListed(): void
    {
        $budget = $this->budget();
        $simple = $this->user('simple');
        $budget->choose($simple, 5);
        $budget->markPaid($simple);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $lost = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_PRICES, CourseAiUsage::TRIGGER_MANUAL, 1.0);
        $budget->settleFailure($lost, (new CourseAiException('Délai dépassé.'))->withoutReply());
        self::assertSame([1.0, CourseAiUsage::STATUS_UNANSWERED], [$budget->spent($simple), $lost->getStatus()]);

        // Des echanges deja rendus, puis plus rien: leurs jetons sont notes, le maximum reste compte (pas la somme des
        // deux).
        $half = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_PRODUCTS, CourseAiUsage::TRIGGER_MANUAL, 0.5);
        $budget->settleFailure($half, (new CourseAiException('Délai dépassé.'))->withoutReply()->withSpent(['model' => 'claude-opus-5-5', 'inputTokens' => 20000, 'outputTokens' => 100]));
        self::assertSame([1.5, 20000], [$budget->spent($simple), $half->getInputTokens()]);

        // Un refus ne coute rien et n'est pas liste.
        $refused = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_LINES, CourseAiUsage::TRIGGER_MANUAL, 0.3);
        $budget->settleFailure($refused, new CourseAiException('Clé refusée.'));
        self::assertSame([1.5, CourseAiUsage::STATUS_ERROR], [$budget->spent($simple), $refused->getStatus()]);

        // La lecture d'un ticket suit la meme regle.
        FakeReceiptAiClient::$response = [];
        FakeReceiptAiClient::$failure = (new CourseAiException('Délai dépassé.'))->withoutReply();
        try {
            static::getContainer()->get(CourseAiReader::class)->read($simple, null, self::ticket('PAIN 1,00'), null, '', '', CourseAiUsage::TRIGGER_MANUAL);
            self::fail('L\'échec doit remonter.');
        } catch (CourseAiException $exception) {
            self::assertTrue($exception->isUnanswered());
        } finally {
            FakeReceiptAiClient::$failure = null;
        }
        self::assertGreaterThan(1.5, $budget->spent($simple));

        $this->client->loginUser($simple);
        $page = $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
        $text = $page->filter('#budget-claude')->text();
        self::assertSame(3, substr_count($text, 'sans réponse : coût réel inconnu'));
        self::assertStringContainsString('Prix du jour', $text);
        self::assertStringContainsString('0,92 € coût maximal compté', $text);
        self::assertStringNotContainsString('Lignes de ticket non reconnues', $text);
        // Le masquage suit une liste de mots: les reglages le disent, et menent a la page qui la donne.
        $reading = $page->filter('#lecture-tickets');
        self::assertStringContainsString('un nom ou une adresse qu\'aucun d\'eux n\'annonce peut partir, sans que l\'application vous le demande avant', $reading->text());
        self::assertCount(1, $reading->filter('a[href="/privacy-policy#services"]'));
    }

    /**
     * Une demande a plusieurs tours (recherche sur le web) peut echouer apres des tours deja rendus, donc
     * factures par Anthropic: ce qu'ils ont consomme reste compte dans le budget.
     */
    public function testACallThatFailsAfterBilledTurnsStillCountsWhatTheyCost(): void
    {
        $budget = $this->budget();
        $simple = $this->user('simple');
        $budget->choose($simple, 5);
        $budget->markPaid($simple);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $usage = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_PRODUCTS, CourseAiUsage::TRIGGER_MANUAL, 0.93, 8);
        self::assertSame(0.93, $budget->spent($simple));
        $spent = ['model' => 'claude-opus-5-5', 'inputTokens' => 20000, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 2000, 'webSearches' => 3, 'openSearches' => 1, 'turns' => 2];
        $budget->settleFailure($usage, (new CourseAiException('Claude est momentanément saturé.'))->withSpent($spent));
        $cost = CourseAiPricing::cost($spent);
        self::assertGreaterThan(0.05, $cost);
        self::assertSame($cost, $budget->spent($simple));
        self::assertSame(['error', 20000, 2000, 3], array_values($this->connection()->fetchAssociative('SELECT status, input_tokens, output_tokens, web_searches FROM course_ai_usage WHERE id = ?', [$usage->getId()]) ?: []));

        // Un echec avant toute reponse (premier tour) n'a rien coute: la reservation est rendue en entier.
        $second = $budget->reserve($simple, 'claude-opus-5-5', CourseAiUsage::PURPOSE_PRICES, CourseAiUsage::TRIGGER_MANUAL, 2.0);
        $budget->settleFailure($second, (new CourseAiException('La demande à Claude a échoué.'))->withSpent(['model' => 'claude-opus-5-5', 'inputTokens' => 0, 'cachedTokens' => 0, 'cacheWriteTokens' => 0, 'outputTokens' => 0, 'webSearches' => 0, 'turns' => 1]));
        self::assertSame([$cost, CourseAiUsage::STATUS_ERROR, 0.0], [$budget->spent($simple), $second->getStatus(), $second->getEstimatedCost()]);

        // Budget epuise: la demande est arretee avant tout travail de preparation (masquage de l'image).
        $this->connection()->executeStatement('UPDATE course_ai_usage SET estimated_cost = 5 WHERE id = ?', [$usage->getId()]);
        try {
            $budget->assertOpen($simple);
            self::fail('Un budget epuise ne laisse rien preparer.');
        } catch (CourseAiBudgetException $exception) {
            self::assertStringContainsString('il ne reste rien sur 4,60 €', $exception->getMessage());
        }
    }

    public function testAnAdministratorHasNoPlanButAGuardHeCanChange(): void
    {
        $this->login('chef');
        $status = $this->budget()->status($this->user('chef'));
        self::assertSame([true, null, 100.0, 100, true, 92.0], [$status['admin'], $status['paid'], $status['limit'], $status['adminCap'], $status['open'], $status['limitEuro']]);
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertStringContainsString('Compte administrateur : pas de palier à payer', $crawler->filter('#budget-claude')->text());
        self::assertCount(0, $crawler->filter('#budget-claude form'));
        // Un administrateur ne choisit pas de palier.
        $this->client->request('POST', '/courses/settings/plan', ['_token' => 'faux', 'plan' => '5']);
        self::assertResponseStatusCodeSame(403);

        // Le garde-fou se regle dans le panneau, et arrete les demandes comme un palier.
        $crawler = $this->client->request('GET', '/admin');
        $this->client->submit($crawler->filter('form[action="/admin/cap"]')->form(['cap' => '2']));
        self::assertResponseRedirects('/admin');
        $budget = $this->budget();
        $chef = $this->user('chef');
        self::assertSame([2.0, 2], [$budget->limit($chef), $budget->status($chef)['adminCap']]);
        $budget->reserve($chef, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 1.5);
        $this->expectException(CourseAiBudgetException::class);
        $budget->reserve($chef, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 1.0);
    }

    public function testTheCeilingOfACallAndTheRoomLeftForOneMoreTurn(): void
    {
        // Opus 5.5 peut etre servi par Opus 4.8 (5 $ et 25 $ le million): c'est ce prix qui sert au cout maximal.
        // 10 000 jetons envoyes au prix d'une ecriture en cache (x 1,25) et 16 000 recus: 0,0625 + 0,40.
        self::assertSame(0.4625, CourseAiPricing::ceiling('claude-opus-5-5', 10_000, 16_000));
        // Deux recherches (0,01 $ et 10 000 jetons lus chacune) et une page ouverte (6 000 jetons), mis en cache par
        // Anthropic: + 0,02 + 0,1625. Et trois allers-retours internes, qui relisent la demande et ce qui est deja lu
        // (56 000 jetons a 0,50 $ le million): + 0,028.
        self::assertSame(0.673, CourseAiPricing::ceiling('claude-opus-5-5', 10_000, 16_000, 2, 1));
        // Au-dela de dix allers-retours, Anthropic rend la main: 12 recherches en comptent dix (0,02 de relecture de la
        // demande, 0,27 des resultats).
        self::assertSame(round(0.0625 + 0.40 + 0.12 + 0.75 + 0.05 + 0.27, 4), CourseAiPricing::ceiling('claude-opus-5-5', 10_000, 16_000, 12));
        // Haiku 5.5 au-dela de 100 000 jetons envoyes passe au tarif haut.
        self::assertSame(0.115, CourseAiPricing::ceiling('claude-haiku-5-5', 120_000, 16_000));
        self::assertSame(3, CourseAiPricing::tokens('abcde'));

        // Un tour de plus ne recoit que la longueur de reponse que la somme reservee permet encore. Reserve 1 $, 0,30 $
        // depenses, 20 000 jetons a relire (0,125 $): il reste 0,575 $, soit 23 000 jetons recus, plafonnes a 16 000.
        self::assertSame(16_000, AnthropicProductClient::turnTokens(1.0, 0.30, 'claude-opus-5-5', 20_000, 0, 0, 16_000));
        // 0,80 $ depenses: 0,075 $ de reste, 3 000 jetons.
        self::assertSame(3_000, AnthropicProductClient::turnTokens(1.0, 0.80, 'claude-opus-5-5', 20_000, 0, 0, 16_000));
        // Une recherche encore permise retire 0,01 $, 10 000 jetons lus et mis en cache (0,0625 $) et une relecture
        // (0,01 $): 100 jetons, trop peu pour continuer.
        self::assertSame(100, AnthropicProductClient::turnTokens(1.0, 0.79, 'claude-opus-5-5', 20_000, 1, 0, 16_000));
        self::assertSame(0, AnthropicProductClient::turnTokens(1.0, 0.95, 'claude-opus-5-5', 20_000, 0, 0, 16_000));
    }

    private function budget(): CourseAiBudget
    {
        return static::getContainer()->get(CourseAiBudget::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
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

    private function login(string $username): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('input[name="_username"]')->closest('form')->form(['_username' => $username, '_password' => 'mot-de-passe-invente']));
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /** Texte d'un ticket invente: sans les mots d'un ticket, rien ne partirait. */
    private static function ticket(string $line): string
    {
        return "MAGASIN EXEMPLE\n" . $line . "\nTOTAL A PAYER EUR\nMerci de votre visite";
    }
}
