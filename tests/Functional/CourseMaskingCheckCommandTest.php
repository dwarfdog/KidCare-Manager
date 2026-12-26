<?php

namespace App\Tests\Functional;

use App\Command\CourseMaskingCheckCommand;
use App\Entity\CourseAiUsage;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** app:courses:masking-check compte les tickets a ligne personnelle, sans rien ecrire, envoyer ni montrer. */
final class CourseMaskingCheckCommandTest extends KernelTestCase
{
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $user = (new User())->setUsername('comptage')->setEmail('comptage@example.test')->setPassword('x');
        $this->manager->persist($user);
        foreach ([
            ['claude:modele', "MARCHE\n5 rue du Commerce\nAdresse de livraison : 12 rue des Lilas\n67000 VILLENEUVE\nPAIN 1,20"],
            ['generic', "MARCHE\nLivraison : 12 rue des Lilas 0,00\nClient : DUPONTEL\nCaissier(e) : MARIANNE\nPAIN 1,20"],
            ['claude:modele', "MARCHE\n5 rue du Commerce\n67000 VILLENEUVE\nPAIN 1,20"],
            ['generic', "MARCHE\nTéléphone client 06 12 34 56 78\nPAIN 1,20"],
            ['generic', null],
        ] as [$format, $text]) {
            $this->manager->persist($receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setReadingFormat($format)->setEncryptedOcrRawText($text !== null ? $encryption->encrypt($text) : null));
            // Une demande dont la reponse n'a pas ete gardee: le ticket est parti sans etre « lu par Claude ».
            if (str_contains((string) $text, 'DUPONTEL')) {
                $this->manager->persist((new CourseAiUsage())->setUser($user)->setReceipt($receipt)->setModel('modele')->setStatus(CourseAiUsage::STATUS_OK));
            }
        }
        $this->manager->flush();
        $this->manager->clear();
        FakeReceiptAiClient::$calls = FakeProductAiClient::$calls = [];
        FakeOpenServicesHttpClient::$requests = [];
    }

    public function testItOnlyCounts(): void
    {
        $before = $this->tables();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:courses:masking-check'));
        self::assertSame(Command::SUCCESS, $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_DEBUG]));
        $said = (string) preg_replace('/[ ]+/', ' ', $tester->getDisplay());
        $this->manager->flush();
        self::assertSame($before, $this->tables());
        self::assertSame([[], [], []], [FakeReceiptAiClient::$calls, FakeProductAiClient::$calls, FakeOpenServicesHttpClient::$requests]);
        self::assertStringContainsString('Tickets avec un texte lu : 4, dont lus par Claude : 2, dont envoyés à Claude pour lecture : 3', $said);
        self::assertStringContainsString('Tickets avec au moins une ligne masquée : 3, dont lus par Claude : 1, dont envoyés à Claude pour lecture : 2', $said);
        self::assertStringContainsString('Adresse d\'un client 2 1 2 3', $said);
        self::assertStringContainsString('Caissier ou vendeur 1 0 1 1', $said);
        self::assertStringContainsString('Nom d\'un client 1 0 1 1', $said);
        // Deux textes sans mot de ticket, lus par Claude, et deux qui n'ont que « client »; aucun confirme ni ligne enregistree.
        self::assertStringContainsString('0 2 2 0 2', $said);
        self::assertStringContainsString('1 2 0 0 2', $said);
        self::assertStringContainsString('4 ou plus 0 0 0 0', $said);
        self::assertStringContainsString('Autre (carte, compte, téléphone…) 1 0 0 1', $said);
        self::assertDoesNotMatchRegularExpression('/lilas|villeneuve|dupontel|marianne|06 12|marche|pain/i', $said);
    }

    /** Aucun client d'un service exterieur dans ce que la commande recoit. */
    public function testItReceivesNoOutsideClient(): void
    {
        $types = array_map(static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(), (new \ReflectionMethod(CourseMaskingCheckCommand::class, '__construct'))->getParameters());
        self::assertSame([EntityManagerInterface::class, BankEncryptionService::class, CourseReceiptRedactor::class], $types);
        foreach ([BankEncryptionService::class, CourseReceiptRedactor::class] as $service) {
            foreach ((new \ReflectionClass($service))->getConstructor()?->getParameters() ?? [] as $parameter) {
                self::assertSame('string', (string) $parameter->getType());
            }
        }
    }

    /** @return array<string, string> empreinte du contenu de chaque table */
    private function tables(): array
    {
        $connection = $this->manager->getConnection();
        $hashes = [];
        foreach ($connection->fetchFirstColumn('SELECT name FROM sqlite_master WHERE type = \'table\' ORDER BY name') as $table) {
            $hashes[$table] = md5(serialize($connection->fetchAllNumeric('SELECT * FROM "' . $table . '"')));
        }

        return $hashes;
    }
}
