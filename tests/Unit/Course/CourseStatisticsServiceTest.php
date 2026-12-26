<?php

namespace App\Tests\Unit\Course;

use App\Entity\BankRecurringRule;
use App\Entity\User;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use App\Service\BankPayPeriods;
use App\Service\Course\CourseStatisticsService;
use PHPUnit\Framework\TestCase;

/**
 * La periode de la depense Courses est la periode de paie de la Banque (App\Service\BankPayPeriods, du salaire a la
 * veille du suivant) plutot que le mois civil, avec repli sur le mois civil sans salaire ni revenu mensuel.
 *
 * dashboard() fige "aujourd'hui" en interne (new \DateTimeImmutable('today')), donc ces tests ancrent la
 * regle de recurrence sur la date du jour reelle (today = jour d'occurrence du salaire) plutot que sur
 * une date figee, pour rester corrects quel que soit le jour d'execution.
 */
final class CourseStatisticsServiceTest extends TestCase
{
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->encryption = new BankEncryptionService(base64_encode(str_repeat('b', 32)));
    }

    public function testUsesTheSalaryPeriodBoundsWhenASalaryReferenceIsConfigured(): void
    {
        $user = new User();
        $today = new \DateTimeImmutable('today');
        // La regle de salaire "tombe" aujourd'hui: par definition, aujourd'hui ouvre la periode courante.
        $rule = (new BankRecurringRule())
            ->setStartDate($today)
            ->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)
            ->setSalaryReference(true);
        (new \ReflectionProperty($rule, 'id'))->setValue($rule, 1);

        // Veille du prochain salaire: le meme jour du mois suivant, ou son dernier jour (« +1 mois » de PHP deborderait
        // les 29, 30 et 31).
        $month = $today->modify('first day of next month');
        $expectedEnd = $month->setDate((int) $month->format('Y'), (int) $month->format('m'), min((int) $today->format('j'), (int) $month->format('t')))->modify('-1 day');

        $receiptRepository = $this->createMock(CourseReceiptRepository::class);
        $receiptRepository->expects(self::once())->method('findConfirmedForUserPeriod')->with(
            $user,
            self::callback(static fn (\DateTimeInterface $d) => $d->format('Y-m-d') === $today->format('Y-m-d')),
            self::callback(static fn (\DateTimeInterface $d) => $d->format('Y-m-d') === $expectedEnd->format('Y-m-d')),
        )->willReturn([]);
        $receiptRepository->method('findPendingReviewForUser')->willReturn([]);
        $receiptRepository->method('findConfirmedForUser')->willReturn([]);

        $service = new CourseStatisticsService($receiptRepository, $this->encryption, $this->periods([$rule]), $this->createMock(\App\Repository\CourseReceiptPaymentRepository::class), $this->createMock(\App\Repository\CourseReceiptLineRepository::class));
        $dashboard = $service->dashboard($user);

        self::assertSame(sprintf('Période du %s au %s', $today->format('d/m'), $expectedEnd->format('d/m')), $dashboard['periodLabel']);
    }

    public function testFallsBackToCalendarMonthWhenNoSalaryReferenceIsConfigured(): void
    {
        $user = new User();
        $today = new \DateTimeImmutable('today');
        $monthStart = $today->modify('first day of this month');
        $monthEnd = $today->modify('last day of this month');

        $receiptRepository = $this->createMock(CourseReceiptRepository::class);
        $receiptRepository->expects(self::once())->method('findConfirmedForUserPeriod')->with(
            $user,
            self::callback(static fn (\DateTimeInterface $d) => $d->format('Y-m-d') === $monthStart->format('Y-m-d')),
            self::callback(static fn (\DateTimeInterface $d) => $d->format('Y-m-d') === $monthEnd->format('Y-m-d')),
        )->willReturn([]);
        $receiptRepository->method('findPendingReviewForUser')->willReturn([]);
        $receiptRepository->method('findConfirmedForUser')->willReturn([]);

        // « dont hors Banque »: la somme des paiements de ces tickets qu'aucune operation de la Banque ne porte.
        $payments = $this->createMock(\App\Repository\CourseReceiptPaymentRepository::class);
        $payments->expects(self::once())->method('sumOutsideBank')->with($user, [])->willReturn(12.5);
        $service = new CourseStatisticsService($receiptRepository, $this->encryption, $this->periods([]), $payments, $this->deposits($user));
        $dashboard = $service->dashboard($user);

        self::assertSame('Ce mois-ci', $dashboard['periodLabel']);
        self::assertSame(12.5, $dashboard['periodOutsideBank']);
        self::assertSame(1.75, $dashboard['periodDeposits']);
    }

    /** « dont consignes payées »: les lignes de consigne des memes tickets. */
    private function deposits(User $user): \App\Repository\CourseReceiptLineRepository
    {
        $lines = $this->createMock(\App\Repository\CourseReceiptLineRepository::class);
        $lines->expects(self::once())->method('sumPaidDeposits')->with($user, [])->willReturn(1.75);

        return $lines;
    }

    /** @param BankRecurringRule[] $rules */
    private function periods(array $rules): BankPayPeriods
    {
        $repository = $this->createMock(BankRecurringRuleRepository::class);
        $repository->method('findActiveForUser')->willReturn($rules);

        return new BankPayPeriods($repository, $this->createMock(\Doctrine\DBAL\Connection::class));
    }
}
