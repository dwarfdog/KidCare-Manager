<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankSyncCredential;
use App\Entity\BankTransaction;
use App\Entity\Care;
use App\Entity\MonthlyPayment;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\KidCareReportService;
use App\Service\PaymentExportService;
use App\Service\TabularExport;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Un texte saisi ou venu d'une banque reste un texte dans les exports, et une panne de la synchronisation ne montre pas
 * son message technique.
 *
 * Tout est invente.
 */
final class ExportSafetyTest extends WebTestCase
{
    private const FORMULA = '=HYPERLINK("https://exemple.test";"lire")';
    /** Un guillemet precede d'une barre oblique inverse ne ferme pas la case. */
    private const BREAKOUT = 'a\\";=1+1;"';

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private BankEncryptionService $encryption;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = (new User())->setUsername('export')->setEmail('export@example.test')->setPassword('x')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->client->loginUser($this->user);
    }

    public function testTheBankExportsKeepTextsAsTexts(): void
    {
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) $this->encryption->encrypt('+Compte'))->setType(BankAccount::TYPE_CURRENT);
        $category = (new BankCategory())->setUser($this->user)->setName('@Divers')->setType(BankCategory::TYPE_EXPENSE);
        $this->manager->persist($account);
        $this->manager->persist($category);
        foreach ([self::FORMULA, '-1+1', self::BREAKOUT] as $label) {
            $this->manager->persist((new BankTransaction())->setUser($this->user)->setAccount($account)->setCategory($category)->setDate(new \DateTimeImmutable('today'))
                ->setEncryptedLabel((string) $this->encryption->encrypt($label))->setSignedAmount(12.5, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
        }
        $this->manager->flush();

        $this->client->request('GET', '/bank/export/csv');
        self::assertResponseIsSuccessful();
        $rows = $this->csv((string) $this->client->getInternalResponse()->getContent());
        self::assertCount(4, $rows);
        $labels = array_column(array_slice($rows, 1), 2);
        sort($labels);
        $expected = ["'" . self::FORMULA, "'-1+1", self::BREAKOUT];
        sort($expected);
        self::assertSame($expected, $labels);
        self::assertSame(["'+Compte", "'@Divers", '-12,50'], [$rows[1][1], $rows[1][3], $rows[1][6]]);

        $this->client->request('GET', '/bank/export/xlsx');
        self::assertResponseIsSuccessful();
        $sheet = $this->sheet((string) $this->client->getInternalResponse()->getContent());
        $labels = [];
        foreach ([2, 3, 4] as $line) {
            $labels[] = $sheet->getCell('C' . $line)->getValue();
            self::assertSame([DataType::TYPE_STRING, DataType::TYPE_STRING, DataType::TYPE_NUMERIC, DataType::TYPE_NUMERIC], array_map(static fn (string $column): string => $sheet->getCell($column . $line)->getDataType(), ['B', 'C', 'G', 'H']));
        }
        sort($labels);
        $expected = [self::FORMULA, '-1+1', self::BREAKOUT];
        sort($expected);
        self::assertSame($expected, $labels);
        self::assertSame(-12.5, $sheet->getCell('G2')->getValue());
    }

    public function testTheNannyExportsKeepTextsAsTexts(): void
    {
        $care = (new Care())->setUser($this->user)->setDate(new \DateTime('2026-11-02'))->setStartTime(new \DateTime('08:00'))->setEndTime(new \DateTime('10:00'));
        $report = ['rows' => [['care' => $care, 'nanny' => self::FORMULA, 'child' => '@Enfant', 'status' => 'Réalisée', 'amount' => 8.0]]];
        $service = static::getContainer()->get(KidCareReportService::class);
        $row = $this->csv($this->body($service->csv($report, 'essai')))[1];
        self::assertSame(["'" . self::FORMULA, "'@Enfant", '8'], [$row[1], $row[2], $row[8]]);
        $sheet = $this->sheet($this->body($service->xlsx($report, 'essai')));
        self::assertEquals([self::FORMULA, '@Enfant', 8], [$sheet->getCell('B2')->getValue(), $sheet->getCell('C2')->getValue(), $sheet->getCell('I2')->getValue()]);
        self::assertSame([DataType::TYPE_STRING, DataType::TYPE_STRING, DataType::TYPE_NUMERIC], [$sheet->getCell('B2')->getDataType(), $sheet->getCell('C2')->getDataType(), $sheet->getCell('I2')->getDataType()]);

        $payment = (new MonthlyPayment())->setUser($this->user)->setMonth('2026-11')->setNannyDisplayName(self::FORMULA);
        $this->manager->persist($payment);
        $this->manager->flush();
        $rows = $this->csv($this->body(static::getContainer()->get(PaymentExportService::class)->csv($payment, [])));
        self::assertSame('Nounou', $rows[1][0]);
        self::assertStringStartsWith("'=HYPERLINK", $rows[1][1]);
    }

    public function testOnlyTextsThatATableWouldComputeAreMarked(): void
    {
        $handle = fopen('php://memory', 'r+');
        self::assertNotFalse($handle);
        TabularExport::csv($handle, ['=1', '+33 6', '-12,50', '-12.5', '+3', 'PAIN', ' =1', "\t=1", "\r=1", '-', 4, 2.5, null, '02/11/2026', 'a=b']);
        rewind($handle);
        self::assertSame(["'=1", "'+33 6", '-12,50', '-12.5', '+3', 'PAIN', "' =1", "'\t=1", "'\r=1", "'-", '4', '2.5', '', '02/11/2026', 'a=b'], fgetcsv($handle, null, ';', '"', ''));
    }

    public function testAServerFailureOfTheBankSynchronisationHidesItsTechnicalMessage(): void
    {
        $credential = (new BankSyncCredential())->setUser($this->user)->update('application', 'v1:AAAA');
        $this->manager->persist($credential);
        $this->manager->flush();
        $this->client->request('GET', '/bank/sync?banks=1');
        self::assertResponseIsSuccessful();
        // Le message est montre par le navigateur, a partir d'un attribut de la page.
        $text = html_entity_decode((string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('erreur inattendue du serveur', $text);
        self::assertStringNotContainsString('Donnee bancaire', $text);
    }

    private function body(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    /**
     * @return list<list<string>> le fichier lu comme le fait un tableur: seul un guillemet double echappe un guillemet
     */
    private function csv(string $content): array
    {
        $handle = fopen('php://memory', 'r+');
        self::assertNotFalse($handle);
        fwrite($handle, (string) preg_replace('/^\xEF\xBB\xBF/', '', $content));
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ';', '"', '')) !== false) {
            $rows[] = array_map('strval', $row);
        }

        return $rows;
    }

    private function sheet(string $content): Worksheet
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'export_');
        file_put_contents($path, $content);
        try {
            return IOFactory::createReader('Xlsx')->load($path)->getActiveSheet();
        } finally {
            @unlink($path);
        }
    }
}
