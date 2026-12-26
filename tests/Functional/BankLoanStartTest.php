<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Repository\BankLoanPostponementRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankAccountManager;
use App\Service\BankDashboardSynchronizer;
use App\Service\BankEncryptionService;
use App\Service\BankLoanCalculator;
use App\Service\BankLoanManager;
use App\Service\BankLoanPostponer;
use App\Service\BankTransactionManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Prets qui commencent plus tard (sans differe ou avec un differe) et report d'une echeance en fin de pret.
 */
final class BankLoanStartTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $account;
    private BankCategory $category;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->today = new \DateTimeImmutable('today');
        $this->user = (new User())->setUsername('loanstart')->setEmail('loanstart@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Compte courant'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(1000);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Credits')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->account);
        $this->entityManager->persist($this->category);
        $this->entityManager->flush();
    }

    // Pret qui commence plus tard.

    public function testLoanStartingLaterCountsItsCapitalButNotItsMonthlyPayment(): void
    {
        $first = $this->today->modify('first day of +2 months')->modify('+4 days');
        $loan = $this->save([
            'name' => 'Voiture',
            'loanStart' => BankAccountType::START_LATER,
            'loanInitialCapital' => 8000,
            'loanFirstPaymentDate' => $first,
            'loanMonthlyPayment' => 150,
            'loanPaymentDay' => 20,
        ]);

        self::assertSame(5, $loan->getLoanPaymentDay(), 'Le jour de prelevement est celui de la premiere echeance.');
        self::assertSame(8000.0, $loan->getLoanReferenceCapital());
        self::assertSame($this->today->format('Y-m-d'), $loan->getLoanReferenceDate()?->format('Y-m-d'));
        foreach ($this->installments($loan) as $installment) {
            self::assertGreaterThanOrEqual($first->format('Y-m-d'), $installment->getDate()->format('Y-m-d'), 'Aucune echeance avant la premiere.');
        }

        $row = $this->calculator()->describe($loan);
        self::assertSame(BankLoanCalculator::PHASE_UPCOMING, $row['phase']);
        self::assertSame(0.0, $row['current_monthly']);
        self::assertSame($first->format('Y-m-d'), $row['starts_on']?->format('Y-m-d'));
        self::assertSame($first->format('Y-m-d'), $row['next_payment_date']?->format('Y-m-d'));

        $overview = $this->calculator()->overview($this->user);
        self::assertSame(0.0, $overview['totals']['monthly'], 'La mensualite ne compte qu\'a partir de la premiere echeance.');
        self::assertSame(8000.0, $overview['totals']['remaining'], 'Le capital compte des maintenant.');
        self::assertSame(['Voiture'], array_column($overview['totals']['upcoming'], 'name'));
    }

    public function testFirstPaymentDateMustBeInTheFuture(): void
    {
        $messages = $this->violations([
            'type' => BankAccount::TYPE_LOAN,
            'loanStart' => BankAccountType::START_LATER,
            'loanInitialCapital' => 8000,
            'loanFirstPaymentDate' => $this->today,
        ]);
        self::assertCount(1, $messages);
        self::assertStringContainsString('dans le futur', $messages[0]);
    }

    /** Une echeance qui paie un ticket ne descend pas sous son montant quand la mensualite baisse; les autres suivent. */
    public function testAnInstallmentThatPaysAReceiptIsNotLoweredUnderIt(): void
    {
        $loan = $this->loan('Cuisine');
        $first = $this->installments($loan)[0];
        $receipt = (new CourseReceipt())->setUser($this->user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_CONFIRMED)->setPurchaseDate($first->getDate())->setTotalAmount(100);
        $receipt->addPayment((new CourseReceiptPayment())->setUser($this->user)->setAmount(100)->setAccount($this->account)->setBankTransaction($first));
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();
        $loan->setLoanMonthlyPayment(80);
        $this->entityManager->flush();
        $this->synchronize();
        $amounts = array_map(static fn (BankTransaction $installment): float => $installment->getAmount(), $this->installments($loan));
        self::assertSame([-100.0, -80.0], array_slice($amounts, 0, 2));
    }

    // Differe.

    public function testTotalDeferralAddsInterestToCapitalAndDebitsNothing(): void
    {
        $loan = $this->deferralLoan(interestPaid: false, payment: null);

        self::assertSame(10000.0, $loan->getLoanReferenceCapital());
        self::assertSame($this->today->modify('-50 days')->format('Y-m-d'), $loan->getLoanReferenceDate()?->format('Y-m-d'), 'Le capital de depart est constate au versement des fonds.');
        $row = $this->calculator()->describe($loan);
        self::assertSame(BankLoanCalculator::PHASE_DEFERRAL, $row['phase']);
        self::assertSame(0.0, $row['current_monthly'], 'Differe total: rien n\'est preleve.');
        self::assertGreaterThan(10000.0, $row['remaining'], 'Les interets du differe deja passe s\'ajoutent au capital.');
        self::assertSame(4, $row['deferral']['months']);

        $deferralRows = array_values(array_filter($row['schedule'], static fn (array $item): bool => $item['kind'] === BankLoanCalculator::KIND_DEFERRAL));
        self::assertNotEmpty($deferralRows);
        foreach ($deferralRows as $item) {
            self::assertSame(0.0, (float) $item['payment']);
            self::assertGreaterThan(0.0, (float) $item['capitalized']);
        }
        $firstCapital = $row['first_capital_date'];
        self::assertInstanceOf(\DateTimeImmutable::class, $firstCapital);
        foreach ($this->installments($loan) as $installment) {
            self::assertGreaterThanOrEqual($firstCapital->format('Y-m-d'), $installment->getDate()->format('Y-m-d'), 'Aucune operation pendant un differe total.');
            self::assertSame(-200.0, $installment->getAmount());
        }

        // Un mois de differe ne se reporte pas.
        $this->expectExceptionMessage('différé');
        $this->postponer()->postpone($this->user, $loan, $row['deferral']['until']->format('Y-m'));
    }

    public function testPartialDeferralPlansItsDebitsAndCountsThemAsMonthlyPayment(): void
    {
        $loan = $this->deferralLoan(interestPaid: true, payment: 30);

        $row = $this->calculator()->describe($loan);
        self::assertSame(BankLoanCalculator::PHASE_DEFERRAL, $row['phase']);
        self::assertSame(30.0, $row['current_monthly']);
        self::assertSame(10000.0, $row['remaining'], 'Interets payes: le capital ne bouge pas pendant le differe.');

        $deferralDebits = array_values(array_filter(
            $this->installments($loan),
            fn (BankTransaction $transaction): bool => str_contains($this->manager()->label($transaction), '(différé)'),
        ));
        self::assertNotEmpty($deferralDebits, 'Les prelevements du differe sont des operations prevues.');
        foreach ($deferralDebits as $debit) {
            self::assertSame(-30.0, $debit->getAmount());
            self::assertLessThanOrEqual($row['deferral']['until']->format('Y-m-d'), $debit->getDate()->format('Y-m-d'));
        }

        $overview = $this->calculator()->overview($this->user);
        self::assertSame(30.0, $overview['totals']['monthly']);
        self::assertSame([['name' => 'Travaux', 'amount' => 30.0]], $overview['totals']['deferral']);
    }

    public function testDeferralNeedsTheRateWhenInterestIsAddedToCapital(): void
    {
        $messages = $this->violations([
            'type' => BankAccount::TYPE_LOAN,
            'loanStart' => BankAccountType::START_DEFERRAL,
            'loanInitialCapital' => 10000,
            'loanFundsDate' => $this->today,
            'loanDeferralMonths' => 6,
            'loanPaymentDay' => 1,
            'loanAnnualRate' => null,
            'loanDeferralInsuranceToCapital' => 'none',
        ]);
        self::assertCount(1, $messages);
        self::assertStringContainsString('taux annuel', $messages[0]);
    }

    // Report en fin de pret.

    public function testPostponingAnInstallmentKeepsTheCapitalAndEndsTheLoanOneMonthLater(): void
    {
        $loan = $this->loan('Maison');
        $loan->setLoanEndDate(\DateTime::createFromImmutable($this->today->modify('+50 months')));
        $this->entityManager->flush();
        $endDate = $loan->getLoanEndDate()?->format('Y-m-d');
        $before = $this->calculator()->describe($loan);
        $installment = $this->installments($loan)[0];
        $month = $installment->getOccurrenceDate()?->format('Y-m');
        self::assertNotNull($month);

        $postponement = $this->postponer()->postpone($this->user, $loan, $month);

        $after = $this->calculator()->describe($loan);
        self::assertTrue($installment->isArchived(), 'L\'echeance reportee est retiree.');
        self::assertSame($before['remaining'], $after['remaining'], 'Le capital ne bouge pas.');
        self::assertSame($before['months_left'], $after['months_left'], 'Le nombre d\'echeances a payer ne change pas.');
        self::assertSame(
            $before['computed_end_date']?->modify('first day of next month')->format('Y-m'),
            $after['computed_end_date']?->format('Y-m'),
            'Le pret se termine un mois plus tard.',
        );
        self::assertSame($this->today->modify('+50 months')->modify('+1 month')->format('Y-m'), $loan->getLoanEndDate()?->format('Y-m'), 'La date de fin saisie recule d\'un mois.');
        self::assertSame([$month], array_column($after['postponed'], 'month'));
        self::assertNotContains($month, array_map(static fn (BankTransaction $t): ?string => $t->getOccurrenceDate()?->format('Y-m'), $this->installments($loan)), 'Le mois reporte n\'est pas recree.');
        self::assertNotContains($installment, self::getContainer()->get(BankTransactionRepository::class)->findArchivedForUser($this->user), 'Une echeance reportee n\'apparait pas dans les Archives.');

        $this->synchronize();
        self::assertNotContains($month, array_map(static fn (BankTransaction $t): ?string => $t->getOccurrenceDate()?->format('Y-m'), $this->installments($loan)));

        $this->expectExceptionMessage('déjà reportée');
        try {
            $this->postponer()->postpone($this->user, $loan, $month);
        } finally {
            $this->postponer()->undo($this->user, $loan, $postponement);
            self::assertFalse($installment->isArchived(), 'Annuler le report remet l\'echeance.');
            self::assertSame($endDate, $loan->getLoanEndDate()?->format('Y-m-d'), 'La date de fin saisie reprend sa place.');
            self::assertSame($before['computed_end_date']?->format('Y-m'), $this->calculator()->describe($loan)['computed_end_date']?->format('Y-m'));
            self::assertSame([], self::getContainer()->get(BankLoanPostponementRepository::class)->findForLoan($loan));
        }
    }

    public function testAProjectedInstallmentCanBePostponed(): void
    {
        $loan = $this->loan('Maison');
        $row = $this->calculator()->describe($loan);
        $projected = null;
        foreach ($row['schedule'] as $item) {
            if ($item['kind'] === BankLoanCalculator::KIND_CAPITAL && $item['transaction'] === null) {
                $projected = $item;
                break;
            }
        }
        self::assertNotNull($projected);

        $postponement = $this->postponer()->postpone($this->user, $loan, $projected['occurrence']->format('Y-m'));

        self::assertNull($postponement->getTransaction());
        self::assertSame(round((float) $projected['payment'], 2), $postponement->getAmount());
        $after = $this->calculator()->describe($loan);
        self::assertSame($row['months_left'], $after['months_left']);
        self::assertSame($row['computed_end_date']?->modify('first day of next month')->format('Y-m'), $after['computed_end_date']?->format('Y-m'));
    }

    public function testAVerifiedInstallmentIsNotPostponed(): void
    {
        $loan = $this->loan('Maison');
        $installment = $this->installments($loan)[0];
        $installment->setStatus(BankTransaction::STATUS_REAL)->markVerified();
        $this->entityManager->flush();

        $this->expectExceptionMessage('vérifiée');
        $this->postponer()->postpone($this->user, $loan, (string) $installment->getOccurrenceDate()?->format('Y-m'));
    }

    public function testDeletingALoanRemovesItsPostponements(): void
    {
        $loan = $this->loan('Maison');
        $this->postponer()->postpone($this->user, $loan, (string) $this->installments($loan)[0]->getOccurrenceDate()?->format('Y-m'));
        $loanId = $loan->getId();

        self::getContainer()->get(BankLoanManager::class)->delete($this->user, $loan);
        $this->entityManager->flush();

        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_loan_postponement WHERE loan_id = ?', [$loanId]));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_transaction WHERE loan_account_id = ?', [$loanId]));
    }

    // Outils.

    private function loan(string $name): BankAccount
    {
        $day = (int) $this->today->modify('+1 day')->format('j');

        return $this->save([
            'name' => $name,
            'loanStart' => BankAccountType::START_STARTED,
            'loanInitialCapital' => 5000,
            'loanReferenceCapital' => 5000,
            'loanReferenceDate' => $this->today,
            'loanMonthlyPayment' => 100,
            'loanPaymentDay' => $day > 28 ? 1 : $day,
        ]);
    }

    private function deferralLoan(bool $interestPaid, ?float $payment): BankAccount
    {
        return $this->save([
            'name' => 'Travaux',
            'loanStart' => BankAccountType::START_DEFERRAL,
            'loanInitialCapital' => 10000,
            'loanFundsDate' => $this->today->modify('-50 days'),
            'loanDeferralMonths' => 4,
            'loanPaymentDay' => 1,
            'loanAnnualRate' => 3.6,
            'loanMonthlyPayment' => 200,
            'loanDeferralInterestPaid' => $interestPaid,
            'loanDeferralInsurancePaid' => false,
            'loanDeferralInsuranceToCapital' => 'none',
            'loanDeferralPayment' => $payment,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function save(array $data): BankAccount
    {
        $loan = new BankAccount();
        self::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, $data + [
            'type' => BankAccount::TYPE_LOAN,
            'loanDebitAccount' => $this->account,
            'loanCategory' => $this->category,
        ]);
        $this->entityManager->flush();
        $this->synchronize();

        return $loan;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function violations(array $data): array
    {
        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($data, new Callback(
            static fn (mixed $value, $context) => BankAccountType::validateAccount($value, $context),
        ));
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }

    /** @return list<BankTransaction> echeances prevues non archivees du pret, par date */
    private function installments(BankAccount $loan): array
    {
        return self::getContainer()->get(BankTransactionRepository::class)->createQueryBuilder('t')
            ->andWhere('t.loanAccount = :loan')->andWhere('t.archivedAt IS NULL')->andWhere('t.status = :status')
            ->setParameter('loan', $loan)->setParameter('status', BankTransaction::STATUS_PLANNED)->orderBy('t.date', 'ASC')->getQuery()->getResult();
    }

    private function calculator(): BankLoanCalculator
    {
        return self::getContainer()->get(BankLoanCalculator::class);
    }

    private function postponer(): BankLoanPostponer
    {
        return self::getContainer()->get(BankLoanPostponer::class);
    }

    private function manager(): BankTransactionManager
    {
        return self::getContainer()->get(BankTransactionManager::class);
    }

    private function synchronize(): void
    {
        self::getContainer()->get(BankDashboardSynchronizer::class)->synchronize($this->user);
    }

    private function encrypt(string $value): string
    {
        return (string) self::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
