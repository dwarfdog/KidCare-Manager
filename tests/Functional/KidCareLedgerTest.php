<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\Care;
use App\Entity\CareTemplate;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Exception\CareConfirmationRequired;
use App\Repository\CareRepository;
use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Service\BankEncryptionService;
use App\Service\CareManager;
use App\Service\KidCareBankBridge;
use App\Service\KidCarePaymentLedger;
use App\Service\MonthlyPaymentCalculator;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use App\Service\TemplateApplicationService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Versements et reliquats: les paiements doivent toujours finir par correspondre aux gardes realisees.
 */
final class KidCareLedgerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private Nanny $nanny;
    private KidCarePaymentLedger $ledger;
    private \DateTimeImmutable $twoMonthsAgo;
    private \DateTimeImmutable $lastMonth;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('famille')->setPassword('test-password')->setEmail('famille@example.test')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->nanny = (new Nanny())->setFirstname('Anne')->setLastname('Durand');
        self::getContainer()->get(NannyManager::class)->createAndAttach($this->user, $this->nanny);
        $this->entityManager->flush();
        $this->entityManager->refresh($this->nanny);
        $rate = (new NannyRate())->setUser($this->user)->setNanny($this->nanny)->setHourlyRate(2.5)->setMealRate(2.5)->setEffectiveFrom(new \DateTime('2020-01-01'));
        self::getContainer()->get(NannyRateManager::class)->add($this->user, $this->nanny, $rate);
        $this->ledger = self::getContainer()->get(KidCarePaymentLedger::class);
        $this->twoMonthsAgo = (new \DateTimeImmutable('first day of -2 months'))->modify('+3 days')->setTime(0, 0);
        $this->lastMonth = (new \DateTimeImmutable('first day of last month'))->modify('+3 days')->setTime(0, 0);
    }

    public function testAmountsAreExactToTheCent(): void
    {
        // 55 minutes = 0,92 h; 0,92 x 2,50 = 2,30. Trois gardes: 6,90.
        foreach ([0, 1, 2] as $offset) {
            $this->care($this->lastMonth->modify('+' . $offset . ' days'), '08:00', '08:55');
        }
        $payment = $this->payment($this->lastMonth);
        self::assertSame(2.76, $payment->getTotalsHours());
        self::assertSame(6.9, $payment->getTotalAmount());
        // 0,33 h x 2,50 = 0,825: le demi-centime monte, comme dans un calcul a la main.
        $this->care($this->lastMonth->modify('+5 days'), '08:00', '08:20');
        self::assertSame(7.73, $this->payment($this->lastMonth)->getTotalAmount());
    }

    public function testAPaymentShortOfTheDueIsCarriedToTheNextMonth(): void
    {
        $this->care($this->twoMonthsAgo, '08:00', '12:00'); // 10,00.
        $this->care($this->lastMonth, '08:00', '10:00');    // 5,00.
        $first = $this->payment($this->twoMonthsAgo);
        $this->ledger->addInstallment($this->user, $first, 9.0, new \DateTimeImmutable('today'), 'cash', 'acompte');
        self::assertSame(1.0, $first->getRemainingAmount());
        $this->ledger->settle($this->user, $first);

        $second = $this->payment($this->lastMonth);
        self::assertTrue($first->isPaid());
        self::assertSame(1.0, $second->getAdjustmentAmount(), 'Le reste du mois solde est ajoute au suivant.');
        self::assertSame(6.0, $second->getTotalAmount());
        $lines = $this->adjustments()->findForTarget($second);
        self::assertCount(1, $lines);
        self::assertSame(MonthlyPaymentAdjustment::KIND_SETTLEMENT, $lines[0]->getKind());
    }

    public function testARoundedPaymentLeavesANegativeCarry(): void
    {
        $this->care($this->twoMonthsAgo, '08:00', '11:55'); // 3,92 h -> 9,80.
        $this->care($this->lastMonth, '08:00', '10:00');
        $first = $this->payment($this->twoMonthsAgo);
        $this->ledger->addInstallment($this->user, $first, 10.0, new \DateTimeImmutable('today'), 'cash', null);
        $this->ledger->settle($this->user, $first);

        self::assertSame(-0.2, $this->payment($this->lastMonth)->getAdjustmentAmount());
        self::assertSame(4.8, $this->payment($this->lastMonth)->getTotalAmount());
    }

    public function testACareChangedInASettledMonthNeedsAnAgreementThenBecomesACarry(): void
    {
        $care = $this->care($this->twoMonthsAgo, '08:00', '12:00');
        $forgotten = $this->care($this->twoMonthsAgo->modify('+1 day'), '08:00', '10:00');
        $manager = self::getContainer()->get(CareManager::class);
        $manager->changeStatus($forgotten, Care::STATUS_PLANNED, null, false, null);
        $first = $this->payment($this->twoMonthsAgo);
        self::assertSame(10.0, $first->getTotalAmount());
        $this->ledger->addInstallment($this->user, $first, 10.0, new \DateTimeImmutable('today'), 'transfer', null);
        $this->ledger->settle($this->user, $first);

        try {
            $manager->changeStatus($forgotten, Care::STATUS_REALIZED, null, false, null);
            self::fail('Un mois solde ne change pas sans accord.');
        } catch (CareConfirmationRequired $exception) {
            self::assertSame(CareConfirmationRequired::SETTLED, $exception->reason);
            self::assertStringContainsString('+5,00', $exception->getMessage());
        }
        self::assertTrue($forgotten->isPlanned(), 'Rien n\'est enregistre tant que l\'accord manque.');

        $manager->changeStatus($forgotten, Care::STATUS_REALIZED, null, false, null, [CareConfirmationRequired::SETTLED]);
        self::assertTrue($first->isPaid(), 'Le mois reste solde.');
        self::assertSame(10.0, $first->getPaidAmount());
        $pending = $this->adjustments()->findPending($this->user);
        self::assertCount(1, $pending, 'Sans mois suivant, le reliquat attend.');
        self::assertSame(5.0, $pending[0]->getAmount());
        self::assertSame(MonthlyPaymentAdjustment::KIND_CARE_CHANGE, $pending[0]->getKind());

        // Le premier mois non solde qui apparait le recoit.
        $this->care($this->lastMonth, '08:00', '10:00');
        $second = $this->payment($this->lastMonth);
        self::assertSame(5.0, $second->getAdjustmentAmount());
        self::assertSame(10.0, $second->getTotalAmount());
        self::assertSame([], $this->adjustments()->findPending($this->user));

        // Supprimer la garde ajoutee annule le reliquat.
        $manager->delete($forgotten, [CareConfirmationRequired::SETTLED]);
        self::assertSame(0.0, $this->payment($this->lastMonth)->getAdjustmentAmount());
        self::assertNotNull($care->getId());
    }

    public function testReopeningAMonthCancelsItsCarryUnlessTheNextMonthIsSettledToo(): void
    {
        $this->care($this->twoMonthsAgo, '08:00', '12:00');
        $this->care($this->lastMonth, '08:00', '10:00');
        $first = $this->payment($this->twoMonthsAgo);
        $this->ledger->addInstallment($this->user, $first, 8.0, new \DateTimeImmutable('today'), 'cash', null);
        $this->ledger->settle($this->user, $first);
        $second = $this->payment($this->lastMonth);
        self::assertSame(7.0, $second->getTotalAmount());

        $this->ledger->reopen($this->user, $first);
        self::assertFalse($first->isPaid());
        self::assertSame(5.0, $second->getTotalAmount(), 'Le report tombe avec le solde.');
        self::assertSame(8.0, $first->getPaidAmount(), 'Les versements sont conserves.');

        $this->ledger->settle($this->user, $first);
        $this->ledger->addInstallment($this->user, $second, 7.0, new \DateTimeImmutable('today'), 'cash', null);
        $this->ledger->settle($this->user, $second);
        $this->expectException(\DomainException::class);
        $this->ledger->reopen($this->user, $first);
    }

    public function testAManualAdjustmentChangesTheDueAndCanBeRemoved(): void
    {
        $this->care($this->lastMonth, '08:00', '10:00');
        $payment = $this->payment($this->lastMonth);
        $line = $this->ledger->addManualAdjustment($this->user, (string) $payment->getNannySnapshotKey(), -1.5, 'Arrangement', null, $payment);
        self::assertSame(3.5, $payment->getTotalAmount());
        $this->ledger->removeManualAdjustment($this->user, $line);
        self::assertSame(5.0, $payment->getTotalAmount());
    }

    public function testOverlappingCaresNeedAnAgreement(): void
    {
        $day = new \DateTimeImmutable('+4 days');
        $this->care($day, '08:00', '10:00');
        $manager = self::getContainer()->get(CareManager::class);
        $start = new \DateTimeImmutable($day->format('Y-m-d') . ' 09:00');
        $end = new \DateTimeImmutable($day->format('Y-m-d') . ' 11:00');
        try {
            $manager->create($this->user, $this->nanny, $start, $end, 0);
            self::fail('Un chevauchement demande un accord.');
        } catch (CareConfirmationRequired $exception) {
            self::assertSame(CareConfirmationRequired::OVERLAP, $exception->reason);
        }
        $segments = $manager->create($this->user, $this->nanny, $start, $end, 0, null, [CareConfirmationRequired::OVERLAP]);
        self::assertCount(1, $segments);
        self::assertCount(2, self::getContainer()->get(CareRepository::class)->conflictingCareIds($this->nanny));
    }

    public function testApplyingATemplateTwiceDoesNotDoubleTheCares(): void
    {
        $template = (new CareTemplate())->setUser($this->user)->setNanny($this->nanny)->setName('Semaine')->setWeekSchedule([
            'monday' => ['isActive' => true, 'slots' => [['startTime' => '06:45', 'endTime' => '08:05', 'mealsCount' => 0]]],
            'thursday' => ['isActive' => true, 'slots' => [['startTime' => '17:00', 'endTime' => '18:15', 'mealsCount' => 0]]],
        ]);
        $this->entityManager->persist($template);
        $this->entityManager->flush();
        $service = self::getContainer()->get(TemplateApplicationService::class);
        $week = new \DateTimeImmutable('monday next week');

        self::assertCount(2, $service->apply($this->user, $template, $week)['accepted']);
        $again = $service->apply($this->user, $template, $week);
        self::assertCount(0, $again['accepted']);
        self::assertCount(2, $again['rejected']);
        self::assertCount(2, self::getContainer()->get(CareRepository::class)->findForUserAndNanny($this->user, $this->nanny));
    }

    public function testAnInstallmentReportedToTheBankFollowsItsFate(): void
    {
        $this->care($this->lastMonth, '08:00', '12:00');
        $payment = $this->payment($this->lastMonth);
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) self::getContainer()->get(BankEncryptionService::class)->encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(100)->setInitialBalanceDate(new \DateTime('-1 year'));
        $category = (new BankCategory())->setUser($this->user)->setName('Nounou')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($account);
        $this->entityManager->persist($category);
        $this->entityManager->flush();
        $bridge = self::getContainer()->get(KidCareBankBridge::class);

        $installment = $this->ledger->addInstallment($this->user, $payment, 4.0, new \DateTimeImmutable('today'), 'transfer', null);
        $transaction = $bridge->createExpenseForInstallment($this->user, $installment, $account, null);
        $this->entityManager->flush();
        self::assertSame(-4.0, $transaction->getAmount());
        self::assertSame('Nounou', $transaction->getCategory()?->getName());
        self::assertNull($transaction->getMember());

        $bridge->deleteInstallmentTransaction($this->user, $installment);
        $this->ledger->removeInstallment($this->user, $installment);
        $this->entityManager->flush();
        self::assertSame(0.0, $payment->getPaidAmount());
        self::assertNull($this->entityManager->getRepository(\App\Entity\BankTransaction::class)->findOneBy(['user' => $this->user]));
    }

    /**
     * L'operation reportee recoit la personne par defaut du compte; celles deja reportees ne changent pas, et cette
     * personne seule ne demande aucune confirmation au retrait du versement.
     */
    public function testAReportedInstallmentTakesTheDefaultPersonOfItsAccount(): void
    {
        $this->care($this->lastMonth, '08:00', '12:00');
        $payment = $this->payment($this->lastMonth);
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) self::getContainer()->get(BankEncryptionService::class)->encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT);
        $category = (new BankCategory())->setUser($this->user)->setName('Nounou')->setType(BankCategory::TYPE_EXPENSE);
        $member = (new \App\Entity\BankHouseholdMember())->setUser($this->user)->setName('Personne');
        foreach ([$account, $category, $member] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $bridge = self::getContainer()->get(KidCareBankBridge::class);
        $report = fn (float $amount) => $bridge->createExpenseForInstallment($this->user, $this->ledger->addInstallment($this->user, $payment, $amount, new \DateTimeImmutable('today'), 'transfer', null), $account, null);

        $older = $report(1.0);
        $account->setDefaultMember($member);
        $newer = $report(2.0);
        $this->entityManager->flush();
        self::assertSame([null, $member], [$older->getMember(), $newer->getMember()]);

        $installment = $this->entityManager->getRepository(\App\Entity\MonthlyPaymentInstallment::class)->findOneBy(['bankTransaction' => $newer]);
        self::assertNotNull($installment);
        $removal = self::getContainer()->get(\App\Service\KidCareInstallmentRemoval::class);
        self::assertNull($removal->confirmation($this->user, $installment));
        $removal->remove($this->user, $installment);
        $this->entityManager->flush();
        self::assertSame([$older], $this->entityManager->getRepository(\App\Entity\BankTransaction::class)->findBy(['user' => $this->user]));
    }

    private function care(\DateTimeImmutable $day, string $start, string $end): Care
    {
        $segments = self::getContainer()->get(CareManager::class)->create(
            $this->user,
            $this->nanny,
            new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $start),
            new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $end),
            0,
        );

        return $segments[0];
    }

    private function payment(\DateTimeImmutable $day): MonthlyPayment
    {
        $payment = self::getContainer()->get(MonthlyPaymentRepository::class)->findOneFor($this->user, $this->nanny, $day->format('Y-m'));
        self::assertInstanceOf(MonthlyPayment::class, $payment);

        return $payment;
    }

    private function adjustments(): MonthlyPaymentAdjustmentRepository
    {
        return self::getContainer()->get(MonthlyPaymentAdjustmentRepository::class);
    }
}
