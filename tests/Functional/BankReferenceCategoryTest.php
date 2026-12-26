<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Service\BankCategorySeeder;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Categories de la Banque prises d'office: virements internes et versements de garde. */
final class BankReferenceCategoryTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private int $userId;
    /** @var array<string, string> identifiants publics des comptes et du paiement */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->entityManager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);

        $user = (new User())->setUsername('reference')->setEmail('reference@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($user);
        foreach (['source' => BankAccount::TYPE_CURRENT, 'target' => BankAccount::TYPE_SAVINGS] as $key => $type) {
            $account = (new BankAccount())->setUser($user)->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt($key))
                ->setType($type)->setInitialBalance(500)->setInitialBalanceDate(new \DateTime('-1 year'));
            $this->entityManager->persist($account);
            $this->ids[$key] = $account->getPublicId();
        }
        $payment = (new MonthlyPayment())->setUser($user)->setNannySnapshotKey('garde-test')->setNannyDisplayName('Garde test')->setMonth('2026-06')->setTotalAmount(100);
        $this->entityManager->persist($payment);
        $this->ids['payment'] = $payment->getPublicId();
        $this->entityManager->flush();
        $this->userId = (int) $user->getId();
        $this->client->loginUser($user);
    }

    public function testANewAccountRefersToTheProvidedCategoriesWhateverTheirName(): void
    {
        static::getContainer()->get(BankCategorySeeder::class)->ensureForUser($this->user());
        $this->rename('Virement interne', 'Entre comptes');
        $this->rename('Nounou', 'Garde');

        $this->transfer();
        self::assertSame(['Entre comptes', 'Entre comptes'], $this->transferCategories());
        $this->installment();
        self::assertSame(['Garde'], $this->nannyCategories());
        $this->client->request('GET', '/bank/categories');
        self::assertSelectorNotExists('[data-reference-question]');
    }

    public function testTheFirstUseStoresTheSingleCategoryOfThatName(): void
    {
        $this->category('Virement interne', BankCategory::TYPE_TRANSFER);
        $this->category('Nounou', BankCategory::TYPE_EXPENSE);
        $this->transfer();
        $this->installment();
        $this->rename('Virement interne', 'Entre comptes');
        $this->rename('Nounou', 'Garde');

        $this->transfer();
        self::assertSame(array_fill(0, 4, 'Entre comptes'), $this->transferCategories());
        $this->installment();
        self::assertSame(['Garde', 'Garde'], $this->nannyCategories());
    }

    /** @dataProvider unresolved */
    public function testAnUnresolvedCategoryIsAskedAndNothingIsWritten(string $case, string $reason): void
    {
        $this->prepare($case);

        $this->client->request('GET', '/bank/transfers/new');
        self::assertSelectorTextContains('[data-reference-notice="transfer"]', $reason);
        $this->transfer();
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Rien n\'a été enregistré', $this->said());
        self::assertSame([], $this->transferCategories());

        $this->quickTransfer();
        self::assertStringContainsString('Rien n\'a été enregistré', $this->said());
        self::assertSame([], $this->transferCategories());

        $crawler = $this->client->request('GET', '/monthly-payment/show/' . $this->ids['payment']);
        self::assertSelectorTextContains('[data-reference-notice="nanny"]', $reason);
        self::assertCount(0, $crawler->filter('select[name="bank_category"] option[selected]'), 'Aucune categorie preselectionnee.');
        $this->installment();
        self::assertSame([], $this->nannyCategories());
        self::assertSame(0, $this->rows(MonthlyPaymentInstallment::class), 'Aucun versement sans son operation.');
        $flashes = json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true);
        self::assertStringContainsString('Rien n\'a été enregistré', implode(' ', $flashes['error'] ?? []));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unresolved(): iterable
    {
        yield 'archivee' => ['archived', 'est archivée'];
        yield 'absente' => ['missing', 'Aucune catégorie'];
        yield 'deux candidates' => ['twice', 'Plusieurs catégories'];
    }

    public function testTheChosenCategoryIsUsedFromThenOn(): void
    {
        $this->prepare('archived');
        $transfer = $this->category('Mouvements', BankCategory::TYPE_TRANSFER);
        $expense = $this->category('Garde', BankCategory::TYPE_EXPENSE);

        $crawler = $this->client->request('GET', '/bank/categories');
        self::assertSelectorCount(2, '[data-reference-question]');
        self::assertCount(0, $crawler->filter('[data-reference-question] option[selected]'));
        // Une categorie d'un autre type n'est pas acceptee.
        $token = (string) $crawler->filter('[data-reference-question="transfer"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/bank/categories/reference/transfer', ['_token' => $token, 'category' => $expense]);
        $this->client->request('GET', '/bank/categories');
        self::assertSelectorCount(2, '[data-reference-question]');

        foreach (['transfer' => $transfer, 'nanny' => $expense] as $role => $category) {
            $token = (string) $this->client->request('GET', '/bank/categories')->filter('[data-reference-question="' . $role . '"] input[name="_token"]')->attr('value');
            $this->client->request('POST', '/bank/categories/reference/' . $role, ['_token' => $token, 'category' => $category]);
            self::assertResponseRedirects('/bank/categories');
        }
        $this->client->followRedirect();
        self::assertSelectorNotExists('[data-reference-question]');

        $this->transfer();
        self::assertSame(['Mouvements', 'Mouvements'], $this->transferCategories());
        $this->installment();
        self::assertSame(['Garde'], $this->nannyCategories());
    }

    public function testEditingATransferNeverErasesItsCategory(): void
    {
        $this->category('Virement interne', BankCategory::TYPE_TRANSFER);
        $this->transfer();
        $this->rename('Virement interne', 'Entre comptes');
        $this->edit('Renomme');
        self::assertSame(['Entre comptes', 'Entre comptes'], $this->transferCategories());

        $this->archive('Entre comptes');
        $this->client->request('GET', '/bank/transactions/' . $this->transferId() . '/edit');
        self::assertSelectorTextContains('[data-reference-notice="transfer"]', 'est archivée');
        $this->edit('Archive');
        self::assertStringContainsString('Rien n\'a été enregistré', $this->said());
        self::assertSame(['Entre comptes', 'Entre comptes'], $this->transferCategories());
        self::assertSame('Renomme', $this->label());
    }

    public function testACategoryChosenForOnePaymentIsUsedAndAnArchivedOneIsRefused(): void
    {
        $this->prepare('archived');
        $archived = $this->entityManager->getRepository(BankCategory::class)->findOneBy(['name' => 'Nounou'])->getPublicId();
        $this->installment($archived);
        self::assertSame(0, $this->rows(MonthlyPaymentInstallment::class));
        self::assertSame([], $this->nannyCategories());

        $this->installment($this->category('Garde', BankCategory::TYPE_EXPENSE));
        self::assertSame(['Garde'], $this->nannyCategories());
    }

    /** La categorie d'un autre compte, du bon type et en service: refusee comme reference et pour un versement. */
    public function testACategoryOfAnotherAccountIsRefused(): void
    {
        $this->prepare('archived');
        // Le formulaire de choix ne s'affiche que si le compte a lui-meme une categorie du bon type.
        $this->category('Mouvements', BankCategory::TYPE_TRANSFER);
        $own = $this->category('Garde', BankCategory::TYPE_EXPENSE);
        $other = (new User())->setUsername('voisin')->setEmail('voisin@example.test')->setPassword('hash')->setEmailVerified(true);
        $foreign = [
            'transfer' => (new BankCategory())->setUser($other)->setName('Mouvements')->setType(BankCategory::TYPE_TRANSFER),
            'nanny' => (new BankCategory())->setUser($other)->setName('Garde')->setType(BankCategory::TYPE_EXPENSE),
        ];
        foreach ([$other, ...array_values($foreign)] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $references = fn (): array => array_map(intval(...), (array) $this->entityManager->getConnection()->fetchNumeric('SELECT transfer_bank_category_id, nanny_bank_category_id FROM user WHERE id = ?', [$this->userId]));
        $before = $references();
        foreach ($foreign as $role => $category) {
            $token = (string) $this->client->request('GET', '/bank/categories')->filter('[data-reference-question="' . $role . '"] input[name="_token"]')->attr('value');
            $this->client->request('POST', '/bank/categories/reference/' . $role, ['_token' => $token, 'category' => $category->getPublicId()]);
            self::assertSame($before, $references(), $role);
            $this->client->request('GET', '/bank/categories');
            self::assertSelectorCount(2, '[data-reference-question]');
            self::assertStringNotContainsString($category->getPublicId(), (string) $this->client->getResponse()->getContent());
        }
        $this->installment($foreign['nanny']->getPublicId());
        self::assertSame([0, []], [$this->rows(MonthlyPaymentInstallment::class), $this->nannyCategories()]);
        // La meme demande avec une categorie du compte passe: le refus tient bien au proprietaire.
        $this->installment($own);
        self::assertSame(['Garde'], $this->nannyCategories());
    }

    /** L'utilisateur est conserve en session: ses references ne doivent pas empecher de le relire. */
    public function testAUserWithReferencesIsSerializable(): void
    {
        static::getContainer()->get(BankCategorySeeder::class)->ensureForUser($this->user());
        $this->transfer();
        $this->entityManager->clear();
        $user = $this->user();
        $copy = unserialize(serialize($user));
        self::assertInstanceOf(User::class, $copy);
        self::assertSame($user->getUserIdentifier(), $copy->getUserIdentifier());
        $this->client->request('GET', '/bank/categories');
        self::assertResponseIsSuccessful();
    }

    private function prepare(string $case): void
    {
        foreach (['Virement interne' => BankCategory::TYPE_TRANSFER, 'Nounou' => BankCategory::TYPE_EXPENSE] as $name => $type) {
            if ($case === 'missing') {
                continue;
            }
            $this->category($name, $type);
            if ($case === 'twice') {
                $this->category(mb_strtoupper($name), $type);
            }
        }
        if ($case === 'archived') {
            $user = $this->user();
            $repository = $this->entityManager->getRepository(BankCategory::class);
            $user->setTransferBankCategory($repository->findOneBy(['name' => 'Virement interne']))->setNannyBankCategory($repository->findOneBy(['name' => 'Nounou']));
            $this->entityManager->flush();
            $this->archive('Virement interne');
            $this->archive('Nounou');
        }
    }

    private function transfer(): void
    {
        $crawler = $this->client->request('GET', '/bank/transfers/new');
        $form = $crawler->filter('form[name="bank_transfer"]')->form();
        $this->fillAccounts($crawler, 'bank_transfer[source]', 'bank_transfer[target]', $form);
        $form['bank_transfer[label]'] = 'Mouvement';
        $form['bank_transfer[amount]'] = '10';
        $this->client->submit($form);
    }

    private function quickTransfer(): void
    {
        $crawler = $this->client->request('GET', '/bank/transactions/new');
        $form = $crawler->filter('form[name="bank_transaction"]')->form();
        $this->fillAccounts($crawler, 'bank_transaction[account]', 'bank_transaction[targetAccount]', $form);
        $form['bank_transaction[type]'] = 'internal_transfer';
        $form['bank_transaction[label]'] = 'Mouvement';
        $form['bank_transaction[amount]'] = '10';
        $this->client->submit($form);
    }

    private function fillAccounts(\Symfony\Component\DomCrawler\Crawler $crawler, string $source, string $target, \Symfony\Component\DomCrawler\Form $form): void
    {
        foreach ([$source => 'source', $target => 'target'] as $field => $label) {
            $form[$field] = $crawler->filter('select[name="' . $field . '"] option')->reduce(static fn ($option): bool => trim($option->text()) === $label)->attr('value');
        }
    }

    private function edit(string $label): void
    {
        $form = $this->client->request('GET', '/bank/transactions/' . $this->transferId() . '/edit')->filter('form[name="bank_transaction"]')->form();
        $form['bank_transaction[label]'] = $label;
        $this->client->submit($form);
    }

    private function installment(string $category = ''): void
    {
        $page = $this->client->request('GET', '/monthly-payment/show/' . $this->ids['payment']);        $token = (string) $page->filter('form[action$="/installments"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/monthly-payment/' . $this->ids['payment'] . '/installments', [
            '_token' => $token, 'amount' => '5', 'paid_on' => '2026-06-30', 'mode' => 'transfer', 'report_to_bank' => '1',
            'bank_account' => $this->ids['source'], 'bank_category' => $category, 'bank_label' => 'Garde',
        ]);
        // Refuse, le versement revient sur sa page sans redirection.
        if ($this->client->getResponse()->isRedirect()) {
            self::assertResponseRedirects('/monthly-payment/show/' . $this->ids['payment']);
        } else {
            self::assertResponseIsSuccessful();
        }
    }

    /** Texte de la derniere page, messages compris. */
    private function said(): string
    {
        return html_entity_decode((string) $this->client->getResponse()->getContent(), \ENT_QUOTES | \ENT_HTML5);
    }

    private function user(): User
    {
        return $this->entityManager->find(User::class, $this->userId);
    }

    private function category(string $name, string $type): string
    {
        $category = (new BankCategory())->setUser($this->user())->setName($name)->setType($type);
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category->getPublicId();
    }

    private function rename(string $from, string $to): void
    {
        $this->entityManager->clear();
        $this->entityManager->getRepository(BankCategory::class)->findOneBy(['name' => $from])->setName($to);
        $this->entityManager->flush();
    }

    private function archive(string $name): void
    {
        $this->entityManager->clear();
        $this->entityManager->getRepository(BankCategory::class)->findOneBy(['name' => $name])->archive();
        $this->entityManager->flush();
    }

    /** @return list<BankTransaction> */
    private function operations(string $source): array
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(BankTransaction::class)->findBy(['source' => $source], ['id' => 'ASC']);
    }

    /** @return list<string|null> */
    private function transferCategories(): array
    {
        return array_map(static fn (BankTransaction $row): ?string => $row->getCategory()?->getName(), $this->operations(BankTransaction::SOURCE_TRANSFER));
    }

    /** @return list<string|null> */
    private function nannyCategories(): array
    {
        return array_map(static fn (BankTransaction $row): ?string => $row->getCategory()?->getName(), $this->operations(BankTransaction::SOURCE_KIDCARE));
    }

    private function transferId(): string
    {
        return $this->operations(BankTransaction::SOURCE_TRANSFER)[0]->getPublicId();
    }

    private function label(): ?string
    {
        return static::getContainer()->get(BankEncryptionService::class)->decrypt($this->operations(BankTransaction::SOURCE_TRANSFER)[0]->getEncryptedLabel());
    }

    /** @param class-string $class */
    private function rows(string $class): int
    {
        return $this->entityManager->getRepository($class)->count([]);
    }
}
