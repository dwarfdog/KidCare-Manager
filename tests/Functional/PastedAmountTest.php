<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseSettings;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankAccountManager;
use App\Service\BankEncryptionService;
use App\Service\BankTransactionFinder;
use App\Service\BankTransactionSplitManager;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Un montant copie d'une page (« 1 234,56 € », espaces insecables) se lit dans les champs de texte de chaque espace. */
final class PastedAmountTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;
    private BankCategory $category;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = (new User())->setUsername('copie')->setEmail('copie@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(500);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Divers')->setType(BankCategory::TYPE_EXPENSE);
        $this->persist($this->user, $this->account, $this->category);
        $this->client->loginUser($this->user);
    }

    public function testANannyInstallment(): void
    {
        $payment = (new MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde-test')->setNannyDisplayName('Garde test')->setMonth('2026-06');
        $due = (new MonthlyPaymentAdjustment())->setUser($this->user)->setNannySnapshotKey('garde-test')->setKind(MonthlyPaymentAdjustment::KIND_MANUAL)->setLabel('Depart')->setAmount(2000)->setTargetPayment($payment);
        $this->persist($payment, $due);
        $this->send('/monthly-payment/show/' . $payment->getPublicId(), 'form[action$="/installments"]', ['amount' => FrenchNumber::money(1234.56), 'paid_on' => '2026-06-12', 'mode' => 'cash']);
        $this->manager->clear();
        $saved = $this->manager->getRepository(MonthlyPaymentInstallment::class)->findAll();
        self::assertCount(1, $saved);
        self::assertSame(1234.56, (float) $saved[0]->getAmount());
    }

    public function testTheTermsOfALoan(): void
    {
        $loan = $this->loan();
        $id = $loan->getPublicId();
        $this->send('/bank/loans/terms', 'main form[method="post"]', ['loans' => [$id => ['rate' => "3,5\u{00A0}", 'insurance' => FrenchNumber::money(1012.3), 'end_date' => '']]]);
        $loan = $this->reread($loan);
        self::assertSame([3.5, 1012.3], [(float) $loan->getLoanAnnualRate(), (float) $loan->getLoanInsuranceMonthly()]);

        // Un texte illisible est refuse: il ne vide pas le taux enregistre.
        $this->send('/bank/loans/terms', 'main form[method="post"]', ['loans' => [$id => ['rate' => 'environ 3', 'insurance' => '12,00', 'end_date' => '']]]);
        self::assertStringContainsString('« environ 3 » n\'est pas un nombre', $this->said());
        $loan = $this->reread($loan);
        self::assertSame(3.5, (float) $loan->getLoanAnnualRate());

        // Vide, le taux reste facultatif.
        $this->send('/bank/loans/terms', 'main form[method="post"]', ['loans' => [$id => ['rate' => '', 'insurance' => '12,00', 'end_date' => '']]]);
        $loan = $this->reread($loan);
        self::assertNull($loan->getLoanAnnualRate());
    }

    public function testTheLinesOfASplit(): void
    {
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setCategory($this->category)->setDate(new \DateTime('-3 days'))
            ->setEncryptedLabel($this->encrypt('Achat'))->setSignedAmount(1244.56, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL);
        $this->persist($operation);
        $category = $this->category->getPublicId();
        static::getContainer()->get(BankTransactionSplitManager::class)->replace($this->user, $operation, [
            ['label' => 'Un', 'amount' => FrenchNumber::money(1234.56), 'category' => $category],
            ['label' => 'Deux', 'amount' => '10,00 €', 'category' => $category],
        ]);
        $this->manager->flush();
        $amounts = array_map(static fn ($split): float => (float) $split->getAmount(), static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($operation));
        self::assertSame([-1234.56, -10.0], $amounts);
        self::assertTrue(static::getContainer()->get(BankTransactionFinder::class)->matches($operation, FrenchNumber::money(1244.56)));
    }

    public function testTheLeastGainOfARoute(): void
    {
        $this->send('/courses/settings', null, ['routeMinGain' => "12,50\u{202F}€"]);
        $this->manager->clear();
        self::assertSame(12.5, (float) $this->manager->getRepository(CourseSettings::class)->findOneBy([])?->getRouteMinGain());
    }

    public function testDeletingALoanCountsItsPaidInstallments(): void
    {
        $loan = $this->loan();
        foreach ([
            1 => [BankTransaction::STATUS_REAL, 'Le prêt et son unique échéance, déjà réalisée, sont effacés définitivement.'],
            2 => [BankTransaction::STATUS_PLANNED, 'ses 2 échéances sont effacés définitivement, y compris la seule réalisée.'],
            3 => [BankTransaction::STATUS_REAL, 'ses 3 échéances sont effacés définitivement, y compris les 2 réalisées.'],
        ] as $count => [$status, $expected]) {
            $loan = $this->reread($loan);
            $this->manager = static::getContainer()->get(EntityManagerInterface::class);
            $this->persist((new BankTransaction())->setUser($loan->getUser())->setAccount($loan->getLoanDebitAccount())->setLoanAccount($loan)->setDate(new \DateTime('-' . (30 * $count) . ' days'))
                ->setEncryptedLabel($this->encrypt('Echeance'))->setSignedAmount(100, BankTransaction::TYPE_EXPENSE)->setStatus($status));
            $page = $this->client->request('GET', '/bank/loans/' . $loan->getPublicId());
            self::assertStringContainsString($expected, (string) preg_replace('/\s+/u', ' ', $page->filter('#supprimer')->text()));
        }
    }

    private function reread(BankAccount $account): BankAccount
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();

        return $manager->getRepository(BankAccount::class)->findOneBy(['publicId' => $account->getPublicId()]);
    }

    /** @param array<string, mixed> $typed */
    private function send(string $url, ?string $selector, array $typed): void
    {
        $page = $this->client->request('GET', $url);
        $form = ($selector !== null ? $page->filter($selector) : $page->filterXPath('//form[.//*[@name="' . array_key_first($typed) . '"]]'))->form();
        self::assertResponseIsSuccessful();
        $this->client->request('POST', $form->getUri(), array_replace($form->getPhpValues(), $typed));
        if ($this->client->getResponse()->isRedirection()) {
            $this->client->followRedirect();
        }
        self::assertResponseIsSuccessful();
    }

    private function said(): string
    {
        return implode(' ', array_merge([], ...array_values((array) json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true))));
    }

    private function loan(): BankAccount
    {
        $loan = new BankAccount();
        static::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, [
            'name' => 'Maison', 'type' => BankAccount::TYPE_LOAN, 'loanDebitAccount' => $this->account, 'loanCategory' => $this->category, 'loanStart' => BankAccountType::START_STARTED,
            'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000, 'loanReferenceDate' => new \DateTimeImmutable('today'), 'loanMonthlyPayment' => 100, 'loanPaymentDay' => 5,
        ]);
        $this->manager->flush();

        return $loan;
    }

    private function encrypt(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
    }
}
