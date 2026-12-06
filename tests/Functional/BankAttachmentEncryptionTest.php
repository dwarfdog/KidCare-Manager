<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAttachment;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Service\BankAttachmentManager;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Field\FileFormField;

/**
 * Pieces jointes de la Banque chiffrees dans la base: une nouvelle piece est chiffree, une
 * piece enregistree en clair reste lisible, et app:bank:encrypt-attachments chiffre les pieces en clair sans toucher aux autres.
 */
final class BankAttachmentEncryptionTest extends WebTestCase
{
    private const MARKER = 'RELEVE-CONFIDENTIEL-4242';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankTransaction $transaction;
    private string $pdf;
    private ?string $file = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('pieces')->setEmail('pieces@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Courant'))->setType(BankAccount::TYPE_CURRENT)
            ->setInitialBalance(100)->setInitialBalanceDate(new \DateTime('-1 year'));
        $this->entityManager->persist($account);
        $this->transaction = (new BankTransaction())->setUser($this->user)->setAccount($account)->setDate(new \DateTime('-3 days'))
            ->setEncryptedLabel($this->encrypt('Facture'))->setSignedAmount(-42)
            ->setStatus(BankTransaction::STATUS_REAL)->setSource(BankTransaction::SOURCE_MANUAL);
        $this->entityManager->persist($this->transaction);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $this->pdf = "%PDF-1.4\n% " . self::MARKER . "\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    protected function tearDown(): void
    {
        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    public function testANewAttachmentIsEncryptedAndDownloadsUnchanged(): void
    {
        $this->file = sys_get_temp_dir() . '/releve-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($this->file, $this->pdf);
        $crawler = $this->client->request('GET', '/bank/transactions/' . $this->transaction->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/attachments"]')->form();
        $field = $form['bank_attachment[file]'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($this->file);
        $this->client->submit($form);
        self::assertResponseRedirects();

        $attachment = $this->onlyAttachment();
        $stored = $this->storedInDatabase($attachment);
        self::assertStringStartsWith('v1:', $stored, 'Le contenu est chiffre dans la base.');
        self::assertStringNotContainsString(self::MARKER, $stored);
        self::assertStringNotContainsString(self::MARKER, (string) base64_decode(substr($stored, 3), true));
        self::assertSame(strlen($this->pdf), $attachment->getSizeBytes(), 'La taille affichee est celle du fichier.');
        self::assertSame(hash('sha256', $this->pdf), $attachment->getContentHash());

        $this->client->request('GET', '/bank/attachments/' . $attachment->getPublicId() . '/download');
        self::assertResponseIsSuccessful();
        self::assertSame($this->pdf, $this->client->getInternalResponse()->getContent(), 'Le fichier telecharge est identique a celui envoye.');
    }

    public function testAPlainAttachmentStaysReadableThenIsEncryptedOnce(): void
    {
        $attachment = (new BankAttachment())->setUser($this->user)->setTransaction($this->transaction)
            ->setEncryptedOriginalName($this->encrypt('ancien.pdf'))->setMimeType('application/pdf')
            ->setStoredContent($this->pdf, hash('sha256', $this->pdf), strlen($this->pdf));
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();
        $publicId = $attachment->getPublicId();

        $this->client->request('GET', '/bank/attachments/' . $publicId . '/download');
        self::assertSame($this->pdf, $this->client->getInternalResponse()->getContent(), 'Une piece ancienne en clair reste lisible.');

        self::assertSame('Essai : 1 pièce(s) jointe(s) à chiffrer sur 1 ; 0 déjà chiffrée(s).', $this->runCommand(['--dry-run' => true]));
        self::assertSame($this->pdf, $this->storedInDatabase($this->onlyAttachment()), 'L\'essai ne change rien.');

        self::assertSame('Fait : 1 pièce(s) jointe(s) chiffrée(s) sur 1 ; 0 déjà chiffrée(s).', $this->runCommand([]));
        $stored = $this->storedInDatabase($this->onlyAttachment());
        self::assertStringStartsWith('v1:', $stored);
        self::assertSame(hash('sha256', $this->pdf), $this->onlyAttachment()->getContentHash());
        self::assertSame(strlen($this->pdf), $this->onlyAttachment()->getSizeBytes());

        self::assertSame('Fait : 0 pièce(s) jointe(s) chiffrée(s) sur 1 ; 1 déjà chiffrée(s).', $this->runCommand([]), 'Relancee, la commande ne rechiffre rien.');
        self::assertSame($stored, $this->storedInDatabase($this->onlyAttachment()));

        $this->client->request('GET', '/bank/attachments/' . $publicId . '/download');
        self::assertSame($this->pdf, $this->client->getInternalResponse()->getContent(), 'Apres la reprise, le fichier telecharge est identique.');
    }

    public function testTheManagerRefusesNothingAlreadyEncrypted(): void
    {
        $manager = static::getContainer()->get(BankAttachmentManager::class);
        $attachment = (new BankAttachment())->setUser($this->user)->setTransaction($this->transaction)
            ->setEncryptedOriginalName($this->encrypt('ancien.pdf'))->setMimeType('application/pdf')
            ->setStoredContent($this->pdf, hash('sha256', $this->pdf), strlen($this->pdf));

        self::assertTrue($manager->encryptExisting($attachment));
        $once = $attachment->getStoredContent();
        self::assertFalse($manager->encryptExisting($attachment), 'Une piece deja chiffree n\'est pas chiffree une seconde fois.');
        self::assertSame($once, $attachment->getStoredContent());
        self::assertSame($this->pdf, $manager->content($attachment));
    }

    /** @param array<string, mixed> $options */
    private function runCommand(array $options): string
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:bank:encrypt-attachments'));
        $tester->execute($options);
        self::assertSame(0, $tester->getStatusCode());

        return trim($tester->getDisplay());
    }

    private function onlyAttachment(): BankAttachment
    {
        $this->entityManager->clear();
        $attachments = $this->entityManager->getRepository(BankAttachment::class)->findAll();
        self::assertCount(1, $attachments);

        return $attachments[0];
    }

    private function storedInDatabase(BankAttachment $attachment): string
    {
        return (string) $this->entityManager->getConnection()->fetchOne('SELECT content FROM bank_attachment WHERE id = ?', [$attachment->getId()]);
    }

    private function encrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
