<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\BankAccount;
use App\Entity\BankAuditLog;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\BankTransactionSplit;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Tests\Support\SwitchableCsrfTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Versement de garde et son report dans la Banque: enregistres ensemble, ou pas du tout. */
final class KidCareInstallmentReportTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private string $account;
    private string $payment;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->entityManager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);

        $user = (new User())->setUsername('versement')->setEmail('versement@example.test')->setPassword('hash')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Compte'))
            ->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(500)->setInitialBalanceDate(new \DateTime('-1 year'));
        $payment = (new MonthlyPayment())->setUser($user)->setNannySnapshotKey('garde-test')->setNannyDisplayName('Garde test')->setMonth('2026-06');
        // Regularisation: conserve le mois lorsqu'il n'a plus de versement.
        $adjustment = (new MonthlyPaymentAdjustment())->setUser($user)->setNannySnapshotKey('garde-test')->setKind(MonthlyPaymentAdjustment::KIND_MANUAL)
            ->setLabel('Depart')->setAmount(100)->setTargetPayment($payment);
        foreach ([$user, $account, (new BankCategory())->setUser($user)->setName('Nounou')->setType(BankCategory::TYPE_EXPENSE), $payment, $adjustment] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->account = $account->getPublicId();
        $this->payment = $payment->getPublicId();
        $this->client->loginUser($user);
    }

    public function testANegativeAmountToReportIsRefusedAsAWhole(): void
    {
        $said = $this->add('-20', true, true);
        self::assertSame([0, 0], $this->saved(), 'Ni versement ni operation.');
        self::assertFalse($this->month()->isPaid());
        self::assertSame(0.0, $this->month()->getPaidAmount());
        self::assertSame(0, $this->entityManager->getRepository(ActivityLog::class)->count(['action' => 'payment.installment_add']));
        self::assertSame(0, $this->entityManager->getRepository(BankAuditLog::class)->count([]));
        self::assertStringContainsString('ne peut pas être reporté dans la Banque', $said);
        self::assertStringContainsString('décochez « Reporter ce versement dans la banque »', $said);
    }

    public function testANegativeAmountWithoutReportIsStillAccepted(): void
    {
        $this->add('-20', false, false);
        self::assertSame([1, 0], $this->saved());
        self::assertSame(-20.0, $this->month()->getPaidAmount());
    }

    /** @dataProvider refused */
    public function testOtherRefusedEntriesWriteNothing(string $amount, string $account): void
    {
        if ($account === 'archived') {
            $this->entityManager->getRepository(BankAccount::class)->findOneBy([])->archive();
            $this->entityManager->flush();
        }
        $this->add($amount, true, true, $account === 'unknown' ? '01AAAAAAAAAAAAAAAAAAAAAAAA' : null);
        self::assertSame([0, 0], $this->saved());
        self::assertFalse($this->month()->isPaid());
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'zero' => ['0', 'valid'];
        yield 'moins d\'un demi-centime' => ['0,004', 'valid'];
        yield 'montant illisible' => ['abc', 'valid'];
        yield 'compte inconnu' => ['20', 'unknown'];
        yield 'compte archive' => ['20', 'archived'];
    }

    public function testASettledMonthRefusesTheEntryAndTheRemoval(): void
    {
        $this->add('20', true, false);
        $page = $this->page();
        $add = $this->token($page, '/installments');
        $delete = $page->filter('form[action*="/installments/"][action$="/delete"]')->form();
        $payment = $this->month();
        $payment->setPaid(true);
        $this->entityManager->flush();

        $this->post($add, '20', true, false);
        self::assertSame([1, 1], $this->saved());
        $this->client->submit($delete);
        self::assertSame([1, 1], $this->saved());
    }

    /** Retrait d'un versement reporte: l'operation part avec lui, avec sa ventilation. */
    public function testRemovingAReportedPaymentRemovesItsOperation(): void
    {
        $this->add('20', true, false);
        self::assertSame([1, 1], $this->saved());
        $operation = $this->entityManager->getRepository(BankTransaction::class)->findOneBy([]);
        $this->entityManager->persist((new BankTransactionSplit())->setUser($operation->getUser())->setTransaction($operation)->setCategory($operation->getCategory())->setAmount(-20));
        $this->entityManager->flush();

        $this->client->submit($this->page()->filter('form[action*="/installments/"][action$="/delete"]')->form());
        self::assertSame([0, 0], $this->saved());
        self::assertSame(0, $this->entityManager->getRepository(BankTransactionSplit::class)->count([]));
        self::assertSame(0.0, $this->month()->getPaidAmount());
    }

    /** Operation verifiee: retrait refuse, avec ou sans piece jointe, jusqu'au retrait de la verification. */
    public function testAVerifiedOperationRefusesTheRemovalUntilItIsUnverified(): void
    {
        $this->add('20', true, false);
        $direct = $this->page()->filter('form[action*="/installments/"][action$="/delete"]')->form();
        $this->lock('markVerified');
        $this->client->submit($direct);
        self::assertSame([1, 1], $this->saved());
        $text = $this->text($this->client->followRedirect());
        self::assertStringContainsString('retirez d\'abord la vérification', $text);

        $this->attach('recu.pdf');
        $page = $this->page();
        self::assertCount(0, $page->filter('form[action*="/installments/"][action$="/delete"]'), 'Pas de retrait direct.');
        $refusal = $this->client->click($page->filter('a[href$="/remove"]')->link());
        self::assertCount(0, $refusal->filter('form[action$="/delete"]'));
        self::assertStringContainsString('« Vérifiée »', $this->text($refusal));
        $this->client->submit($direct);
        self::assertSame([1, 1], $this->saved());
        self::assertSame(1, $this->attachments());

        // Le lien du refus mene a la page ou la verification se retire.
        $edit = $this->client->click($refusal->filter('main a[href*="/bank/transactions/"]')->link());
        $this->client->submit($edit->filter('form[action$="/verification"]')->form());
        $this->client->submit($this->client->click($this->page()->filter('a[href$="/remove"]')->link())->filter('form[action$="/delete"]')->form());
        self::assertSame([0, 0], $this->saved());
        self::assertSame(0, $this->attachments());
    }

    /**
     * Operation reconnue dans un releve sans etre verifiee: signalee avant le retrait, supprimee apres confirmation.
     */
    public function testAnOperationRecognisedInAStatementIsNamedThenDeletedOnlyAfterConfirmation(): void
    {
        $this->add('20', true, false);
        $direct = $this->page()->filter('form[action*="/installments/"][action$="/delete"]')->form();
        $this->lock('setImportHash', str_repeat('a', 64));
        $this->client->submit($direct);
        self::assertSame([1, 1], $this->saved());
        $page = $this->client->followRedirect();
        self::assertStringContainsString('reconnue dans un relevé bancaire', $this->text($page));
        $this->client->submit($page->filter('form[action$="/delete"]')->form());
        self::assertSame([0, 0], $this->saved());
    }

    /** Virement interne: les deux operations sont nommees, puis supprimees ensemble avec leurs dependances. */
    public function testRemovingAPaymentTurnedIntoATransferRemovesBothOperations(): void
    {
        $this->add('20', true, false);
        $direct = $this->page()->filter('form[action*="/installments/"][action$="/delete"]')->form();
        $mirror = $this->transfer();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->persist((new BankTransactionSplit())->setUser($mirror->getUser())->setTransaction($mirror)->setCategory($mirror->getCategory())->setAmount(20));
        $manager->flush();
        $this->attach('livret.pdf', $mirror);

        // Sans confirmation: rien n'est supprime.
        $this->client->submit($direct);
        self::assertSame([1, 2], $this->saved());
        $page = $this->client->followRedirect();
        $text = $this->text($page);
        foreach (['compte Livret', '30/06/2026', '20,00 €', '« livret.pdf »'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }

        // Panne pendant le retrait: tout est conserve.
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("CREATE TRIGGER panne BEFORE INSERT ON activity_log BEGIN SELECT RAISE(ABORT, 'panne'); END");
        $form = $page->filter('form[action$="/delete"]')->form();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(500);
        self::assertSame([1, 2], $this->saved());
        self::assertSame(1, $this->attachments());
        $connection->executeStatement('DROP TRIGGER panne');

        $this->client->submit($form);
        self::assertSame([0, 0], $this->saved());
        self::assertSame(0, $this->attachments());
        self::assertSame(0, $this->entityManager->getRepository(BankTransactionSplit::class)->count([]));
    }

    /** Operation miroir verifiee: retrait refuse. */
    public function testAVerifiedMirrorRefusesTheRemoval(): void
    {
        $this->add('20', true, false);
        $direct = $this->page()->filter('form[action*="/installments/"][action$="/delete"]')->form();
        $this->lock('markVerified', null, $this->transfer());
        $this->client->submit($direct);
        self::assertSame([1, 2], $this->saved());
        $refusal = $this->client->followRedirect();
        self::assertCount(0, $refusal->filter('form[action$="/delete"]'));
        self::assertStringContainsString('retirez d\'abord la vérification', $this->text($refusal));
        self::assertStringContainsString('compte Livret', $this->text($refusal));
    }

    /**
     * Operation miroir reconnue dans un releve apres l'affichage de la page: une nouvelle confirmation est demandee.
     */
    public function testAMirrorRecognisedInAStatementIsNamedThenDeleted(): void
    {
        $this->add('20', true, false);
        $mirror = $this->transfer();
        $remove = $this->page()->filter('a[href$="/remove"]')->link();
        $stale = $this->client->click($remove)->filter('form[action$="/delete"]')->form();
        $this->lock('setImportHash', str_repeat('b', 64), static::getContainer()->get(EntityManagerInterface::class)->find(BankTransaction::class, $mirror->getId()));
        $this->client->submit($stale);
        self::assertSame([1, 2], $this->saved());
        $page = $this->client->followRedirect();
        self::assertStringContainsString('reconnue dans un relevé bancaire', $this->text($page));
        $this->client->submit($page->filter('form[action$="/delete"]')->form());
        self::assertSame([0, 0], $this->saved());
    }

    /** Piece jointe: nommee avant le retrait, supprimee avec l'operation seulement apres confirmation. */
    public function testAnAttachmentIsNamedThenDeletedOnlyAfterConfirmation(): void
    {
        $this->add('20', true, false);
        $this->attach('recu.pdf');
        $page = $this->page();
        self::assertCount(0, $page->filter('form[action*="/installments/"][action$="/delete"]'), 'Pas de retrait direct.');
        $confirmation = $this->client->click($page->filter('a[href$="/remove"]')->link());
        $text = (string) preg_replace('/[ \t\r\n]+/', ' ', $confirmation->filter('main')->text());
        foreach (['« recu.pdf »', '20,00', 'ne peut pas être annulée'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        $form = $confirmation->filter('form[action$="/delete"]')->form();

        // Envoi sans confirmation, puis confirmation perimee: un second fichier a ete joint depuis.
        $this->client->request('POST', $form->getUri(), ['_token' => $form->get('_token')->getValue()]);
        self::assertSame([1, 1], $this->saved());
        $this->attach('second.pdf');
        $this->client->submit($form);
        self::assertSame([1, 1], $this->saved());
        self::assertSame(2, $this->attachments());

        $confirmation = $this->client->followRedirect();
        self::assertStringContainsString('« second.pdf »', $confirmation->filter('main')->text());
        $this->client->submit($confirmation->filter('form[action$="/delete"]')->form());
        self::assertSame([0, 0], $this->saved());
        self::assertSame(0, $this->attachments());
    }

    /** Panne entre deux ecritures: ni versement sans operation, ni operation sans versement. */
    public function testATechnicalFailureLeavesNothingHalfWritten(): void
    {
        $connection = $this->entityManager->getConnection();
        $fail = static fn (string $event, string $table): string => sprintf("CREATE TRIGGER panne BEFORE %s ON %s BEGIN SELECT RAISE(ABORT, 'panne'); END", $event, $table);
        $token = $this->token($this->page(), '/installments');
        $entry = ['_token' => $token, 'amount' => '20', 'paid_on' => '2026-06-30', 'mode' => 'transfer', 'bank_account' => $this->account, 'report_to_bank' => '1'];
        $connection->executeStatement($fail('INSERT', 'bank_transaction'));
        $this->client->request('POST', '/monthly-payment/' . $this->payment . '/installments', $entry);
        self::assertResponseStatusCodeSame(500);
        self::assertSame([0, 0], $this->saved());
        $connection->executeStatement('DROP TRIGGER panne');

        $this->add('20', true, false);
        $form = $this->page()->filter('form[action*="/installments/"][action$="/delete"]')->form();
        $connection->executeStatement($fail('INSERT', 'activity_log'));
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(500);
        self::assertSame([1, 1], $this->saved());
        self::assertSame(20.0, $this->month()->getPaidAmount());
        $connection->executeStatement('DROP TRIGGER panne');
    }

    /** Convertit l'operation du versement en virement interne vers un livret; rend l'operation du livret. */
    /** Le mois, le versement et le compte bancaire d'un autre: introuvables ou refuses, meme avec un jeton valable. */
    public function testAnotherAccountCannotTouchAPaymentNorReportToAForeignAccount(): void
    {
        $this->add('20', true, false);
        self::assertSame([1, 1], $this->saved());
        $installment = $this->entityManager->getRepository(MonthlyPaymentInstallment::class)->findOneBy([])->getPublicId();
        $owner = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'versement']);
        $other = (new User())->setUsername('voisin')->setEmail('voisin@example.test')->setPassword('hash')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($other)->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Compte voisin'))
            ->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(500)->setInitialBalanceDate(new \DateTime('-1 year'));
        $category = (new BankCategory())->setUser($other)->setName('Garde')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$other, $account, $category] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        // Tous les jetons sont acceptes: seul le proprietaire peut faire la difference.
        $this->client->disableReboot();
        static::$kernel->shutdown();
        static::$kernel->boot();
        static::getContainer()->set('security.csrf.token_manager', new SwitchableCsrfTokenManager());
        SwitchableCsrfTokenManager::$valid = true;
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $this->client->loginUser($other);
        $fields = ['_token' => 'x', 'amount' => '5', 'paid_on' => '2026-06-30', 'mode' => 'transfer'];
        foreach ([['GET', '/monthly-payment/show/' . $this->payment, []], ['POST', '/monthly-payment/' . $this->payment . '/installments', $fields],
            ['GET', '/monthly-payment/installments/' . $installment . '/remove', []], ['POST', '/monthly-payment/installments/' . $installment . '/delete', ['_token' => 'x', 'confirmation' => 'x']]] as [$method, $url, $sent]) {
            $this->client->request($method, $url, $sent);
            self::assertResponseStatusCodeSame(404, $method . ' ' . $url);
            self::assertSame([1, 1], $this->saved(), $url);
        }

        // Le proprietaire du mois, avec le compte bancaire ou la categorie d'un autre: rien n'est enregistre.
        $this->client->loginUser($owner);
        foreach ([['bank_account' => $account->getPublicId()], ['bank_account' => $this->account, 'bank_category' => $category->getPublicId()]] as $foreign) {
            $this->client->request('POST', '/monthly-payment/' . $this->payment . '/installments', $foreign + $fields + ['report_to_bank' => '1']);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString((string) end($foreign), (string) $this->client->getResponse()->getContent(), 'Rien de l\'autre compte dans la page.');
            self::assertSame([1, 1], $this->saved());
        }
        // Les memes demandes avec ce qui est a lui passent: les refus tiennent bien au proprietaire.
        $this->client->request('POST', '/monthly-payment/' . $this->payment . '/installments', ['bank_account' => $this->account, 'report_to_bank' => '1'] + $fields);
        self::assertSame([2, 2], $this->saved());
        $this->client->request('POST', '/monthly-payment/installments/' . $installment . '/delete', ['_token' => 'x']);
        self::assertSame([1, 1], $this->saved());
    }

    private function transfer(): BankTransaction
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $operation = $manager->getRepository(BankTransaction::class)->findOneBy([]);
        $savings = (new BankAccount())->setUser($operation->getUser())->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Livret'))
            ->setType(BankAccount::TYPE_SAVINGS)->setInitialBalance(0)->setInitialBalanceDate(new \DateTime('-1 year'));
        $manager->persist($savings);
        $mirror = static::getContainer()->get(\App\Service\BankTransferManager::class)->convertToTransfer($operation->getUser(), $operation, $savings);
        $manager->flush();

        return $mirror;
    }

    private function lock(string $method, mixed $value = null, ?BankTransaction $operation = null): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $operation ??= $manager->getRepository(BankTransaction::class)->findOneBy([]);
        $operation->{$method}($value);
        $manager->flush();
    }

    private function text(\Symfony\Component\DomCrawler\Crawler $page): string
    {
        return (string) preg_replace('/[ \t\r\n]+/', ' ', $page->filter('main')->text());
    }

    private function attach(string $name, ?BankTransaction $operation = null): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $operation ??= $manager->getRepository(BankTransaction::class)->findOneBy([]);
        $file = (string) tempnam(sys_get_temp_dir(), 'pj');
        file_put_contents($file, "%PDF-1.4\n%%EOF\n");
        static::getContainer()->get(\App\Service\BankAttachmentManager::class)->attach($operation->getUser(), $operation, new \Symfony\Component\HttpFoundation\File\UploadedFile($file, $name, 'application/pdf', null, true));
        $manager->flush();
        unlink($file);
    }

    private function attachments(): int
    {
        return $this->entityManager->getRepository(\App\Entity\BankAttachment::class)->count([]);
    }

    /** @return string messages affiches apres l'envoi */
    private function add(string $amount, bool $report, bool $settle, ?string $account = null): string
    {
        return $this->post($this->token($this->page(), '/installments'), $amount, $report, $settle, $account);
    }

    private function post(string $token, string $amount, bool $report, bool $settle, ?string $account = null): string
    {
        $this->client->request('POST', '/monthly-payment/' . $this->payment . '/installments', ['_token' => $token, 'amount' => $amount, 'paid_on' => '2026-06-30', 'mode' => 'transfer', 'bank_account' => $account ?? $this->account]
            + ($report ? ['report_to_bank' => '1'] : []) + ($settle ? ['settle' => '1'] : []));
        // Enregistre: retour a la page; refuse: la page elle-meme, avec la saisie.
        if ($this->client->getResponse()->isRedirect()) {
            self::assertResponseRedirects('/monthly-payment/show/' . $this->payment);
            $this->client->followRedirect();
        }
        self::assertResponseIsSuccessful();

        return implode(' ', array_merge(...array_values((array) json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true))));
    }

    private function page(): \Symfony\Component\DomCrawler\Crawler
    {
        return $this->client->request('GET', '/monthly-payment/show/' . $this->payment);
    }

    private function token(\Symfony\Component\DomCrawler\Crawler $page, string $action): string
    {
        return (string) $page->filter('form[action$="' . $action . '"] input[name="_token"]')->attr('value');
    }

    /** @return array{int, int} nombre de versements, nombre d'operations */
    private function saved(): array
    {
        $this->entityManager->clear();

        return [$this->entityManager->getRepository(MonthlyPaymentInstallment::class)->count([]), $this->entityManager->getRepository(BankTransaction::class)->count([])];
    }

    private function month(): MonthlyPayment
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(MonthlyPayment::class)->findOneBy(['publicId' => $this->payment]);
    }
}
