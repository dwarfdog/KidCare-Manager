<?php

namespace App\Tests\Functional;

use App\Service\BankDebtCapacityService;
use App\Service\BankLoanCalculator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Fins de prêt et nouvelle mensualité, avec un prêt qui commence plus tard: les mensualités
 * « après » viennent des échéanciers, jamais d'une soustraction qui retirerait une mensualité pas encore due.
 */
final class BankDebtCapacityReleaseTest extends KernelTestCase
{
    public function testReleasesUseTheSchedulesOfTheFollowingMonths(): void
    {
        $service = $this->service();
        $rows = $service->releaseCalendar($this->indicators(), $this->overview());

        self::assertSame(['Maison', 'Voiture'], array_map(static fn (array $row): string => $row['loan']['name'], $rows));
        self::assertSame(300.0, $rows[0]['loans_after'], 'Avril 2027: la Voiture a commencé, elle compte.');
        self::assertSame(30.0, $rows[0]['ratio_after']);
        self::assertSame(0.0, $rows[1]['loans_after'], 'Après la Voiture: plus rien, et jamais un montant négatif.');
    }

    public function testANewLoanFitsOnlyWhenEveryFollowingMonthStaysUnderTheLimit(): void
    {
        // 300 + 100 = 40 % des revenus: pas tout de suite. Après la Maison, la Voiture garde 300 € par mois jusqu'à fin
        // 2030: toujours 40 %. La mensualité ne tient qu'à partir de janvier 2031.
        $result = $this->service()->simulateNewLoan($this->indicators(), $this->overview(), null, 12, null, 100.0);

        self::assertFalse($result['feasible_now']);
        self::assertInstanceOf(\DateTimeImmutable::class, $result['feasible_from']);
        self::assertSame('2031-01-01', $result['feasible_from']->format('Y-m-d'));
    }

    public function testALoanStartingLaterLimitsHowLongANewLoanFits(): void
    {
        // 300 + 40 = 34 % aujourd'hui. En mars 2027, une LOA de 100 € commence pendant la Maison: 300 + 100 + 40 = 44 %.
        // Supportable jusqu'en février 2027 seulement; sur toute sa durée à partir de janvier 2030 (fin de la LOA).
        $overview = $this->overview();
        $overview[BankLoanCalculator::STATUS_ACTIVE][] = $this->loan('LOA', '2027-03-01', '2029-12-01', 100.0);
        $result = $this->service()->simulateNewLoan($this->indicators(), $overview, null, 48, null, 40.0);

        self::assertSame(34.0, $result['ratio_after']);
        self::assertFalse($result['feasible_now']);
        self::assertSame('2027-02-01', $result['feasible_until']?->format('Y-m-d'));
        self::assertSame('2027-03-01', $result['breach_month']?->format('Y-m-d'));
        self::assertSame(44.0, $result['breach_ratio']);
        self::assertSame('2030-01-01', $result['feasible_from']?->format('Y-m-d'));

        // Sans la LOA: supportable dès maintenant, rien à signaler.
        $plain = $this->service()->simulateNewLoan($this->indicators(), $this->overview(), null, 48, null, 40.0);
        self::assertTrue($plain['feasible_now']);
        self::assertNull($plain['feasible_until']);
    }

    private function service(): BankDebtCapacityService
    {
        self::bootKernel();

        return static::getContainer()->get(BankDebtCapacityService::class);
    }

    /** @return array<string, mixed> */
    private function indicators(): array
    {
        return ['loans' => 300.0, 'income' => 1000.0, 'debt_ratio' => 30.0, 'living_after_fixed' => 500.0];
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        return [
            BankLoanCalculator::STATUS_ACTIVE => [
                // Commence en avril 2027, juste après la fin de la Maison.
                $this->loan('Voiture', '2027-04-05', '2030-12-05', 300.0),
                $this->loan('Maison', '2027-01-10', '2027-03-10', 300.0),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function loan(string $name, string $first, string $last, float $monthly): array
    {
        $schedule = [];
        for ($date = new \DateTimeImmutable($first); $date <= new \DateTimeImmutable($last); $date = $date->modify('+1 month')) {
            $schedule[] = ['date' => $date, 'payment' => $monthly];
        }

        return ['name' => $name, 'end_date' => new \DateTimeImmutable($last), 'monthly' => $monthly, 'schedule' => $schedule];
    }
}
