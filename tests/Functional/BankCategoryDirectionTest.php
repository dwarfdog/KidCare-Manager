<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\BankTransactionSplit;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Categories proposees et acceptees selon le sens: operation, recurrence et ventilation. */
final class BankCategoryDirectionTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $account;
    /** @var array<string, BankCategory> */
    private array $categories = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('sens')->setEmail('sens@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Courant'))->setType(BankAccount::TYPE_CURRENT)
            ->setInitialBalance(1000)->setInitialBalanceDate(new \DateTime('-1 year'));
        $this->entityManager->persist($this->account);
        foreach (['Logement' => BankCategory::TYPE_EXPENSE, 'Loisirs' => BankCategory::TYPE_EXPENSE, 'Salaires' => BankCategory::TYPE_INCOME, 'Primes' => BankCategory::TYPE_INCOME] as $name => $type) {
            $this->categories[$name] = (new BankCategory())->setUser($this->user)->setName($name)->setType($type);
            $this->entityManager->persist($this->categories[$name]);
        }
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
    }

    public function testANewOperationRefusesACategoryOfTheOtherDirection(): void
    {
        foreach ([[BankTransaction::TYPE_EXPENSE, 'Salaires', 'Logement', 'une dépense'], [BankTransaction::TYPE_INCOME, 'Logement', 'Salaires', 'une entrée']] as [$type, $wrong, $right, $named]) {
            $fields = ['type' => $type, 'label' => 'Essai ' . $type, 'amount' => '12', 'date' => date('Y-m-d'), 'status' => BankTransaction::STATUS_REAL];
            $this->submit('/bank/transactions/new', 'bank_transaction', $fields, $wrong);
            self::assertStringContainsString('La catégorie « ' . $wrong . ' » ne convient pas à ' . $named, $this->client->getCrawler()->filter('main')->text());
            self::assertCount(0, $this->entityManager->getRepository(BankTransaction::class)->findBy(['type' => $type]));

            $this->submit('/bank/transactions/new', 'bank_transaction', $fields, $right);
            self::assertResponseRedirects();
            self::assertCount(1, $this->entityManager->getRepository(BankTransaction::class)->findBy(['type' => $type]));
        }
    }

    public function testARefundTakesAnExpenseCategory(): void
    {
        $fields = ['type' => BankTransaction::TYPE_INCOME, 'nature' => BankTransaction::NATURE_REFUND, 'label' => 'Retour', 'amount' => '12', 'date' => date('Y-m-d'), 'status' => BankTransaction::STATUS_REAL];
        $this->submit('/bank/transactions/new', 'bank_transaction', $fields, 'Salaires');
        self::assertStringContainsString('La catégorie « Salaires » ne convient pas à un remboursement : choisissez-en une dans « Dépenses » ou « Neutres ».', $this->client->getCrawler()->filter('main')->text());
        self::assertCount(0, $this->entityManager->getRepository(BankTransaction::class)->findAll());

        $this->submit('/bank/transactions/new', 'bank_transaction', $fields, 'Logement');
        self::assertResponseRedirects();
        $stored = $this->entityManager->getRepository(BankTransaction::class)->findOneBy([]);
        self::assertSame([BankTransaction::NATURE_REFUND, 'Logement'], [$stored?->getNature(), $stored?->getCategory()?->getName()]);
    }

    /** Une categorie neutre convient aux deux sens; un emprunt recu accepte aussi une categorie de depense. */
    public function testNeutralCategoriesAndLoansAreAccepted(): void
    {
        $this->entityManager->persist((new BankCategory())->setUser($this->user)->setName('Divers')->setType(BankCategory::TYPE_NEUTRAL));
        $this->entityManager->flush();
        $cases = [
            [BankTransaction::TYPE_EXPENSE, '', 'Divers'],
            [BankTransaction::TYPE_INCOME, '', 'Divers'],
            [BankTransaction::TYPE_INCOME, BankTransaction::NATURE_REFUND, 'Divers'],
            [BankTransaction::TYPE_INCOME, BankTransaction::NATURE_LOAN, 'Logement'],
        ];
        foreach ($cases as $index => [$type, $nature, $category]) {
            $this->submit('/bank/transactions/new', 'bank_transaction', ['type' => $type, 'nature' => $nature, 'label' => 'Essai', 'amount' => '12', 'date' => date('Y-m-d'), 'status' => BankTransaction::STATUS_REAL], $category);
            self::assertResponseRedirects();
            self::assertCount($index + 1, $this->entityManager->getRepository(BankTransaction::class)->findAll());
        }
    }

    public function testAnExistingOperationKeepsItsCategoryUntilItsDirectionChanges(): void
    {
        $operation = $this->operation(-20.0, 'Salaires');
        $spent = $this->operation(-21.0, 'Logement');
        $url = '/bank/transactions/' . $operation->getPublicId() . '/edit';
        $this->submit($url, 'bank_transaction', ['label' => 'Renommee']);
        self::assertResponseRedirects();
        $operation = $this->reload($operation);
        self::assertSame('Salaires', $operation->getCategory()?->getName());

        // Une autre categorie du mauvais type est refusee, comme la categorie gardee quand le sens change.
        $this->submit($url, 'bank_transaction', [], 'Primes');
        self::assertStringContainsString('La catégorie « Primes » ne convient pas à une dépense', $this->client->getCrawler()->filter('main')->text());
        $this->submit('/bank/transactions/' . $spent->getPublicId() . '/edit', 'bank_transaction', ['type' => BankTransaction::TYPE_INCOME]);
        self::assertStringContainsString('La catégorie « Logement » ne convient pas à une entrée', $this->client->getCrawler()->filter('main')->text());
        self::assertSame(['Salaires', -21.0], [$this->reload($operation)->getCategory()?->getName(), $this->reload($spent)->getAmount()]);
    }

    /**
     * Changer la nature d'une entree controle aussi sa categorie; enregistree sans changement, elle garde ce qu'elle
     * porte.
     */
    public function testAChangeOfNatureChecksTheCategory(): void
    {
        $refund = $this->operation(20.0, 'Logement')->setNature(BankTransaction::NATURE_REFUND);
        $legacy = $this->operation(21.0, 'Logement')->setNature(BankTransaction::NATURE_INCOME);
        $this->entityManager->flush();
        $url = '/bank/transactions/' . $refund->getPublicId() . '/edit';
        $this->submit($url, 'bank_transaction', ['nature' => BankTransaction::NATURE_INCOME]);
        self::assertStringContainsString('La catégorie « Logement » ne convient pas à une entrée : choisissez-en une dans', $this->client->getCrawler()->filter('main')->text());
        self::assertSame(BankTransaction::NATURE_REFUND, $this->reload($refund)->getNature());

        foreach ([[$url, ['nature' => '']], ['/bank/transactions/' . $legacy->getPublicId() . '/edit', ['label' => 'Renommee']]] as [$address, $fields]) {
            $this->submit($address, 'bank_transaction', $fields);
            self::assertResponseRedirects();
        }
        self::assertSame([BankTransaction::NATURE_REFUND, BankTransaction::NATURE_INCOME], [$this->reload($refund)->getNature(), $this->reload($legacy)->getNature()]);
        $this->submit($url, 'bank_transaction', ['nature' => BankTransaction::NATURE_INCOME], 'Salaires');
        self::assertResponseRedirects();
        self::assertSame(BankTransaction::NATURE_INCOME, $this->reload($refund)->getNature());
    }

    /** Une operation ventilee garde son sens, et sa ventilation convient a sa nature. */
    public function testASplitOperationKeepsItsDirection(): void
    {
        $cases = [];
        foreach ([[-30.0, null], [31.0, BankTransaction::NATURE_REFUND]] as [$amount, $nature]) {
            $operation = $this->operation($amount, 'Logement')->setNature($nature);
            foreach (['Logement', 'Loisirs'] as $name) {
                $this->entityManager->persist((new BankTransactionSplit())->setUser($this->user)->setTransaction($operation)->setCategory($this->categories[$name])->setAmount($amount / 2)->setEncryptedLabel($this->encrypt($name)));
            }
            $cases[] = $operation;
        }
        $this->entityManager->flush();
        $this->submit('/bank/transactions/' . $cases[0]->getPublicId() . '/edit', 'bank_transaction', ['type' => BankTransaction::TYPE_INCOME, 'nature' => BankTransaction::NATURE_REFUND]);
        self::assertStringContainsString('supprimez sa ventilation avant de changer son type', $this->client->getCrawler()->filter('main')->text());
        $this->submit('/bank/transactions/' . $cases[1]->getPublicId() . '/edit', 'bank_transaction', ['nature' => BankTransaction::NATURE_INCOME], 'Salaires');
        self::assertStringContainsString('sa ventilation ne convient pas à cette nature', $this->client->getCrawler()->filter('main')->text());
        self::assertSame([[-30.0, null], [31.0, BankTransaction::NATURE_REFUND]], array_map(fn (BankTransaction $operation): array => [$this->reload($operation)->getAmount(), $this->reload($operation)->getNature()], $cases));
    }

    public function testARecurrenceFollowsTheSameRule(): void
    {
        $fields = ['type' => BankTransaction::TYPE_EXPENSE, 'label' => 'Loyer', 'amount' => '500', 'frequency' => BankRecurringRule::FREQUENCY_MONTHLY, 'startDate' => date('Y-m-d')];
        $this->submit('/bank/recurring', 'bank_recurring_rule', $fields, 'Salaires');
        self::assertStringContainsString('La catégorie « Salaires » ne convient pas à une dépense', $this->client->getCrawler()->filter('main')->text());
        self::assertCount(0, $this->entityManager->getRepository(BankRecurringRule::class)->findAll());
        $this->submit('/bank/recurring', 'bank_recurring_rule', $fields, 'Logement');
        self::assertResponseRedirects();

        $rule = $this->entityManager->getRepository(BankRecurringRule::class)->findOneBy([]);
        self::assertInstanceOf(BankRecurringRule::class, $rule);
        $rule->setCategory($this->entityManager->getRepository(BankCategory::class)->findOneBy(['name' => 'Salaires']));
        $this->entityManager->flush();
        $this->submit('/bank/recurring/' . $rule->getPublicId() . '/edit', 'bank_recurring_rule', ['label' => 'Loyer revu']);
        self::assertResponseRedirects();
        self::assertSame('Salaires', $this->entityManager->getRepository(BankRecurringRule::class)->findOneBy(['publicId' => $rule->getPublicId()])?->getCategory()?->getName());
    }

    public function testASplitOffersAndAcceptsTheCategoriesOfTheOperation(): void
    {
        $operation = $this->operation(-30.0, 'Logement');
        foreach ([['Salaires', -10.0], ['Loisirs', -20.0]] as [$name, $amount]) {
            $this->entityManager->persist((new BankTransactionSplit())->setUser($this->user)->setTransaction($operation)->setCategory($this->categories[$name])->setAmount($amount)->setEncryptedLabel($this->encrypt($name)));
        }
        // Une categorie archivee depuis reste portee par sa ligne.
        $this->categories['Loisirs']->archive();
        $this->entityManager->flush();
        $url = '/bank/transactions/' . $operation->getPublicId() . '/split';

        $page = $this->client->request('GET', $url);
        $offered = static fn (string $selector): array => $page->filter($selector . ' option:not([value=""])')->each(static fn ($option): string => $option->text());
        self::assertSame(['Logement'], $offered('template select[data-name="category"]'));
        self::assertSame(['Logement', 'Salaires'], $offered('#split-category-0'));
        self::assertSame(['Loisirs', 'Logement'], array_reverse($offered('#split-category-1')));

        $this->client->submit($page->selectButton('Enregistrer la ventilation')->form());
        self::assertResponseRedirects('/bank/transactions/' . $operation->getPublicId() . '/edit');
        self::assertSame(['Loisirs', 'Salaires'], $this->splitNames($operation));

        $page = $this->client->request('GET', $url);
        $form = $page->selectButton('Enregistrer la ventilation')->form();
        $form->disableValidation();
        $form['lines[1][category]'] = $this->categories['Primes']->getPublicId();
        $this->client->submit($form);
        self::assertStringContainsString('La catégorie « Primes » ne convient pas à une dépense', implode(' ', array_merge(...array_values(json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true, 512, JSON_THROW_ON_ERROR)))));
        self::assertSame(['Loisirs', 'Salaires'], $this->splitNames($operation));
    }

    /** @return list<string> */
    private function splitNames(BankTransaction $operation): array
    {
        $this->entityManager->clear();
        $names = array_map(static fn (BankTransactionSplit $split): string => (string) $split->getCategory()?->getName(), $this->entityManager->getRepository(BankTransactionSplit::class)->findBy(['transaction' => $operation->getId()]));
        sort($names);

        return $names;
    }

    /** @param array<string, string> $fields */
    private function submit(string $url, string $name, array $fields, ?string $category = null): void
    {
        $page = $this->client->request('GET', $url);
        $form = $page->filter('form[name="' . $name . '"]')->form();
        foreach ($fields as $field => $value) {
            $form[$name . '[' . $field . ']'] = $value;
        }
        if ($category !== null) {
            $form[$name . '[category]'] = $page->filter('select[name="' . $name . '[category]"] option')->reduce(static fn ($option): bool => $option->text() === $category)->attr('value');
        }
        $this->client->submit($form);
    }

    private function operation(float $amount, string $category): BankTransaction
    {
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setCategory($this->categories[$category])->setDate(new \DateTime('-2 days'))
            ->setEncryptedLabel($this->encrypt('Operation'))->setSignedAmount($amount)->setStatus(BankTransaction::STATUS_REAL)->setSource(BankTransaction::SOURCE_MANUAL);
        $this->entityManager->persist($operation);
        $this->entityManager->flush();

        return $operation;
    }

    private function reload(BankTransaction $operation): BankTransaction
    {
        $stored = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['publicId' => $operation->getPublicId()]);
        self::assertInstanceOf(BankTransaction::class, $stored);
        $this->entityManager->refresh($stored);

        return $stored;
    }

    private function encrypt(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }
}
