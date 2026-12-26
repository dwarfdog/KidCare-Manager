<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\FakeAiBatchClient;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\FakeReceiptAiClient;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** Une commande lancee avec --dry-run laisse chaque table de la base telle qu'elle etait. */
final class DryRunCommandsTest extends KernelTestCase
{
    private EntityManagerInterface $manager;
    private Application $application;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        FakeAiBatchClient::reset();
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = FakeProductAiClient::$calls = [];
        FakeReceiptAiClient::$calls = [];
        FakeOpenServicesHttpClient::$requests = [];
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('essai')->setPassword('test-password')->setEmail('essai@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $fixture = new ReceiptReviewFixture($this->manager, $encryption, static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        $salted = $fixture->category('Épicerie salée');
        $drinks = $fixture->category('Boissons');

        // Deux fiches surement identiques (code-barres lu sur un ticket des deux cotes), et un type vide: --finish.
        $rice = $fixture->type('Riz', 'kg');
        foreach (['riz1' => 'RIZ LONG 1KG', 'riz2' => 'RIZ LG 1KG'] as $key => $label) {
            $fixture->articles[$key] = $fixture->article($label, $salted, $rice, 'Marque Test', 'long', null, 1000, 'g')->setBarcode('3017620422003');
            $fixture->receipt('auchan', new \DateTime('-9 days'), [[$label, $key, 1.8]])->getLines()->first()->setBarcode('3017620422003');
        }
        $fixture->type('Type sans article', 'kg');
        // Deux familles dans un meme type: normalise-types.
        $fixture->articles['riz3'] = $fixture->article('RIZ ROND', $drinks, $rice, 'Autre Marque', 'rond', null, 500, 'g');
        // Une ligne de consigne comptee comme un article: repair-deposits.
        $fixture->articles['pfand'] = $fixture->article('PFAND 0,25', $drinks);
        $fixture->receipt('kehl', new \DateTime('-8 days'), [['PFAND 0,25', 'pfand', 0.25]]);
        // Une echeance de pret a l'ancien libelle: relabel-installments.
        $loan = (new BankAccount())->setUser($this->user)->setEncryptedName((string) $encryption->encrypt('Pret'))->setType(BankAccount::TYPE_LOAN);
        $this->manager->persist($loan);
        $this->manager->flush();
        $this->application = new Application(self::$kernel);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function commands(): iterable
    {
        yield 'rangement, sans appel a Claude' => ['app:courses:tidy-catalogue', ['--finish' => true]];
        yield 'rangement, reponses gardees seulement' => ['app:courses:tidy-catalogue', ['--cached-only' => true, '--cache' => sys_get_temp_dir() . '/aucune-reponse-gardee']];
        yield 'famille d\'un type' => ['app:courses:file-type', ['--user' => '1', '--type' => 'Riz', '--family' => 'Boissons']];
        yield 'reunion de deux types' => ['app:courses:join-types', ['--user' => '1', '--from' => 'Riz', '--into' => 'Coquillettes']];
        yield 'familles alignees' => ['app:courses:normalise-types', []];
        yield 'rapprochements' => ['app:courses:propose-duplicates', []];
        yield 'propositions relues' => ['app:courses:review-suggestions', []];
        yield 'lignes de liste' => ['app:courses:repair-list-lines', []];
        yield 'consignes' => ['app:courses:repair-deposits', []];
        yield 'lignes a reconnaitre' => ['app:courses:recognize-lines', ['--confirmed' => true]];
        yield 'textes chiffres' => ['app:courses:encrypt-texts', []];
        yield 'echeances de pret' => ['app:bank:relabel-installments', []];
        yield 'images des tickets' => ['app:courses:ticket-files', ['--restore-images' => dirname(__DIR__) . '/Fixtures/labels']];
        yield 'pieces jointes' => ['app:bank:encrypt-attachments', []];
    }

    /**
     * @dataProvider commands
     *
     * @param array<string, mixed> $options
     */
    public function testADryRunLeavesEveryTableUntouched(string $name, array $options): void
    {
        $before = $this->tables();
        $tester = new CommandTester($this->application->find($name));
        $code = $tester->execute($options + ['--dry-run' => true]);
        self::assertSame(Command::SUCCESS, $code, $tester->getDisplay());
        // Un enregistrement qui suivrait l'essai dans le meme processus n'ecrit rien non plus.
        $this->manager->flush();
        self::assertSame($before, $this->tables(), $tester->getDisplay());
        self::assertSame(0, $this->sent(), 'Un essai à blanc a contacté un service extérieur.');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function tidyModes(): iterable
    {
        yield 'complet, par lot' => [[]];
        yield 'essai a blanc' => [['--dry-run' => true]];
        yield 'nouveaux articles' => [['--pending' => true]];
        yield 'contenus' => [['--contents' => true, '--model' => 'claude-haiku-5-5']];
    }

    /**
     * @dataProvider tidyModes
     *
     * @param array<string, mixed> $options
     */
    public function testWithoutSendingNothingLeavesAndThePlanIsListed(array $options): void
    {
        $this->allowClaude(isset($options['--dry-run']));
        // Un type au kilo dont aucun article n'a de contenu: il y a quelque chose a demander avec --contents.
        $this->manager->getConnection()->executeStatement('UPDATE course_product SET package_quantity = NULL, content_unit = NULL');
        $this->manager->clear();
        $before = $this->tables();
        $tester = new CommandTester($this->application->find('app:courses:tidy-catalogue'));
        self::assertSame(Command::SUCCESS, $tester->execute($options + ['--sans-envoi' => true]));
        $said = self::said($tester);
        self::assertSame(0, $this->sent());
        $this->manager->flush();
        self::assertSame($before, $this->tables());
        self::assertStringStartsWith('--sans-envoi : rien n\'est envoyé à Claude, rien n\'est écrit.', $said);
        self::assertSame(1, preg_match('/(\d+) demandes? payantes? (?:partirait|partiraient) chez Claude/', $said, $found), $said);
        self::assertSame((int) $found[1], substr_count($said, 'Compte 1 : '));
        self::assertGreaterThan(0, (int) $found[1]);
    }

    /** L'essai a blanc du rangement envoie: sa premiere ligne le dit, avec le nombre exact de demandes. */
    public function testTheTidyDryRunSaysFirstHowManyRequestsItSends(): void
    {
        $this->allowClaude(true);
        FakeProductAiClient::$asker = static fn (): array => ['types' => [], 'articles' => []];
        $tester = new CommandTester($this->application->find('app:courses:tidy-catalogue'));
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $count = count(FakeProductAiClient::$asked);
        self::assertGreaterThan(1, $count);
        self::assertStringStartsWith('Cette commande envoie ' . $count . ' demandes à Claude (payantes) ; --dry-run n\'écrit rien dans le catalogue mais envoie.', self::said($tester));
    }

    /** Le compte annonce est celui des demandes parties, meme quand les sous-categories sont creees par ce passage. */
    public function testAnImmediateTidyAnnouncesTheRequestsItSends(): void
    {
        $this->allowClaude();
        FakeProductAiClient::$asker = static fn (): array => ['types' => [], 'articles' => []];
        $tester = new CommandTester($this->application->find('app:courses:tidy-catalogue'));
        self::assertSame(Command::SUCCESS, $tester->execute(['--pending' => true]));
        $count = count(FakeProductAiClient::$asked);
        self::assertGreaterThan(1, $count);
        self::assertStringStartsWith('Cette commande envoie ' . $count . ' demandes à Claude (payantes).', self::said($tester));
    }

    public function testWithoutSendingIsRefusedWithTheModesItCannotDescribe(): void
    {
        $this->allowClaude();
        foreach (['--collect', '--finish'] as $option) {
            $before = $this->tables();
            $tester = new CommandTester($this->application->find('app:courses:tidy-catalogue'));
            self::assertSame(Command::FAILURE, $tester->execute([$option => true, '--sans-envoi' => true]));
            self::assertStringContainsString($option, $tester->getDisplay());
            self::assertSame([0, $before], [$this->sent(), $this->tables()]);
        }
    }

    /** Toute commande qui offre --dry-run est essayee ci-dessus. */
    public function testEveryCommandWithADryRunIsChecked(): void
    {
        $offered = [];
        foreach ($this->application->all() as $name => $command) {
            if (str_starts_with($name, 'app:') && $command->getDefinition()->hasOption('dry-run')) {
                $offered[] = $name;
            }
        }
        $checked = array_column(iterator_to_array(self::commands()), 0);
        self::assertSame([], array_values(array_diff(array_unique($offered), $checked)));
    }

    public function testTheTidyDryRunSaysWhatItWouldDoThenTheCommandDoesIt(): void
    {
        $tester = new CommandTester($this->application->find('app:courses:tidy-catalogue'));
        $tester->execute(['--finish' => true, '--dry-run' => true]);
        $said = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('ESSAI À BLANC, rien n\'a été écrit. 1 fiche(s) d\'article seraient réunie(s)', $said);
        $tester->execute(['--finish' => true]);
        self::assertStringContainsString('1 fiche(s) d\'article réunie(s)', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testBatchResultsAreNotTakenInADryRun(): void
    {
        $before = $this->tables();
        $tester = new CommandTester($this->application->find('app:courses:tidy-catalogue'));
        self::assertSame(Command::FAILURE, $tester->execute(['--collect' => true, '--cached-only' => true, '--dry-run' => true]));
        self::assertStringContainsString('--collect', $tester->getDisplay());
        self::assertSame($before, $this->tables());
    }

    /** Un budget Claude, et l'envoi par lot possible: rien d'autre que l'option n'empeche une demande de partir. */
    private function allowClaude(bool $subcategories = false): void
    {
        if ($subcategories) {
            // Prepare un rangement: les sous-categories qui manquent sont creees.
            static::getContainer()->get(CourseCatalogueTidier::class)->plan($this->user);
        }
        FakeAiBatchClient::$configured = true;
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->manager->flush();
    }

    /** Demandes parties vers un service exterieur, tous services confondus. */
    private function sent(): int
    {
        return count(FakeProductAiClient::$asked) + count(FakeProductAiClient::$calls) + count(FakeReceiptAiClient::$calls) + count(FakeAiBatchClient::$batches) + count(FakeOpenServicesHttpClient::$requests);
    }

    private static function said(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /** @return array<string, string> empreinte du contenu de chaque table */
    private function tables(): array
    {
        $connection = $this->manager->getConnection();
        $hashes = [];
        foreach ($connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $hashes[$table] = hash('sha256', serialize($connection->fetchAllAssociative('SELECT * FROM "' . $table . '" ORDER BY rowid')));
        }

        return $hashes;
    }
}
