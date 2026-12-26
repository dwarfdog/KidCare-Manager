<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Formulaire « Nouvelle opération »: case de remplacement de l'occurrence d'un revenu recurrent.
 *
 * L'occurrence prend la date, le montant et le statut saisis et garde son libelle; sans la case, l'operation est
 * separee.
 */
final class BankIncomeOccurrenceFormTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $current;
    private BankRecurringRule $salary;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->today = new \DateTimeImmutable('today');
        $this->user = (new User())->setUsername('occurrence')->setEmail('occurrence@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->current = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Courant'))->setType(BankAccount::TYPE_CURRENT)
            ->setInitialBalance(1000)->setInitialBalanceDate(\DateTime::createFromImmutable($this->today->modify('-1 year')));
        $this->entityManager->persist($this->current);
        $this->salary = (new BankRecurringRule())->setUser($this->user)->setAccount($this->current)->setEncryptedLabel($this->encrypt('Salaire'))
            ->setSignedAmount(2000)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(\DateTime::createFromImmutable($this->today->modify('-6 months')))
            ->setActive(true)->setSalaryReference(true);
        $this->entityManager->persist($this->salary);
        // Deux occurrences prevues: dans 10 jours et dans 40 jours.
        foreach ([10, 40] as $days) {
            $date = \DateTime::createFromImmutable($this->today->modify('+' . $days . ' days'));
            $this->entityManager->persist((new BankTransaction())->setUser($this->user)->setAccount($this->current)->setDate($date)->setOccurrenceDate(clone $date)
                ->setEncryptedLabel($this->encrypt('Salaire'))->setSignedAmount(2000)->setNature(BankTransaction::NATURE_INCOME)
                ->setStatus(BankTransaction::STATUS_PLANNED)->setSource(BankTransaction::SOURCE_RECURRING)->setRecurringRule($this->salary));
        }
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
    }

    public function testTheFormListsTheReplaceableOccurrences(): void
    {
        foreach (['/bank/transactions/new', '/bank/transactions'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $holder = $crawler->filter('[data-bank-occurrence-candidates-value]');
            self::assertCount(1, $holder, $url);
            $candidates = json_decode((string) $holder->attr('data-bank-occurrence-candidates-value'), true);
            self::assertSame([$this->occurrence(10)->getPublicId(), $this->occurrence(40)->getPublicId()], array_column($candidates, 'id'), $url);
            self::assertSame('Salaire', $candidates[0]['label']);
            self::assertCount(1, $crawler->filter('input[type="checkbox"][name="replace_occurrence"][disabled]'), $url);
        }
    }

    public function testARealEntryReplacesThePlannedOccurrence(): void
    {
        $this->submit(['type' => BankTransaction::TYPE_INCOME, 'label' => 'Virement employeur', 'amount' => '2012.34', 'date' => $this->today->format('Y-m-d'), 'status' => BankTransaction::STATUS_REAL], $this->occurrence(10)->getPublicId());
        self::assertResponseRedirects();
        self::assertSame(['Occurrence « Salaire » mise à jour : elle prend la date et le montant saisis.'], $this->flashes());
        $this->entityManager->clear();
        $occurrence = $this->occurrence(10);
        self::assertSame([$this->today->format('Y-m-d'), 2012.34, BankTransaction::STATUS_REAL], [$occurrence->getDate()->format('Y-m-d'), $occurrence->getAmount(), $occurrence->getStatus()]);
        self::assertSame('Salaire', $this->decrypt($occurrence->getEncryptedLabel()), 'Le libelle saisi ne remplace pas celui de l\'occurrence.');
        self::assertSame(2, $this->operationCount(), 'Aucune operation de plus.');
    }

    public function testAPlannedEntryMovesThePlannedOccurrence(): void
    {
        $date = $this->today->modify('+35 days')->format('Y-m-d');
        $this->submit(['type' => BankTransaction::TYPE_INCOME, 'label' => 'Salaire', 'amount' => '2000', 'date' => $date, 'status' => BankTransaction::STATUS_PLANNED], $this->occurrence(40)->getPublicId());
        self::assertResponseRedirects();
        self::assertSame(['Occurrence « Salaire » mise à jour : elle prend la date et le montant saisis et reste prévue.'], $this->flashes());
        $this->entityManager->clear();
        $occurrence = $this->occurrence(40);
        self::assertSame([$date, BankTransaction::STATUS_PLANNED], [$occurrence->getDate()->format('Y-m-d'), $occurrence->getStatus()]);
        self::assertTrue($occurrence->isMoved());
        self::assertSame(2, $this->operationCount());
    }

    public function testWithoutTheBoxOrForAnExpenseTheOperationIsSeparate(): void
    {
        $this->submit(['type' => BankTransaction::TYPE_INCOME, 'label' => 'Prime', 'amount' => '150', 'date' => $this->today->format('Y-m-d'), 'status' => BankTransaction::STATUS_REAL], null);
        self::assertResponseRedirects();
        $this->submit(['type' => BankTransaction::TYPE_EXPENSE, 'label' => 'Courses', 'amount' => '40', 'date' => $this->today->format('Y-m-d'), 'status' => BankTransaction::STATUS_REAL], $this->occurrence(10)->getPublicId());
        self::assertResponseRedirects();
        $this->entityManager->clear();
        self::assertSame(4, $this->operationCount());
        self::assertSame([2000.0, BankTransaction::STATUS_PLANNED], [$this->occurrence(10)->getAmount(), $this->occurrence(10)->getStatus()]);
    }

    public function testAnOccurrenceTooFarIsRefusedWithAMessage(): void
    {
        $this->submit(['type' => BankTransaction::TYPE_INCOME, 'label' => 'Salaire', 'amount' => '2000', 'date' => $this->today->format('Y-m-d'), 'status' => BankTransaction::STATUS_REAL], $this->occurrence(40)->getPublicId());
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('body', 'Cette occurrence ne peut plus être remplacée par votre saisie');
        $this->entityManager->clear();
        self::assertSame(2, $this->operationCount());
    }

    /** @param array<string, string> $fields */
    private function submit(array $fields, ?string $occurrence): void
    {
        $crawler = $this->client->request('GET', '/bank/transactions/new');
        $form = $crawler->filter('form[name="bank_transaction"]')->form();
        $values = $form->getPhpValues();
        foreach ($fields as $name => $value) {
            $values['bank_transaction'][$name] = $value;
        }
        $values['bank_transaction']['account'] = (string) $crawler->filter('select[name="bank_transaction[account]"] option')->reduce(static fn ($option): bool => trim($option->text()) === 'Courant')->attr('value');
        if ($occurrence !== null) {
            $values['replace_occurrence'] = $occurrence;
        }
        $this->client->request('POST', $form->getUri(), $values);
    }

    /** @return list<string> messages de succes affiches apres la redirection */
    private function flashes(): array
    {
        $crawler = $this->client->followRedirect();
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);

        return $flashes['success'] ?? [];
    }

    private function occurrence(int $days): BankTransaction
    {
        $transaction = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['recurringRule' => $this->salary, 'occurrenceDate' => \DateTime::createFromImmutable($this->today->modify('+' . $days . ' days'))]);
        self::assertInstanceOf(BankTransaction::class, $transaction);

        return $transaction;
    }

    private function operationCount(): int
    {
        return count($this->entityManager->getRepository(BankTransaction::class)->findBy(['user' => $this->user]));
    }

    private function encrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }

    private function decrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->decrypt($value);
    }
}
