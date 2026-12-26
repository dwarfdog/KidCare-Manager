<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseTidyRequest;
use App\Entity\CourseTidyRun;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseTidyBatch;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\FakeAiBatchClient;
use App\Tests\Support\FakeProductAiClient;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Rangement complet du catalogue par lot: envoi, attente, reponses appliquees au catalogue du moment, morceaux
 * successifs d'une grande famille, demande declinee, expiree, en erreur ou perdue, budget regle a moitie prix,
 * annulation.
 *
 * Les lots d'Anthropic sont remplaces par des reponses connues. Tout est invente.
 */
final class CourseTidyBatchTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        FakeAiBatchClient::reset();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testACompleteTidyWaitsForItsBatchThenIsAppliedAtHalfPrice(): void
    {
        [$user] = $this->fixture('lot');
        $a = $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $b = $this->product($user, 'COUCHES', $this->family($user, 'Bébé'), null);
        // Article range a la main pendant l'attente: son rangement reste.
        $c = $this->product($user, 'EAU PLATE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();

        FakeProductAiClient::$asker = static fn (): ?array => null;
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:tidy-catalogue'));
        self::assertSame(0, $command->execute(['--user' => $user->getId()]), $command->getDisplay());
        self::assertStringContainsString('2 demande(s), dont 2 déjà partie(s)', (string) preg_replace('/\s+/', ' ', $command->getDisplay()));
        self::assertSame([], FakeProductAiClient::$asked);
        self::assertCount(1, FakeAiBatchClient::$batches);
        self::assertCount(2, FakeAiBatchClient::$batches['lot-1']);
        // Un second rangement est refuse tant que le premier attend.
        self::assertSame(1, $command->execute(['--user' => $user->getId()]));
        self::assertStringContainsString('déjà en cours', $command->getDisplay());

        // La somme reservee ne passe pas « sans réponse » au bout de deux heures, comme une demande ordinaire.
        $db = static::getContainer()->get(Connection::class);
        $reserved = (float) $db->fetchOne('SELECT SUM(estimated_cost) FROM course_ai_usage WHERE by_batch = 1');
        self::assertGreaterThan(0.1, $reserved);
        $db->executeStatement('UPDATE course_ai_usage SET created_at = ?', [(new \DateTimeImmutable('-3 hours'))->format('Y-m-d H:i:s')]);
        static::getContainer()->get(\App\Service\Course\Ai\CourseAiBudget::class)->reserve($user, 'claude-opus-5-5', CourseAiUsage::PURPOSE_LINES, CourseAiUsage::TRIGGER_MANUAL, 0.01);
        self::assertSame(2, (int) $db->fetchOne("SELECT COUNT(*) FROM course_ai_usage WHERE by_batch = 1 AND status = 'reserved'"));
        // La page compte le mois en cours: le 1er avant 3 h, « il y a trois heures » serait le mois d'avant.
        $db->executeStatement('UPDATE course_ai_usage SET created_at = ?', [date('Y-m-d H:i:s')]);

        // En cours: rien ne bouge, et l'ecran le dit.
        self::assertSame(0, $this->batch()->advanceAll());
        $this->client->loginUser($user);
        $text = $this->page('/courses/journal');
        self::assertStringContainsString('par lot (-50 %)', $text);
        self::assertStringContainsString('En attente de Claude. 0 demande rangée sur 2.', $text);
        self::assertStringContainsString('résultat attendu sous 1 h le plus souvent, 24 h au plus', $text);
        self::assertStringContainsString('dont 2 en attente comptées au maximum', $this->page('/courses/settings'));

        $c = $this->entityManager->find(CourseProduct::class, $c->getId());
        $mine = $this->group($this->user($user), 'Eau du robinet');
        $c->setGroup($mine)->setGroupByUser(true);
        $this->entityManager->flush();

        FakeAiBatchClient::$ended['lot-1'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => FakeAiBatchClient::succeeded(self::sorted($request, str_contains($request['instruction'], 'COUCHES') ? 'Couches' : 'Eau gazeuse'));
        // C'est la tache planifiee des tickets qui reprend le resultat.
        $read = new CommandTester((new Application(static::$kernel))->find('app:courses:read'));
        self::assertSame(0, $read->execute([]));
        self::assertStringContainsString('2 réponse(s) appliquée(s)', $read->getDisplay());
        $this->entityManager->clear();
        self::assertSame(['Eau gazeuse', 'Couches', 'Eau du robinet'], array_map(fn (CourseProduct $one): ?string => $this->typeOf($one), [$a, $b, $c]));

        // 1 000 jetons envoyes et 500 recus d'Opus 5.6: 0,014 $ au prix ordinaire, 0,007 $ par lot.
        self::assertSame(['0.007', '0.007'], array_map(static fn (mixed $cost): string => (string) (float) $cost, $db->fetchFirstColumn("SELECT estimated_cost FROM course_ai_usage WHERE by_batch = 1 AND status = 'ok'")));
        $text = $this->page('/courses/journal');
        self::assertStringContainsString('Payé, par lot (-50 %) : 0,0140 $', $text);
        self::assertStringContainsString('2 demandes rangées sur 2', $text);
        self::assertStringContainsString('ST YORRE', $text);
        self::assertStringContainsString('dont par lot (-50 %) : 2 demandes, 0,0140 $', $this->page('/courses/settings'));
        self::assertSame(0, $this->batch()->advanceAll());
    }

    public function testALargeFamilyGoesInSuccessiveBatchesThatShareTheirTypes(): void
    {
        [$user] = $this->fixture('grand-lot');
        for ($i = 1; $i <= 62; ++$i) {
            $this->product($user, 'ARTICLE ' . $i, $this->family($user, 'Épicerie salée'), null);
        }
        $this->entityManager->flush();
        FakeAiBatchClient::$answer = static fn (array $request): array => FakeAiBatchClient::succeeded(self::sorted($request, 'Truc'));

        $this->batch()->start($user);
        self::assertCount(1, FakeAiBatchClient::$batches['lot-1']);
        self::assertStringNotContainsString('several requests', FakeAiBatchClient::$batches['lot-1'][0]['instruction']);
        $view = $this->batch()->latest($user);
        self::assertSame([true, 'pas encore envoyée'], [$view['successive'], $view['requests'][1]['state']]);
        self::assertStringContainsString('Attend la partie précédente', (string) $view['requests'][1]['detail']);

        FakeAiBatchClient::$ended['lot-1'] = true;
        self::assertSame(1, $this->batch()->advanceAll());
        self::assertCount(2, FakeAiBatchClient::$batches);
        self::assertStringContainsString('[{"name":"Truc","unit":"kg"}]', FakeAiBatchClient::$batches['lot-2'][0]['instruction']);
        FakeAiBatchClient::$ended['lot-2'] = true;
        self::assertSame(1, $this->batch()->advanceAll());
        $run = $this->tidyRun();
        self::assertSame(CourseTidyRun::STATUS_DONE, $run->getStatus());
        self::assertSame([2, 1, 62, 62], [$run->getSummary()['calls'], $run->getSummary()['families'], $run->getSummary()['articles'], $run->getSummary()['named']]);
    }

    public function testADeclinedRequestIsSentOnceMoreToAnotherModel(): void
    {
        [$user] = $this->fixture('decline');
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        $refusal = static fn (?string $category): array => FakeAiBatchClient::succeeded(null, ['stopReason' => 'refusal', 'category' => $category, 'billed' => $category === 'bio', 'outputTokens' => 0]);
        FakeAiBatchClient::$answer = static fn (array $request): array => $refusal('bio');
        FakeAiBatchClient::$ended = ['lot-1' => true, 'lot-2' => true];

        $this->batch()->start($user, null, 'claude-opus-5-6');
        $this->batch()->advanceAll();
        self::assertSame(['claude-opus-5-6', 'claude-opus-4-8'], [FakeAiBatchClient::$batches['lot-1'][0]['model'], FakeAiBatchClient::$batches['lot-2'][0]['model']]);
        FakeAiBatchClient::$answer = static fn (array $request): array => FakeAiBatchClient::succeeded(self::sorted($request, 'Eau gazeuse'), ['model' => 'claude-opus-4-8']);
        $this->batch()->advanceAll();
        $view = $this->batch()->latest($user);
        // Refus facture (0,002 $), puis reponse d'Opus 4.8 (0,00875 $, arrondi a quatre decimales).
        self::assertSame([false, 'rangée', 0.0108], [$view['open'], $view['requests'][0]['state'], $view['paid']]);
        self::assertStringContainsString('renvoyée à claude-opus-4-8', (string) $view['requests'][0]['detail']);

        // Un refus sans categorie n'est pas facture; decline deux fois, il n'est pas renvoye une troisieme.
        FakeAiBatchClient::$ended += ['lot-3' => true, 'lot-4' => true];
        FakeAiBatchClient::$answer = static fn (array $request): array => $refusal(null);
        $this->batch()->start($user, null, 'claude-sonnet-5-6');
        $this->batch()->advanceAll();
        $this->batch()->advanceAll();
        $view = $this->batch()->latest($user);
        self::assertSame([false, 'déclinée par Claude', 0.0], [$view['open'], $view['requests'][0]['state'], $view['paid']]);
        self::assertCount(4, FakeAiBatchClient::$batches);

        // Un refus que nul autre modele ne doit reprendre.
        FakeAiBatchClient::$ended['lot-5'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => $refusal('reasoning_extraction');
        $this->batch()->start($user, null, 'claude-opus-5-6');
        $this->batch()->advanceAll();
        self::assertFalse($this->batch()->latest($user)['open']);
        self::assertCount(5, FakeAiBatchClient::$batches);
    }

    public function testExpiredErroredMissingAndCutAnswersAreReported(): void
    {
        [$user] = $this->fixture('echecs');
        foreach (['Boissons', 'Bébé', 'Épicerie salée', 'Épicerie sucrée'] as $family) {
            $this->product($user, 'ARTICLE ' . $family, $this->family($user, $family), null);
        }
        $this->entityManager->flush();
        FakeAiBatchClient::$ended['lot-1'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): ?array => match (true) {
            str_contains($request['instruction'], 'ARTICLE Boissons') => ['type' => 'expired'],
            str_contains($request['instruction'], 'ARTICLE Bébé') => ['type' => 'errored', 'error' => 'Anthropic a refusé la demande (invalid_request_error). Non facturé.'],
            str_contains($request['instruction'], 'ARTICLE Épicerie salée') => null,
            default => FakeAiBatchClient::succeeded(null, ['stopReason' => 'max_tokens']),
        };
        $this->batch()->start($user);
        self::assertSame(0, $this->batch()->advanceAll());
        $view = $this->batch()->latest($user);
        $rows = array_column($view['requests'], null, 'family');
        self::assertFalse($view['open']);
        self::assertSame(['expirée', 0.0], [$rows['Boissons']['state'], $rows['Boissons']['paid']]);
        self::assertStringContainsString('24 h. Non facturée', (string) $rows['Boissons']['detail']);
        self::assertSame(['échouée', 0.0], [$rows['Bébé']['state'], $rows['Bébé']['paid']]);
        self::assertSame('sans réponse', $rows['Épicerie salée']['state']);
        self::assertGreaterThan(0.0, $rows['Épicerie salée']['counted']);
        self::assertSame(['échouée', 'La réponse de Claude a été coupée.'], [$rows['Épicerie sucrée']['state'], $rows['Épicerie sucrée']['detail']]);
        self::assertGreaterThan(0.0, $rows['Épicerie sucrée']['paid']);
        $costs = static::getContainer()->get(Connection::class)->fetchAllKeyValue('SELECT status, COUNT(*) FROM course_ai_usage GROUP BY status');
        self::assertSame(['error' => 3, 'no_reply' => 1], array_map('intval', $costs));
        $this->client->loginUser($this->user($user));
        self::assertStringContainsString('comptés au maximum', $this->page('/courses/journal'));
    }

    public function testATidyCanBeCancelled(): void
    {
        [$user] = $this->fixture('annule');
        for ($i = 1; $i <= 62; ++$i) {
            $this->product($user, 'ARTICLE ' . $i, $this->family($user, 'Épicerie salée'), null);
        }
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        $this->batch()->start($user);
        $this->client->loginUser($user);

        // Anthropic injoignable: rien n'est annule, et c'est dit.
        FakeAiBatchClient::$failure = new CourseAiException('Le service Claude n\'a pas pu être joint (réseau, délai dépassé).');
        $this->client->request('GET', '/courses/journal');
        $this->client->submitForm('Annuler le rangement');
        $this->page('/courses/journal');
        self::assertStringContainsString('pas annulé', (string) json_encode(json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE));
        self::assertSame(CourseTidyRun::STATUS_WAITING, $this->tidyRun()->getStatus());

        $this->client->submitForm('Annuler le rangement');
        self::assertSame(['lot-1'], FakeAiBatchClient::$cancelled);
        self::assertStringContainsString('Claude finit ce qu\'il avait commencé', $this->page('/courses/journal'));
        // Une demande etait deja traitee: payee, elle est appliquee; l'autre est annulee sans frais, et la suite ne
        // part pas.
        FakeAiBatchClient::$ended['lot-1'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => str_contains($request['instruction'], 'ST YORRE') ? FakeAiBatchClient::succeeded(self::sorted($request, 'Eau gazeuse')) : ['type' => 'canceled'];
        self::assertSame(1, $this->batch()->advanceAll());
        self::assertCount(1, FakeAiBatchClient::$batches);
        $view = $this->batch()->latest($user);
        self::assertSame([false, true, 0.007], [$view['open'], $view['cancelled'], $view['paid']]);
        self::assertSame(['done' => 1, 'partial' => 0, 'total' => 2], $view['families']);
        $text = $this->page('/courses/journal');
        self::assertStringContainsString('1 famille sur 2 rangée avant l\'annulation. Ce qui a été payé est appliqué et s\'annule plus bas', $text);
        self::assertStringContainsString('Payé, par lot (-50 %) : 0,0070 $', $text);
        self::assertEqualsCanonicalizing(['annulée', 'annulée', 'rangée'], array_column($view['requests'], 'state'));
    }

    /**
     * Le bouton du Journal de Claude: l'estimation d'abord, et jamais d'envoi sans jeton, sans confirmation du montant,
     * ni par un lien.
     */
    public function testTheButtonAnnouncesItsCostAndIsTheOnlyWayToSend(): void
    {
        [$user] = $this->fixture('bouton');
        $this->client->loginUser($user);
        $button = fn (): \Symfony\Component\DomCrawler\Crawler => $this->client->getCrawler()->selectButton('Ranger tout le catalogue (par lot, -50 %)');
        // Rien a ranger: bouton eteint, avec la raison, et rien n'est ecrit par la seule lecture de la page.
        self::assertStringContainsString('Aucun article à ranger', $this->page('/courses/journal'));
        self::assertNotNull($button()->attr('disabled'));
        $db = static::getContainer()->get(Connection::class);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM course_subcategory'));

        static::getContainer()->get(\App\Service\Course\CourseSubcategorySeeder::class)->seed($user);
        for ($i = 1; $i <= 62; ++$i) {
            $this->product($user, 'ARTICLE ' . $i, $this->family($user, 'Épicerie salée'), null);
        }
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        static::getContainer()->get(\App\Service\Course\CourseCatalog::class)->reset();
        $text = $this->page('/courses/journal');
        self::assertStringContainsString('pour 63 articles de 2 familles, en 3 demandes à Claude Opus 5.6', $text);
        $offer = $this->batch()->offer($user);
        self::assertStringContainsString('Estimation haute : ' . \App\Service\FrenchNumber::money($offer['max'], 2, '$'), $text);
        $form = $button()->form();
        self::assertStringContainsString(\App\Service\FrenchNumber::money($offer['max'], 2, '$'), (string) $form->getNode()->getAttribute('data-confirm-text-value'));
        self::assertSame((string) $offer['max'], $form['max']->getValue());

        // Ni par un lien, ni sans jeton, ni au-dela du montant annonce.
        $this->client->request('GET', '/courses/journal/ranger-tout');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/courses/journal/ranger-tout', ['max' => '99']);
        self::assertResponseStatusCodeSame(403);
        $this->page('/courses/journal');
        $form = $button()->form();
        $form['max'] = '0.05';
        $this->client->submit($form);
        self::assertSame([], FakeAiBatchClient::$batches);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM course_ai_usage'));

        $this->page('/courses/journal');
        $this->client->submit($button()->form());
        self::assertResponseRedirects('/courses/journal');
        self::assertCount(1, FakeAiBatchClient::$batches);
        // Ce qui est reserve tient dans l'annonce, suite comprise.
        self::assertLessThanOrEqual($offer['max'], (float) $db->fetchOne('SELECT SUM(estimated_cost) FROM course_ai_usage'));
        $text = $this->page('/courses/journal');
        self::assertStringContainsString('Un rangement complet est déjà en cours.', $text);
        self::assertNotNull($button()->attr('disabled'));

        // Ferme sans budget.
        $this->batch()->cancel($this->tidyRun());
        FakeAiBatchClient::$ended['lot-1'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => ['type' => 'canceled'];
        $this->batch()->advanceAll();
        self::assertStringContainsString('Aucune famille sur 2 rangée avant l\'annulation', $this->page('/courses/journal'));
        self::assertNull($button()->attr('disabled'));
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user($user))->setAiPlanPaid(null);
        $this->entityManager->flush();
        self::assertStringContainsString('Aucun budget Claude n\'est actif sur votre compte.', $this->page('/courses/journal'));
        self::assertNotNull($button()->attr('disabled'));
    }

    public function testADoubtfulSubmissionIsNeverSentAgain(): void
    {
        [$user] = $this->fixture('doute');
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        FakeAiBatchClient::$failure = (new CourseAiException('Claude a répondu par une erreur (api_error).'))->withoutReply();
        $this->batch()->start($user);
        $view = $this->batch()->latest($user);
        self::assertSame([false, 'sans réponse'], [$view['open'], $view['requests'][0]['state']]);
        self::assertGreaterThan(0.0, $view['unknown']);

        // Refusee avant tout traitement: rien n'est compte.
        FakeAiBatchClient::$failure = new CourseAiException('Claude a refusé la clé.');
        $this->batch()->start($user);
        $view = $this->batch()->latest($user);
        self::assertSame([false, 'échouée', 'Claude a refusé la clé.', 0.0], [$view['open'], $view['requests'][0]['state'], $view['requests'][0]['detail'], $view['unknown']]);

        // Processus coupe pendant l'envoi: au passage suivant, la demande est signalee, pas refaite.
        $this->batch()->start($user);
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement("UPDATE course_tidy_request SET status = 'sending', batch_id = NULL WHERE status = 'sent'");
        $this->entityManager->clear();
        $this->batch()->advanceAll();
        self::assertSame('sans réponse', $this->batch()->latest($user)['requests'][0]['state']);
        self::assertCount(1, FakeAiBatchClient::$batches);

        // Anthropic momentanement injoignable: le lot est relu plus tard.
        $this->batch()->start($this->user($user));
        FakeAiBatchClient::$ended['lot-2'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => FakeAiBatchClient::succeeded(self::sorted($request, 'Eau gazeuse'));
        FakeAiBatchClient::$failure = new CourseAiException('Injoignable.');
        self::assertSame(0, $this->batch()->advanceAll());
        self::assertSame(['Injoignable.'], $this->batch()->errors());
        self::assertSame(1, $this->batch()->advanceAll());
    }

    /** Un lot qui ne s'arrete pas n'empeche pas d'arreter les autres, et l'ecran le dit. */
    public function testCancellingStopsEveryBatchItCan(): void
    {
        [$user] = $this->fixture('arret');
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->product($user, 'COUCHES', $this->family($user, 'Bébé'), null);
        $this->entityManager->flush();
        $this->batch()->start($user);
        // La seconde demande est dans un autre lot, comme apres une attente de budget.
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement("UPDATE course_tidy_request SET batch_id = 'lot-0' WHERE id = (SELECT MAX(id) FROM course_tidy_request)");
        $this->entityManager->clear();
        FakeAiBatchClient::$unstoppable = ['lot-1'];
        $this->client->loginUser($this->user($user));
        $this->client->request('GET', '/courses/journal');
        $this->client->submitForm('Annuler le rangement');
        $this->page('/courses/journal');
        self::assertSame(['lot-0'], FakeAiBatchClient::$cancelled);
        self::assertStringContainsString('Annulation faite en partie', (string) json_encode(json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE));
        self::assertSame(CourseTidyRun::STATUS_CANCELLING, $this->tidyRun()->getStatus());
    }

    /**
     * Refus passager (limite du compte, reseau): rien n'est facture ni abandonne, l'envoi est refait au passage
     * suivant, douze fois au plus.
     */
    /**
     * Le resultat d'un rangement n'aurait plus de compte ou aller: le lot est arrete, et un arret impossible ne bloque
     * pas la suppression.
     */
    public function testDeletingTheAccountStopsTheBatchInProgress(): void
    {
        FakeProductAiClient::$asker = static fn (): ?array => null;
        foreach (['parti' => false, 'bloque' => true] as $name => $unstoppable) {
            [$user] = $this->fixture($name);
            $id = (int) $user->getId();
            $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
            $this->entityManager->flush();
            $this->batch()->start($user);
            $batchId = (string) array_key_last(FakeAiBatchClient::$batches);
            if ($unstoppable) {
                FakeAiBatchClient::$unstoppable[] = $batchId;
            }
            static::getContainer()->get(\App\Service\UserAccountManager::class)->deleteAccount($user);
            self::assertSame(!$unstoppable, in_array($batchId, FakeAiBatchClient::$cancelled, true));
            $this->entityManager->clear();
            self::assertNull($this->entityManager->find(User::class, $id));
            self::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM course_tidy_run'));
        }
        self::assertCount(2, FakeAiBatchClient::$batches);
    }

    public function testAPassingRefusalIsSentAgainAtTheNextPass(): void
    {
        [$user] = $this->fixture('passager');
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        FakeProductAiClient::$asker = static fn (): ?array => null;
        $busy = static fn (): CourseAiException => (new CourseAiException('Limite atteinte.'))->passing();
        FakeAiBatchClient::$failure = $busy();
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:tidy-catalogue'));
        $command->execute(['--user' => $user->getId()]);
        self::assertStringNotContainsString('rangement complet envoyé', (string) preg_replace('/\s+/', ' ', $command->getDisplay()));
        self::assertStringContainsString('rien n\'est encore parti', (string) preg_replace('/\s+/', ' ', $command->getDisplay()));
        $view = $this->batch()->latest($this->user($user));
        self::assertSame([true, 'pas encore envoyée', 0.0, 0.0], [$view['open'], $view['requests'][0]['state'], $view['paid'], $view['unknown']]);
        self::assertStringContainsString('Envois refusés de suite : 1 ; abandon au 12ᵉ', (string) $view['requests'][0]['detail']);
        $this->batch()->advanceAll();
        self::assertCount(1, FakeAiBatchClient::$batches);
        FakeAiBatchClient::$ended['lot-1'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => FakeAiBatchClient::succeeded(self::sorted($request, 'Eau gazeuse'));
        self::assertSame(1, $this->batch()->advanceAll());
        self::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM course_ai_usage WHERE status = 'reserved'"));

        // Au douzieme refus de suite, le rangement est abandonne et le dit.
        FakeAiBatchClient::$failure = $busy();
        $this->batch()->start($this->user($user));
        for ($pass = 2; $pass <= 12; ++$pass) {
            self::assertTrue($this->batch()->latest($this->user($user))['open'], (string) $pass);
            FakeAiBatchClient::$failure = $busy();
            $this->batch()->advanceAll();
        }
        $view = $this->batch()->latest($this->user($user));
        self::assertSame([false, 'échouée', 'Limite atteinte.'], [$view['open'], $view['requests'][0]['state'], $view['requests'][0]['detail']]);
        self::assertCount(1, FakeAiBatchClient::$batches);
    }

    /** Une panne imprevue se dit sans le texte de l'erreur (requete, chemin, reglage). */
    public function testAnUnexpectedFailureNeverShowsItsTechnicalText(): void
    {
        [$user] = $this->fixture('panne');
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        $this->batch()->start($user);
        FakeAiBatchClient::$ended['lot-1'] = true;
        FakeAiBatchClient::$answer = static fn (array $request): array => throw new \RuntimeException('SQLSTATE[HY000] C:\\secret\\data.db');
        $this->batch()->advanceAll();
        self::assertCount(1, $this->batch()->errors());
        self::assertStringContainsString('ce rangement sera repris au passage suivant', $this->batch()->errors()[0]);
        self::assertStringNotContainsString('SQLSTATE', $this->batch()->errors()[0]);
    }

    /** Deux applications sur la meme machine (deux bases) ne se genent pas: le verrou porte la base. */
    public function testTheLockBelongsToOneDatabase(): void
    {
        $name = static fn (string $path): string => \App\Service\Course\CourseQueue::lockName(\Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]), 'tidy');
        self::assertSame($name('/a/data.db'), $name('/a/data.db'));
        self::assertNotSame($name('/a/data.db'), $name('/b/data.db'));
        [$user] = $this->fixture('verrou');
        $this->product($user, 'ST YORRE', $this->family($user, 'Boissons'), null);
        $this->entityManager->flush();
        // Le verrou tel qu'une autre application de cette machine le tiendrait, pour le meme numero de compte.
        $foreign = static::getContainer()->get(\Symfony\Component\Lock\LockFactory::class)->createLock('course_task_tidy_batch_' . $user->getId());
        self::assertTrue($foreign->acquire());
        try {
            self::assertTrue($this->batch()->start($user)->isOpen());
        } finally {
            $foreign->release();
        }
    }

    public function testRequestsBeyondTheBudgetWaitForTheFirstToBeSettled(): void
    {
        [$user] = $this->fixture('budget');
        foreach (['Boissons', 'Bébé', 'Épicerie salée'] as $family) {
            $this->product($user, 'ARTICLE ' . $family, $this->family($user, $family), null);
        }
        // Il reste de quoi reserver une demande, pas deux.
        $settings = static::getContainer()->get(CourseSettingsRepository::class)->forUser($user);
        $budget = static::getContainer()->get(\App\Service\Course\Ai\CourseAiBudget::class);
        $budget->reserve($user, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, (float) $settings->getAiPlanPaid() - 0.18);
        $this->entityManager->flush();
        FakeAiBatchClient::$answer = static fn (array $request): array => FakeAiBatchClient::succeeded(self::sorted($request, 'Truc ' . substr($request['id'], -4)));
        $this->batch()->start($user);
        self::assertCount(1, FakeAiBatchClient::$batches['lot-1']);
        self::assertStringContainsString('dès que votre budget Claude le permet', (string) $this->batch()->latest($user)['requests'][1]['detail']);
        foreach (['lot-1', 'lot-2', 'lot-3'] as $lot) {
            FakeAiBatchClient::$ended[$lot] = true;
            $this->batch()->advanceAll();
        }
        self::assertSame([3, 3], [count(FakeAiBatchClient::$batches), $this->batch()->latest($user)['done']]);

        // Plus rien en route et plus de place: les demandes sont abandonnees avec la raison, le rangement se termine.
        $budget->reserve($user, 'claude-opus-5-5', CourseAiUsage::PURPOSE_READING, CourseAiUsage::TRIGGER_MANUAL, 0.13);
        $this->batch()->start($user);
        $view = $this->batch()->latest($user);
        self::assertSame([false, 'échouée'], [$view['open'], $view['requests'][0]['state']]);
        self::assertStringContainsString('Budget Claude du mois', (string) $view['requests'][0]['detail']);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed> tous les articles de la demande sous un seul type
     */
    private static function sorted(array $request, string $type): array
    {
        $articles = json_decode(substr($request['instruction'], (int) strpos($request['instruction'], "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);

        return ['types' => [['name' => $type, 'subcategory' => 'Divers', 'compare_unit' => 'kg', 'unit_label' => null, 'better_family' => null]],
            'articles' => array_map(static fn (array $article): array => ['id' => $article['id'], 'type' => $type, 'precision' => null, 'brand' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'confidence' => 'low'], $articles)];
    }

    private function batch(): CourseTidyBatch
    {
        return static::getContainer()->get(CourseTidyBatch::class);
    }

    private function tidyRun(): CourseTidyRun
    {
        $runs = $this->entityManager->getRepository(CourseTidyRun::class)->findBy([], ['id' => 'DESC'], 1);
        $this->entityManager->refresh($runs[0]);

        return $runs[0];
    }

    private function page(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) preg_replace('/[ \t\r\n]+/', ' ', $this->client->getCrawler()->filter('body')->text());
    }

    private function user(User $user): User
    {
        return $this->entityManager->find(User::class, $user->getId());
    }

    private function typeOf(CourseProduct $product): ?string
    {
        return $this->encryption->decrypt($this->entityManager->find(CourseProduct::class, $product->getId())->getGroup()?->getEncryptedName());
    }

    private function family(User $user, string $name): CourseCategory
    {
        foreach (static::getContainer()->get(CourseCategoryRepository::class)->findBy(['user' => $user]) as $category) {
            if ($category->getName() === $name) {
                return $category;
            }
        }
        self::fail('Famille inconnue : ' . $name);
    }

    private function fixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$user, $account, $food] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();

        return [$user, $account];
    }

    private function group(User $user, string $name): CourseProductGroup
    {
        $group = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '');
        $this->entityManager->persist($group);

        return $group;
    }

    private function product(User $user, string $name, CourseCategory $category, ?CourseProductGroup $group): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group);
        $this->entityManager->persist($product);

        return $product;
    }
}
