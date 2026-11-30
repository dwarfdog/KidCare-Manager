<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankBudget;
use App\Entity\BankCategory;
use App\Entity\BankGoal;
use App\Entity\BankHouseholdMember;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Model\BankTransactionListCriteria;
use App\Repository\BankReportingRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankAccountManager;
use App\Service\BankAnalyticsService;
use App\Service\BankBalanceCheckService;
use App\Service\BankBudgetSuggester;
use App\Service\BankEncryptionService;
use App\Service\BankEntryAssistant;
use App\Service\BankForecastService;
use App\Service\BankGoalCalculator;
use App\Service\BankHouseholdService;
use App\Service\BankHypothesisService;
use App\Service\BankIncomingService;
use App\Service\BankRecurringRuleManager;
use App\Service\BankSavingsConverter;
use App\Service\BankSyncService;
use App\Service\BankTransactionFinder;
use App\Service\BankTransactionManager;
use App\Service\BankTransferManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Evolutions du second audit: verrou apres verification, nature des entrees, operations exceptionnelles,
 * recherche, aide a la saisie, controle du solde, integration de lignes bancaires, epargne en virements,
 * usage a deux, scenario de tresorerie.
 */
final class BankEvolutionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $account;
    private BankCategory $category;
    private \DateTimeImmutable $today;
    private \DateTimeImmutable $lastMonth;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->today = new \DateTimeImmutable('today');
        $this->lastMonth = $this->today->modify('first day of last month');
        $this->user = (new User())->setUsername('evolution')->setEmail('evolution@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = $this->account('Compte courant', BankAccount::TYPE_CURRENT, 1000, false);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Santé')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->account);
        $this->entityManager->persist($this->category);
        $this->entityManager->flush();
    }

    // ---------------------------------------------------------------- Verification

    public function testAVerifiedOperationIsLockedUntilTheVerificationIsRemoved(): void
    {
        $operation = $this->operation(-40, $this->today->modify('-3 days'), 'Courses');
        $manager = $this->manager();
        $manager->setVerification($this->user, $operation, true);
        $this->entityManager->flush();

        try {
            $manager->save($this->user, $operation, $this->data($operation, ['amount' => 55]));
            self::fail('Le montant d\'une operation verifiee ne doit pas pouvoir changer.');
        } catch (\InvalidArgumentException) {
            $this->entityManager->refresh($operation);
        }
        try {
            $manager->archive($this->user, $operation);
            self::fail('Une operation verifiee ne doit pas pouvoir etre archivee.');
        } catch (\InvalidArgumentException) {
        }

        // Les precisions restent modifiables: la categorie ne touche pas a ce que la banque affiche.
        $manager->save($this->user, $operation, $this->data($operation, ['category' => $this->category, 'label' => 'Pharmacie']));
        $this->entityManager->flush();
        self::assertSame($this->category, $operation->getCategory());
        self::assertTrue($operation->isVerified());

        $manager->setVerification($this->user, $operation, false);
        $manager->save($this->user, $operation, $this->data($operation, ['amount' => 55]));
        $this->entityManager->flush();
        self::assertSame(-55.0, $operation->getAmount());
    }

    public function testBatchVerificationSkipsPlannedAndAlreadyVerifiedOperations(): void
    {
        $first = $this->operation(-10, $this->today->modify('-2 days'), 'A');
        $second = $this->operation(-20, $this->today->modify('-1 day'), 'B');
        $planned = $this->operation(-30, $this->today->modify('+4 days'), 'C', null, BankTransaction::STATUS_PLANNED);
        $this->manager()->setVerification($this->user, $first, true);

        self::assertSame(1, $this->manager()->verifyMany($this->user, [$first, $second, $planned]));
        self::assertTrue($second->isVerified());
        self::assertFalse($planned->isVerified());
    }

    public function testBalanceCheckVerifiesEverythingOnlyWhenBalancesMatch(): void
    {
        $this->operation(-40, $this->today->modify('-5 days'), 'Courses');
        $this->operation(-60, $this->today->modify('-3 days'), 'Essence');
        $service = self::getContainer()->get(BankBalanceCheckService::class);
        self::assertSame(900.0, $service->balanceAt($this->account, $this->today));

        $result = $service->record($this->user, $this->account, $this->today, 900.0, true);
        $this->entityManager->flush();
        self::assertTrue($result['comparison']['matched']);
        self::assertSame(2, $result['verified']);

        $pending = $this->operation(-25, $this->today->modify('-1 day'), 'Pas encore a la banque');
        $result = $service->record($this->user, $this->account, $this->today, 900.0, true);
        $this->entityManager->flush();
        self::assertFalse($result['comparison']['matched']);
        self::assertSame(25.0, $result['comparison']['gap']);
        self::assertSame(0, $result['verified']);
        self::assertFalse($pending->isVerified(), 'Sans egalite des soldes, rien n\'est verifie.');
        self::assertSame([$pending], $result['comparison']['suspects']);
        self::assertCount(2, $service->history($this->user));
    }

    // ---------------------------------------------------------------- Chiffres justes

    public function testOnlyRevenueCountsAsIncomeAndRefundsReduceExpenses(): void
    {
        $salary = $this->category('Salaire', BankCategory::TYPE_INCOME);
        $loans = $this->category('Prêts divers', BankCategory::TYPE_EXPENSE)->setIncomeNature(BankTransaction::NATURE_LOAN);
        $day = $this->lastMonth->modify('+2 days');
        $this->operation(2000, $day, 'Paie', $salary);
        $this->operation(5000, $day, 'Pret famille', $loans);
        $this->operation(-100, $day, 'Dentiste', $this->category);
        $refund = $this->operation(30, $day, 'Remboursement mutuelle', $this->category);
        self::assertSame(BankTransaction::NATURE_REFUND, $refund->getNature(), 'Une entree dans une categorie de depense est un remboursement.');

        $totals = ['income' => 0.0, 'expense' => 0.0, 'funding' => 0.0];
        $health = null;
        foreach ($this->reporting()->monthlyCategoryTotals($this->user, $this->lastMonth, $this->lastMonth->modify('last day of this month')) as $row) {
            foreach (array_keys($totals) as $measure) {
                $totals[$measure] += $row[$measure];
            }
            if ($row['category_id'] === $this->category->getId()) {
                $health = $row;
            }
        }
        self::assertSame(['income' => 2000.0, 'expense' => 70.0, 'funding' => 5000.0], $totals);
        self::assertSame(70.0, $health['expense']);
        self::assertSame(0.0, $health['income']);
    }

    public function testAveragesIgnoreTheCurrentPeriodAndExceptionalOperations(): void
    {
        $salary = $this->category('Salaire', BankCategory::TYPE_INCOME);
        $this->operation(2000, $this->lastMonth, 'Paie', $salary);
        $this->operation(-500, $this->lastMonth->modify('+3 days'), 'Courses', $this->category);
        $big = $this->operation(-9000, $this->lastMonth->modify('+4 days'), 'Voiture', $this->category);
        $big->setIsExceptional(true);
        $this->operation(-50, $this->today, 'Mois en cours', $this->category);
        $this->entityManager->flush();

        $flows = self::getContainer()->get(BankAnalyticsService::class)->flows($this->user, $this->lastMonth, $this->today);
        self::assertCount(2, $flows['rows']);
        self::assertTrue($flows['rows'][1]['partial']);
        self::assertSame(9550.0, $flows['totals']['expense'], 'Le total garde tout.');
        self::assertSame(1, $flows['totals']['average_count'], 'Seul le mois termine compte dans la moyenne.');
        self::assertSame(500.0, $flows['totals']['average_expense'], 'L\'operation exceptionnelle et le mois en cours sont ecartes.');
        self::assertSame(2000.0, $flows['totals']['average_income']);
    }

    public function testPayPeriodsBucketOperationsBetweenSalaries(): void
    {
        $rows = $this->reporting()->monthlyCategoryTotals(
            $this->user,
            $this->lastMonth,
            $this->today,
            null,
            [$this->lastMonth->format('Y-m-d'), $this->lastMonth->modify('+20 days')->format('Y-m-d')],
        );
        self::assertSame([], $rows);

        $this->operation(-10, $this->lastMonth->modify('+5 days'), 'Avant la paie', $this->category);
        $this->operation(-20, $this->lastMonth->modify('+25 days'), 'Apres la paie', $this->category);
        $rows = $this->reporting()->monthlyCategoryTotals(
            $this->user,
            $this->lastMonth,
            $this->lastMonth->modify('+27 days'),
            null,
            [$this->lastMonth->format('Y-m-d'), $this->lastMonth->modify('+20 days')->format('Y-m-d')],
        );
        self::assertSame([$this->lastMonth->format('Y-m-d') => 10.0, $this->lastMonth->modify('+20 days')->format('Y-m-d') => 20.0], array_column($rows, 'expense', 'month'));
    }

    // ---------------------------------------------------------------- Saisie

    public function testSearchMatchesLabelsWithoutAccentsAndExactAmounts(): void
    {
        $this->operation(-12.5, $this->today->modify('-2 days'), 'Péage A36');
        $this->operation(-8, $this->today->modify('-1 day'), 'Pharmacie');
        $finder = self::getContainer()->get(BankTransactionFinder::class);

        $byLabel = $finder->find($this->user, new BankTransactionListCriteria(search: 'peage'));
        self::assertSame(1, $byLabel['page']->total);
        self::assertSame(12.5, $byLabel['totals']['expense']);
        self::assertSame(1, $finder->find($this->user, new BankTransactionListCriteria(search: '12,50'))['page']->total);
        self::assertSame(0, $finder->find($this->user, new BankTransactionListCriteria(search: 'restaurant'))['page']->total);
    }

    public function testTheEntryAssistantReusesTheCategoryOfAKnownLabel(): void
    {
        $transport = $this->category('Transport', BankCategory::TYPE_EXPENSE);
        $this->operation(-12.5, $this->today->modify('-9 days'), 'Péage A36', $transport);
        $this->operation(-11, $this->today->modify('-2 days'), 'Péage A36', $transport);
        $this->operation(-8, $this->today->modify('-1 day'), 'Pharmacie', $this->category);
        $assistant = self::getContainer()->get(BankEntryAssistant::class);

        $suggestions = $assistant->suggestions($this->user);
        self::assertSame('Péage A36', $suggestions[0]['label']);
        self::assertSame(2, $suggestions[0]['count']);
        self::assertSame($transport->getPublicId(), $suggestions[0]['category']);
        self::assertSame($transport, $assistant->suggestCategory($this->user, 'PEAGE A36', false));
        self::assertSame($transport, $assistant->suggestCategory($this->user, 'CARTE 12/11 PEAGE A36 CB*1234', false));
        self::assertNull($assistant->suggestCategory($this->user, 'Inconnu', false));
    }

    // ---------------------------------------------------------------- Lignes venues de la banque

    public function testIncomingLinesMatchKnownOperationsAndAreNeverIntegratedTwice(): void
    {
        $known = $this->operation(-42.1, $this->today->modify('-4 days'), 'Courses');
        $bankDay = $this->today->modify('-2 days');
        $lines = [
            new BankIncomingLine($bankDay, -42.1, 'CARTE AUCHAN'),
            new BankIncomingLine($bankDay, -9.9, 'PEAGE'),
            new BankIncomingLine($bankDay, -9.9, 'PEAGE'),
        ];
        $service = self::getContainer()->get(BankIncomingService::class);

        $plan = $service->plan($this->user, $this->account, $lines);
        self::assertSame(['match', 'create', 'create'], array_column($plan, 'action'));
        self::assertSame($known, $plan[0]['candidate']);
        self::assertNotSame($plan[1]['hash'], $plan[2]['hash'], 'Deux lignes identiques d\'un meme releve sont deux operations.');

        $result = $service->apply($this->user, $this->account, $lines, [], 'releve.csv');
        $this->entityManager->flush();
        self::assertSame(2, $result['created']);
        self::assertSame(1, $result['matched']);
        self::assertTrue($known->isVerified());
        self::assertSame($bankDay->format('Y-m-d'), $known->getDate()->format('Y-m-d'), 'L\'operation rapprochee prend la date de la banque.');
        self::assertSame(-61.9, round($this->transactions()->sumRealForAccountUntil($this->account, $this->today), 2));

        self::assertSame(['duplicate', 'duplicate', 'duplicate'], array_column($service->plan($this->user, $this->account, $lines), 'action'));
    }

    public function testSyncLinesKeepOnlyBookedOperationsWithTheirSign(): void
    {
        $sync = self::getContainer()->get(BankSyncService::class);
        $debit = $sync->line(['status' => 'BOOK', 'credit_debit_indicator' => 'DBIT', 'booking_date' => '2026-11-03', 'transaction_amount' => ['amount' => '45.20', 'currency' => 'EUR'], 'remittance_information' => ['CARTE', 'AUCHAN'], 'entry_reference' => 'REF1']);
        self::assertSame(-45.2, $debit->amount);
        self::assertSame('CARTE AUCHAN', $debit->label);
        self::assertSame('REF1', $debit->externalId);

        $credit = $sync->line(['status' => 'BOOK', 'credit_debit_indicator' => 'CRDT', 'value_date' => '2026-11-04', 'transaction_amount' => ['amount' => '1500'], 'debtor' => ['name' => 'EMPLOYEUR']]);
        self::assertSame(1500.0, $credit->amount);
        self::assertSame('EMPLOYEUR', $credit->label);

        self::assertNull($sync->line(['status' => 'PDNG', 'credit_debit_indicator' => 'DBIT', 'booking_date' => '2026-11-03', 'transaction_amount' => ['amount' => '5']]));
    }

    // ---------------------------------------------------------------- Epargne

    public function testSavingsEnteredAsExpensesBecomeTransfersWithoutChangingTheSavingsBalance(): void
    {
        $savings = $this->account('Livret', BankAccount::TYPE_SAVINGS, 500);
        $saved = $this->operation(-120, $this->lastMonth->modify('+3 days'), 'Epargne mensuelle', $this->category);
        $result = self::getContainer()->get(BankSavingsConverter::class)->convert($this->user, [$saved], $savings, true, true);
        $this->entityManager->flush();

        self::assertSame(1, $result['converted']);
        self::assertSame(BankTransaction::TYPE_TRANSFER_OUT, $saved->getType());
        self::assertSame($savings, $saved->getMirrorTransaction()?->getAccount());
        self::assertSame(120.0, $saved->getMirrorTransaction()->getAmount());
        self::assertSame(500.0, self::getContainer()->get(BankAccountManager::class)->balance($savings), 'Le solde saisi tenait deja compte du versement.');
        self::assertSame([], $this->reporting()->monthlyCategoryTotals($this->user, $this->lastMonth, $this->today), 'Un virement vers un livret n\'est plus une depense.');
    }

    public function testARecurringTransferCreatesBothLegsAndFeedsItsGoal(): void
    {
        $savings = $this->account('Livret', BankAccount::TYPE_SAVINGS, 0);
        $rule = self::getContainer()->get(BankRecurringRuleManager::class)->create($this->user, [
            'account' => $this->account,
            'category' => null,
            'type' => BankTransaction::TYPE_EXPENSE,
            'label' => 'Epargne mensuelle',
            'amount' => 50,
            'frequency' => BankRecurringRule::FREQUENCY_MONTHLY,
            'transferAccount' => $savings,
            'startDate' => $this->today->modify('-40 days'),
            'endDate' => null,
            'isSalaryReference' => false,
            'periodAttachment' => BankRecurringRule::ATTACHMENT_CURRENT,
        ], true)['rule'];
        $this->entityManager->flush();

        $occurrences = $this->entityManager->getRepository(BankTransaction::class)->findBy(['recurringRule' => $rule]);
        self::assertNotEmpty($occurrences);
        $realized = 0;
        foreach ($occurrences as $occurrence) {
            self::assertSame(BankTransaction::TYPE_TRANSFER_OUT, $occurrence->getType());
            self::assertSame($savings, $occurrence->getMirrorTransaction()?->getAccount());
            $realized += $occurrence->isReal() ? 1 : 0;
        }
        self::assertGreaterThanOrEqual(1, $realized);

        $goal = (new BankGoal())->setUser($this->user)->setName('Vacances')->setTargetAmount(1000)->setCurrentAmount(100)->setLinkedRule($rule);
        self::assertSame(100.0 + 50.0 * $realized, self::getContainer()->get(BankGoalCalculator::class)->currentAmount($goal));

        // La projection du livret voit arriver les prochains versements.
        $events = self::getContainer()->get(BankForecastService::class)->events($this->user, $this->today->modify('+1 day'), $this->today->modify('+6 months'), [$savings]);
        self::assertNotEmpty($events);
        self::assertSame(50.0, $events[count($events) - 1]['amount']);
    }

    // ---------------------------------------------------------------- Usage a deux

    public function testHouseholdContributionsAddPaidChargesTransfersAndIncomeOnJointAccounts(): void
    {
        $lynda = (new BankHouseholdMember())->setUser($this->user)->setName('Lynda');
        $nico = (new BankHouseholdMember())->setUser($this->user)->setName('Nico');
        $this->entityManager->persist($lynda);
        $this->entityManager->persist($nico);
        $personal = $this->account('Compte Lynda', BankAccount::TYPE_CURRENT, 1000)->setOwnerMember($lynda);
        $this->entityManager->flush();
        $salary = $this->category('Salaire', BankCategory::TYPE_INCOME);
        $day = $this->lastMonth->modify('+5 days');

        $this->operation(-200, $day, 'Courses du foyer', $this->category, BankTransaction::STATUS_REAL, $personal);
        self::getContainer()->get(BankTransferManager::class)->create($this->user, $personal, $this->account, 300, $day, 'Vers le compte commun');
        $this->operation(1000, $day, 'Salaire Nico', $salary)->setMember($nico);
        $this->operation(-80, $day, 'Coiffeur', $this->category)->setMember($lynda);
        // Un livret a son nom ne compte pas: l'argent du foyer mis de cote n'est ni un apport ni un retrait.
        $savings = $this->account('Livret Lynda', BankAccount::TYPE_SAVINGS, 0)->setOwnerMember($lynda);
        self::getContainer()->get(BankTransferManager::class)->create($this->user, $this->account, $savings, 400, $day, 'Mise de côté');
        $this->entityManager->flush();

        $overview = self::getContainer()->get(BankHouseholdService::class)->overview($this->user, $this->lastMonth, $this->lastMonth->modify('last day of this month'));
        $byName = [];
        foreach ($overview['members'] as $row) {
            $byName[$row['member']->getName()] = $row;
        }
        self::assertSame(500.0, $byName['Lynda']['contribution']);
        self::assertSame(200.0, $byName['Lynda']['paid_common']);
        self::assertSame(300.0, $byName['Lynda']['transfers']);
        self::assertSame(80.0, $byName['Lynda']['personal_expense']);
        self::assertSame(1000.0, $byName['Nico']['contribution']);
        self::assertSame(1500.0, $overview['total_contribution']);
        self::assertSame(-250.0, $byName['Lynda']['gap'], 'Parts egales par defaut: 750 attendus de chacun.');
        self::assertSame(250.0, $byName['Nico']['gap']);
        self::assertSame(200.0, $overview['household']['expense']);
    }

    // ---------------------------------------------------------------- Previsions et budgets

    public function testTheScenarioAddsUsualSpendingAndHypothesesToTheKnownCommitments(): void
    {
        $forecast = self::getContainer()->get(BankForecastService::class);
        $month = $this->today->modify('first day of next month');
        $projection = [
            'end' => 1500.0,
            'months' => [
                ['month' => $month, 'partial' => false, 'low' => 900.0, 'end_balance' => 1200.0],
                ['month' => $month->modify('+1 month'), 'partial' => false, 'low' => 1100.0, 'end_balance' => 1500.0],
            ],
        ];
        $scenario = $forecast->withScenario($projection, 800.0, 100.0, [['date' => $month->modify('+1 month +3 days'), 'amount' => -1000.0, 'label' => 'Chaudiere']], $this->today);

        self::assertSame(-700.0, $scenario['months'][0]['extra']);
        self::assertSame(500.0, $scenario['months'][0]['scenario_balance']);
        self::assertSame(-1700.0, $scenario['months'][1]['extra']);
        self::assertSame(-900.0, $scenario['months'][1]['scenario_balance']);
        self::assertSame(-900.0, $scenario['scenario_end']);
        self::assertEquals($month->modify('+1 month'), $scenario['scenario_first_negative']);

        $hypotheses = self::getContainer()->get(BankHypothesisService::class);
        $hypotheses->add($this->user, 'Cantine', -60, $this->today->modify('+10 days'), true, null);
        $this->entityManager->flush();
        $events = $hypotheses->events($this->user, $this->today, $this->today->modify('+10 days')->modify('+2 months'));
        self::assertCount(3, $events);
        self::assertSame(-60.0, $events[0]['amount']);
    }

    public function testBudgetSuggestionsComeFromCompleteMonthsAndSkipExistingBudgets(): void
    {
        $food = $this->category('Alimentation', BankCategory::TYPE_EXPENSE);
        $this->operation(-237, $this->lastMonth, 'Courses', $food);
        $this->operation(-90, $this->lastMonth->modify('+2 days'), 'Pharmacie', $this->category);
        $this->entityManager->persist((new BankBudget())->setUser($this->user)->setCategory($this->category)->setPeriodType(BankBudget::PERIOD_MONTH)->setAmount(100));
        $this->entityManager->flush();

        $suggestions = self::getContainer()->get(BankBudgetSuggester::class)->suggestions($this->user);
        self::assertSame(1, $suggestions['months']);
        self::assertCount(1, $suggestions['rows']);
        self::assertSame($food, $suggestions['rows'][0]['category']);
        self::assertSame(237.0, $suggestions['rows'][0]['average']);
        self::assertSame(240.0, $suggestions['rows'][0]['suggested']);
    }

    // ---------------------------------------------------------------- Outils

    private function account(string $name, string $type, float $balance, bool $persist = true): BankAccount
    {
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt($name))->setType($type)->setInitialBalance($balance)
            ->setInitialBalanceDate(new \DateTime('-6 months'));
        if ($persist) {
            $this->entityManager->persist($account);
            $this->entityManager->flush();
        }

        return $account;
    }

    private function category(string $name, string $type): BankCategory
    {
        $category = (new BankCategory())->setUser($this->user)->setName($name)->setType($type);
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function operation(float $amount, \DateTimeImmutable $date, string $label, ?BankCategory $category = null, string $status = BankTransaction::STATUS_REAL, ?BankAccount $account = null): BankTransaction
    {
        $operation = $this->manager()->save($this->user, new BankTransaction(), [
            'account' => $account ?? $this->account,
            'category' => $category,
            'type' => $amount < 0 ? BankTransaction::TYPE_EXPENSE : BankTransaction::TYPE_INCOME,
            'date' => $date,
            'label' => $label,
            'amount' => abs($amount),
            'status' => $status,
        ]);
        $this->entityManager->flush();

        return $operation;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function data(BankTransaction $operation, array $changes): array
    {
        return $changes + [
            'account' => $operation->getAccount(),
            'category' => $operation->getCategory(),
            'type' => $operation->getAmount() < 0 ? BankTransaction::TYPE_EXPENSE : BankTransaction::TYPE_INCOME,
            'date' => $operation->getDate(),
            'label' => $this->manager()->label($operation),
            'amount' => $operation->getAbsoluteAmount(),
            'status' => $operation->getStatus(),
        ];
    }

    private function manager(): BankTransactionManager
    {
        return self::getContainer()->get(BankTransactionManager::class);
    }

    private function reporting(): BankReportingRepository
    {
        return self::getContainer()->get(BankReportingRepository::class);
    }

    private function transactions(): BankTransactionRepository
    {
        return self::getContainer()->get(BankTransactionRepository::class);
    }

    private function encrypt(string $value): string
    {
        return (string) self::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
