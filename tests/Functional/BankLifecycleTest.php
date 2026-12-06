<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Repository\BankTransactionRepository;
use App\Service\BankAccountManager;
use App\Service\BankDashboardSynchronizer;
use App\Service\BankDebtCapacityService;
use App\Service\BankEncryptionService;
use App\Service\BankForecastService;
use App\Service\BankLoanCalculator;
use App\Service\BankLoanEvolution;
use App\Service\BankLoanManager;
use App\Service\BankLoanScheduleGenerator;
use App\Service\BankRecurringRuleManager;
use App\Service\BankStatisticsService;
use App\Service\BankTransactionManager;
use App\Service\InternalNotificationGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Cycle de vie des recurrences, des prets et de l'alerte "a verifier", sur une vraie base.
 */
final class BankLifecycleTest extends KernelTestCase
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
        $this->user = (new User())->setUsername('lifecycle')->setEmail('lifecycle@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Compte courant'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(1000);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Logement')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->account);
        $this->entityManager->persist($this->category);
        $this->entityManager->flush();
    }

    // ---------------------------------------------------------------- Recurrences

    public function testGenerationIsIdempotent(): void
    {
        $rule = $this->rule(-50, $this->today->modify('+5 days'));
        $first = $this->occurrences($rule);
        self::assertGreaterThanOrEqual(3, count($first), 'Les occurrences des trois prochains mois existent des la creation.');

        $this->synchronize();
        $this->synchronize();

        self::assertCount(count($first), $this->occurrences($rule));
    }

    public function testMovingAnOccurrenceDoesNotRecreateIt(): void
    {
        $rule = $this->rule(-50, $this->today->modify('+5 days'));
        $before = count($this->occurrences($rule));
        $occurrence = $this->occurrences($rule)[0];
        $theoretical = $occurrence->getOccurrenceDate();

        // L'utilisateur avance la date de l'occurrence et la passe en reelle.
        $this->manager()->save($this->user, $occurrence, $this->formData($occurrence, ['date' => $this->today, 'status' => BankTransaction::STATUS_REAL]));
        $this->entityManager->flush();
        $this->synchronize();

        $after = $this->occurrences($rule);
        self::assertCount($before, $after, 'Aucune occurrence n\'est recreee a la date theorique liberee.');
        self::assertSame($theoretical?->format('Y-m-d'), $occurrence->getOccurrenceDate()?->format('Y-m-d'), 'La date d\'occurrence ne suit pas la date reelle.');
        self::assertTrue($occurrence->isMoved());
        self::assertTrue($occurrence->isManuallyEdited());
        self::assertSame(BankTransaction::SOURCE_RECURRING, $occurrence->getSource(), 'L\'origine survit a l\'edition.');
    }

    public function testAnArchivedOccurrenceIsSkippedNotRecreated(): void
    {
        $rule = $this->rule(-50, $this->today->modify('+5 days'));
        $before = count($this->occurrences($rule));

        $this->manager()->archive($this->user, $this->occurrences($rule)[0]);
        $this->entityManager->flush();
        $this->synchronize();

        self::assertCount($before - 1, $this->occurrences($rule));
    }

    public function testEditingARuleKeepsHandEditedOccurrencesAndThePast(): void
    {
        $rule = $this->rule(-50, $this->today->modify('-40 days'), true);
        $occurrences = $this->occurrences($rule);
        $past = array_values(array_filter($occurrences, static fn (BankTransaction $t): bool => $t->isReal()));
        $planned = array_values(array_filter($occurrences, static fn (BankTransaction $t): bool => !$t->isReal()));
        self::assertNotEmpty($past, 'Le rattrapage a cree les occurrences passees.');
        self::assertGreaterThanOrEqual(2, count($planned));

        // Une prevision est retouchee a la main.
        $edited = $planned[0];
        $this->manager()->save($this->user, $edited, $this->formData($edited, ['amount' => 77.0]));
        $this->entityManager->flush();

        $result = $this->ruleManager()->update($this->user, $rule, $this->ruleData($rule, ['amount' => 60.0]));
        $this->entityManager->clear();

        $after = $this->occurrences($this->entityManager->find(BankRecurringRule::class, $rule->getId()));
        $amounts = array_map(static fn (BankTransaction $t): float => $t->getAmount(), $after);
        self::assertSame(1, $result['kept']);
        self::assertContains(-77.0, $amounts, 'La prevision retouchee a la main est conservee.');
        self::assertContains(-60.0, $amounts, 'Les previsions jamais retouchees suivent la regle.');
        self::assertCount(count($past), array_filter($after, static fn (BankTransaction $t): bool => $t->isReal() && $t->getAmount() === -50.0), 'Le passe n\'est pas modifie.');
        self::assertCount(count($occurrences), $after, 'Aucun doublon de periode.');
    }

    public function testChangingTheDayOfARuleNeverDoublesAMonth(): void
    {
        $start = $this->today->modify('first day of this month')->modify('-2 months')->modify('+4 days');
        $rule = $this->rule(-50, $start, true);

        $newStart = $start->modify('+10 days');
        $this->ruleManager()->update($this->user, $rule, $this->ruleData($rule, ['startDate' => $newStart]));

        $months = [];
        foreach ($this->occurrences($rule) as $occurrence) {
            $months[] = $occurrence->getOccurrenceDate()->format('Y-m');
        }
        self::assertSame(array_values(array_unique($months)), $months, 'Une seule occurrence par mois, avant comme apres le changement de jour.');
    }

    public function testCreationWithoutCatchUpStartsAtTheNextDueDate(): void
    {
        $rule = $this->rule(-50, $this->today->modify('-40 days'), false);

        foreach ($this->occurrences($rule) as $occurrence) {
            self::assertGreaterThanOrEqual($this->today->format('Y-m-d'), $occurrence->getDate()->format('Y-m-d'));
        }
    }

    public function testDeactivatingARuleRemovesItsPlannedOccurrencesOnly(): void
    {
        $rule = $this->rule(-50, $this->today->modify('-40 days'), true);
        $real = count(array_filter($this->occurrences($rule), static fn (BankTransaction $t): bool => $t->isReal()));

        $this->ruleManager()->deactivate($this->user, $rule);
        $this->entityManager->flush();

        $left = $this->occurrences($rule);
        self::assertCount($real, $left);
        self::assertCount($real, array_filter($left, static fn (BankTransaction $t): bool => $t->isReal()));
    }

    /**
     * Une recurrence « virement » cree deux jambes par occurrence: la sortie sur le compte de la regle et
     * l'entree sur le compte cible. Modifier ou desactiver la regle doit retirer les deux, sinon l'entree
     * reste seule sur le compte cible, fausse sa prevision et pointe vers une operation disparue.
     */
    public function testEditingOrDeactivatingATransferRuleLeavesNoOrphanLeg(): void
    {
        $savings = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Livret'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(0);
        $this->entityManager->persist($savings);
        $this->entityManager->flush();
        $start = $this->today->modify('+3 days');
        $rule = $this->ruleManager()->create($this->user, [
            'account' => $this->account,
            'category' => $this->category,
            'type' => BankTransaction::TYPE_EXPENSE,
            'label' => 'Epargne',
            'amount' => 20.0,
            'frequency' => BankRecurringRule::FREQUENCY_MONTHLY,
            'startDate' => $start,
            'endDate' => null,
            'transferAccount' => $savings,
            'isSalaryReference' => false,
            'periodAttachment' => BankRecurringRule::ATTACHMENT_CURRENT,
        ], false)['rule'];
        $planned = count($this->occurrences($rule));
        self::assertGreaterThanOrEqual(2, $planned);
        self::assertSame($planned, $this->plannedLegsOn($savings), 'Chaque occurrence a sa jambe entrante.');

        // Le jour de la regle change: toutes les previsions sont remplacees.
        $this->ruleManager()->update($this->user, $rule, $this->ruleData($rule, ['startDate' => $start->modify('+6 days'), 'transferAccount' => $savings]));
        $this->entityManager->clear();
        $this->user = $this->entityManager->find(User::class, $this->user->getId());
        $rule = $this->entityManager->find(BankRecurringRule::class, $rule->getId());
        $savings = $this->entityManager->find(BankAccount::class, $savings->getId());

        self::assertSame(count($this->occurrences($rule)), $this->plannedLegsOn($savings), 'Aucune ancienne jambe entrante ne reste sur le compte cible.');
        self::assertSame(0, $this->brokenMirrors(), 'Aucune operation ne pointe vers une jambe disparue.');

        $this->ruleManager()->deactivate($this->user, $rule);
        $this->entityManager->flush();

        self::assertSame(0, $this->plannedLegsOn($savings), 'La desactivation retire aussi les jambes entrantes prevues.');
        self::assertSame(0, $this->brokenMirrors());
    }

    public function testTheLivingPeriodFollowsTheChosenSalaryDate(): void
    {
        $rule = $this->rule(2000, $this->today->modify('+10 days'));
        $rule->setSalaryReference(true);
        $this->entityManager->flush();
        $statistics = self::getContainer()->get(BankStatisticsService::class);
        self::assertSame($this->today->modify('+10 days')->format('Y-m-d'), $statistics->nextSalaryDate($this->user, $this->today)?->format('Y-m-d'));

        // Le salaire est attendu trois jours plus tot: la periode de vie suit la date choisie.
        $salary = $this->occurrences($rule)[0];
        $this->manager()->save($this->user, $salary, $this->formData($salary, ['date' => $this->today->modify('+7 days'), 'type' => BankTransaction::TYPE_INCOME]));
        $this->entityManager->flush();

        self::assertSame($this->today->modify('+7 days')->format('Y-m-d'), $statistics->nextSalaryDate($this->user, $this->today)?->format('Y-m-d'));
    }

    // ---------------------------------------------------------------------- Prets

    public function testRemainingCapitalFollowsTheInstallments(): void
    {
        $loan = $this->loan(1000, 100, $this->today->modify('-70 days'));
        $this->synchronize();
        $calculator = self::getContainer()->get(BankLoanCalculator::class);

        $row = $calculator->describe($loan);
        $realized = $row['realized_count'];
        self::assertGreaterThanOrEqual(2, $realized, 'Les echeances tombees depuis le constat sont rattrapees.');
        self::assertSame(1000.0 - 100.0 * $realized, $row['remaining']);

        // Corriger le montant d'une echeance realisee se repercute sur le capital restant.
        $installment = $row['realized'][0];
        $this->manager()->save($this->user, $installment, $this->formData($installment, ['amount' => 150.0]));
        $this->entityManager->flush();
        self::assertSame(1000.0 - 100.0 * $realized - 50.0, $calculator->describe($loan)['remaining']);

        // Archiver une echeance realisee aussi.
        $this->manager()->archive($this->user, $installment);
        $this->entityManager->flush();
        self::assertSame(1000.0 - 100.0 * ($realized - 1), $calculator->describe($loan)['remaining']);
        self::assertSame(BankTransaction::SOURCE_LOAN, $installment->getSource());
    }

    public function testEditingALoanRealignsUntouchedInstallmentsOnly(): void
    {
        $loan = $this->loan(5000, 100, $this->today);
        $this->synchronize();
        $planned = $this->installments($loan);
        $count = count($planned);
        self::assertGreaterThanOrEqual(3, $count, 'Les echeances des trois prochains mois sont prevues.');

        $edited = $planned[1];
        $this->manager()->save($this->user, $edited, $this->formData($edited, ['amount' => 80.0, 'status' => BankTransaction::STATUS_PLANNED]));
        $loan->setLoanMonthlyPayment(120);
        $this->entityManager->flush();
        self::getContainer()->get(BankLoanScheduleGenerator::class)->synchronizeLoan($this->user, $loan);
        $this->entityManager->flush();

        $amounts = array_map(static fn (BankTransaction $t): float => $t->getAmount(), $this->installments($loan));
        self::assertCount($count, $amounts, 'Aucune echeance en double.');
        self::assertCount(1, array_keys($amounts, -80.0, true), 'L\'echeance retouchee a la main est conservee.');
        self::assertCount($count - 1, array_keys($amounts, -120.0, true), 'Les autres suivent la nouvelle mensualite.');
        $row = self::getContainer()->get(BankLoanCalculator::class)->describe($loan);
        self::assertCount(1, $row['mismatches'], 'L\'echeance retouchee est signalee.');
    }

    public function testInterestIsPaidBeforeCapitalWhenARateIsSet(): void
    {
        $loan = $this->loan(1000, 100, $this->today->modify('-40 days'));
        $loan->setLoanAnnualRate(12);
        $this->entityManager->flush();
        $this->synchronize();

        $row = self::getContainer()->get(BankLoanCalculator::class)->describe($loan);
        self::assertSame(1, $row['realized_count']);
        self::assertSame(910.0, $row['remaining'], '10 EUR d\'interets, 90 EUR de capital.');
        self::assertGreaterThan(0.0, $row['interest_left']);
    }

    public function testTheEnteredEndDatePrevails(): void
    {
        $loan = $this->loan(1000, 100, $this->today);
        $end = $this->today->modify('+30 months');
        $loan->setLoanEndDate($end);
        $this->entityManager->flush();

        $row = self::getContainer()->get(BankLoanCalculator::class)->describe($loan);
        self::assertTrue($row['end_date_entered']);
        self::assertSame($end->format('Y-m-d'), $row['end_date']->format('Y-m-d'));
        self::assertGreaterThan(10, $row['months_left'], 'Les mensualites courent jusqu\'a la date saisie, pas jusqu\'a l\'epuisement du capital.');
        self::assertNotNull($row['computed_end_date']);
    }

    public function testLoanEvolutionKeepsClosedLoansInThePast(): void
    {
        $closed = $this->loan(1000, 100, $this->today->modify('-70 days'), 'Ancien');
        $this->loan(1000, 100, $this->today->modify('-70 days'), 'En cours');
        $this->synchronize();
        self::getContainer()->get(BankLoanManager::class)->close($this->user, $closed);
        $this->entityManager->flush();

        $overview = self::getContainer()->get(BankLoanCalculator::class)->overview($this->user);
        $indicators = self::getContainer()->get(BankDebtCapacityService::class)->indicators($this->user, $overview);
        $result = self::getContainer()->get(BankLoanEvolution::class)->build($this->user, $overview, $indicators);

        $statuses = array_column($result['loans'], 'status', 'name');
        self::assertSame('closed', $statuses['Ancien'] ?? null, 'Un pret cloture reste dans le passe du graphique.');
        self::assertSame(BankLoanCalculator::STATUS_ACTIVE, $statuses['En cours'] ?? null);
        $ends = array_values(array_filter($result['ends'], static fn (array $end): bool => $end['name'] === 'Ancien'));
        self::assertCount(1, $ends);
        self::assertLessThanOrEqual($result['today_index'], $ends[0]['index'], 'Un pret cloture se termine au plus tard ce mois-ci.');
        self::assertGreaterThan(0.0, $result['total']['capital'][$result['today_index']], 'Le pret en cours garde son capital restant du.');
    }

    public function testTotalsOnlyCountLoansInProgress(): void
    {
        $this->loan(1000, 100, $this->today, 'En cours');
        $this->loan(0, 200, $this->today, 'Solde');
        $incomplete = $this->loan(500, 50, $this->today, 'Incomplet');
        $incomplete->setLoanReferenceCapital(null)->setLoanReferenceDate(null);
        $this->entityManager->flush();
        $this->synchronize();

        $overview = self::getContainer()->get(BankLoanCalculator::class)->overview($this->user);
        self::assertCount(1, $overview[BankLoanCalculator::STATUS_ACTIVE]);
        self::assertCount(1, $overview[BankLoanCalculator::STATUS_FINISHED]);
        self::assertCount(1, $overview[BankLoanCalculator::STATUS_INCOMPLETE]);
        self::assertSame(100.0, $overview['totals']['monthly']);
        self::assertSame(1000.0, $overview['totals']['remaining']);
        self::assertSame([], $this->installments($incomplete), 'Un pret incomplet ne genere aucune echeance.');
    }

    public function testClosingKeepsHistoryAndDeletingRestoresTheBalance(): void
    {
        $loan = $this->loan(1000, 100, $this->today->modify('-70 days'), 'A cloturer');
        $other = $this->loan(1000, 100, $this->today->modify('-70 days'), 'A supprimer');
        $this->synchronize();
        $accountManager = self::getContainer()->get(BankAccountManager::class);
        $loanManager = self::getContainer()->get(BankLoanManager::class);
        $balanceWithBoth = $accountManager->balance($this->account);
        $paidOnOther = self::getContainer()->get(BankLoanCalculator::class)->describe($other)['paid_total'];
        self::assertGreaterThan(0.0, $paidOnOther);

        $loanManager->close($this->user, $loan);
        $this->entityManager->flush();
        self::assertTrue($loan->isArchived());
        self::assertSame($balanceWithBoth, $accountManager->balance($this->account), 'La cloture garde les echeances realisees.');
        self::assertSame([], $this->installments($loan), 'La cloture retire les echeances prevues.');
        self::assertNotNull($loan->getLoanReferenceCapital(), 'Le capital restant a la cloture est conserve.');

        $otherId = $other->getId();
        $loanManager->delete($this->user, $other);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(BankAccount::class, $otherId));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_transaction WHERE loan_account_id = ?', [$otherId]));
        $account = $this->entityManager->find(BankAccount::class, $this->account->getId());
        self::assertSame(round($balanceWithBoth + $paidOnOther, 2), $accountManager->balance($account), 'La suppression rend au compte debite les echeances realisees.');
    }

    public function testForecastProjectsInstallmentsBeyondTheStoredHorizon(): void
    {
        $this->loan(5000, 100, $this->today);
        $this->synchronize();

        $projection = self::getContainer()->get(BankForecastService::class)->monthlyProjection($this->user, 12);
        $loans = array_sum(array_map(static fn (array $month): float => $month['loans'], $projection['months']));
        self::assertEqualsWithDelta(-1200.0, $loans, 100.01, 'Douze mois de mensualites, pas trois.');
        self::assertLessThan(-1000.0, $loans);
    }

    public function testDebtCapacityIndicators(): void
    {
        $this->rule(2000, $this->today->modify('+3 days'));
        $this->rule(-300, $this->today->modify('+4 days'));
        $this->loan(5000, 500, $this->today);
        $overview = self::getContainer()->get(BankLoanCalculator::class)->overview($this->user);
        $capacity = self::getContainer()->get(BankDebtCapacityService::class);

        $indicators = $capacity->indicators($this->user, $overview);
        self::assertSame(2000.0, $indicators['income']);
        self::assertSame(25.0, $indicators['debt_ratio']);
        self::assertSame(1200.0, $indicators['living_after_fixed']);
        self::assertSame(200.0, $indicators['max_additional_payment']);

        $simulation = $capacity->simulateNewLoan($indicators, $overview, 6000.0, 20, null, null);
        self::assertSame(300.0, $simulation['monthly']);
        self::assertFalse($simulation['feasible_now'], '800 EUR de mensualites sur 2 000 EUR de revenus: 40 %.');
        self::assertNotNull($simulation['feasible_from'], 'Supportable une fois le pret en cours termine.');
    }

    // --------------------------------------------------------------------- Alertes

    public function testOneNotificationPerUnverifiedOperationAndItClosesOnVerification(): void
    {
        // Le reglage global est cree il y a un mois: les operations plus recentes sont eligibles.
        $rule = $this->rule(-50, $this->today->modify('-10 days'), true);
        $notifications = self::getContainer()->get(InternalNotificationGenerator::class);
        $setting = self::getContainer()->get(\App\Service\BankAlertService::class)->globalSetting($this->user);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement('UPDATE bank_alert_setting SET created_at = ? WHERE id = ?', [$this->today->modify('-30 days')->format('Y-m-d H:i:s'), $setting->getId()]);
        $this->entityManager->refresh($setting);

        self::assertSame(1, $notifications->generateBankAlertsFor($this->user));
        self::assertSame(0, $notifications->generateBankAlertsFor($this->user), 'Pas de repetition.');
        self::assertSame(0, $notifications->generateBankAlertsFor($this->user));

        $occurrence = $this->occurrences($rule)[0];
        $this->manager()->setVerification($this->user, $occurrence, true);
        $this->entityManager->flush();
        $notification = $this->entityManager->getRepository(UserNotification::class)->findOneBy(['user' => $this->user]);
        self::assertNotNull($notification);
        self::assertTrue($notification->isRead(), 'La verification ferme la notification.');
        self::assertSame(0, $notifications->generateBankAlertsFor($this->user));
    }

    // -------------------------------------------------------------------- Garde-fous

    public function testARealOperationCannotBeDatedInTheFuture(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->manager()->save($this->user, new BankTransaction(), [
            'account' => $this->account, 'type' => BankTransaction::TYPE_EXPENSE, 'date' => $this->today->modify('+2 days'),
            'label' => 'Futur', 'amount' => 10.0, 'status' => BankTransaction::STATUS_REAL,
        ]);
    }

    public function testALoanAccountCannotCarryAnOperation(): void
    {
        $loan = $this->loan(1000, 100, $this->today);
        $this->expectException(\InvalidArgumentException::class);
        $this->manager()->save($this->user, new BankTransaction(), [
            'account' => $loan, 'type' => BankTransaction::TYPE_EXPENSE, 'date' => $this->today,
            'label' => 'Interdit', 'amount' => 10.0, 'status' => BankTransaction::STATUS_REAL,
        ]);
    }

    // ----------------------------------------------------------------------- Outils

    private function rule(float $amount, \DateTimeImmutable $start, bool $catchUp = false): BankRecurringRule
    {
        return $this->ruleManager()->create($this->user, [
            'account' => $this->account,
            'category' => $amount < 0 ? $this->category : null,
            'type' => $amount < 0 ? BankTransaction::TYPE_EXPENSE : BankTransaction::TYPE_INCOME,
            'label' => 'Recurrence ' . $amount,
            'amount' => abs($amount),
            'frequency' => BankRecurringRule::FREQUENCY_MONTHLY,
            'startDate' => $start,
            'endDate' => null,
            'isSalaryReference' => false,
            'periodAttachment' => BankRecurringRule::ATTACHMENT_CURRENT,
        ], $catchUp)['rule'];
    }

    /** @param array<string, mixed> $changes */
    private function ruleData(BankRecurringRule $rule, array $changes): array
    {
        return $changes + [
            'account' => $rule->getAccount(),
            'category' => $rule->getCategory(),
            'type' => $rule->isIncome() ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE,
            'label' => 'Recurrence',
            'amount' => abs($rule->getAmount()),
            'frequency' => $rule->getFrequency(),
            'startDate' => $rule->getStartDate(),
            'endDate' => $rule->getEndDate(),
            'isSalaryReference' => $rule->isSalaryReference(),
            'periodAttachment' => $rule->getPeriodAttachment(),
        ];
    }

    private function loan(float $capital, float $monthly, \DateTimeImmutable $referenceDate, string $name = 'Pret'): BankAccount
    {
        $loan = (new BankAccount())
            ->setUser($this->user)
            ->setEncryptedName($this->encrypt($name))
            ->setType(BankAccount::TYPE_LOAN)
            ->setLoanInitialCapital(max($capital, 1000))
            ->setLoanReferenceCapital($capital)
            ->setLoanReferenceDate($referenceDate)
            ->setLoanMonthlyPayment($monthly)
            ->setLoanPaymentDay((int) $this->today->modify('+1 day')->format('j') > 28 ? 1 : (int) $this->today->modify('+1 day')->format('j'))
            ->setLoanDebitAccount($this->account)
            ->setLoanCategory($this->category);
        $this->entityManager->persist($loan);
        $this->entityManager->flush();

        return $loan;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function formData(BankTransaction $transaction, array $changes): array
    {
        return $changes + [
            'account' => $transaction->getAccount(),
            'category' => $transaction->getCategory(),
            'type' => $transaction->getAmount() >= 0 ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE,
            'date' => $transaction->getDate(),
            'label' => $this->manager()->label($transaction),
            'amount' => $transaction->getAbsoluteAmount(),
            'status' => $transaction->getStatus(),
        ];
    }

    /** @return list<BankTransaction> occurrences non archivees de la regle, de la plus ancienne a la plus recente */
    private function occurrences(BankRecurringRule $rule): array
    {
        return self::getContainer()->get(BankTransactionRepository::class)->createQueryBuilder('t')
            ->andWhere('t.recurringRule = :rule')->andWhere('t.archivedAt IS NULL')
            ->setParameter('rule', $rule)->orderBy('t.date', 'ASC')->getQuery()->getResult();
    }

    /** @return list<BankTransaction> echeances prevues non archivees du pret */
    private function installments(BankAccount $loan): array
    {
        return self::getContainer()->get(BankTransactionRepository::class)->createQueryBuilder('t')
            ->andWhere('t.loanAccount = :loan')->andWhere('t.archivedAt IS NULL')->andWhere('t.status = :status')
            ->setParameter('loan', $loan)->setParameter('status', BankTransaction::STATUS_PLANNED)->orderBy('t.date', 'ASC')->getQuery()->getResult();
    }

    private function plannedLegsOn(BankAccount $account): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM bank_transaction WHERE account_id = :account AND status = :status AND archived_at IS NULL',
            ['account' => $account->getId(), 'status' => BankTransaction::STATUS_PLANNED],
        );
    }

    private function brokenMirrors(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM bank_transaction t LEFT JOIN bank_transaction m ON m.id = t.mirror_transaction_id
              WHERE t.mirror_transaction_id IS NOT NULL AND (m.id IS NULL OR m.mirror_transaction_id IS NOT t.id)',
        );
    }

    private function synchronize(): void
    {
        self::getContainer()->get(BankDashboardSynchronizer::class)->synchronize($this->user);
    }

    private function manager(): BankTransactionManager
    {
        return self::getContainer()->get(BankTransactionManager::class);
    }

    private function ruleManager(): BankRecurringRuleManager
    {
        return self::getContainer()->get(BankRecurringRuleManager::class);
    }

    private function encrypt(string $value): string
    {
        return (string) self::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
