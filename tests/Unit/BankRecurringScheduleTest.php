<?php

namespace App\Tests\Unit;

use App\Entity\BankRecurringRule;
use App\Service\BankRecurringSchedule;
use PHPUnit\Framework\TestCase;

final class BankRecurringScheduleTest extends TestCase
{
    public function testMonthlyOccurrencesKeepOriginalDayWhenMonthIsShorter(): void
    {
        $rule = (new BankRecurringRule())
            ->setStartDate(new \DateTimeImmutable('2026-01-31'))
            ->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY);
        $schedule = new BankRecurringSchedule();

        $february = $schedule->nextOccurrence($rule, new \DateTimeImmutable('2026-01-31'));
        $march = $schedule->nextOccurrence($rule, $february);

        self::assertSame('2026-02-28', $february->format('Y-m-d'));
        self::assertSame('2026-03-31', $march->format('Y-m-d'));
    }

    public function testYearlyOccurrencesKeepLeapDayAnchorWhenPossible(): void
    {
        $rule = (new BankRecurringRule())
            ->setStartDate(new \DateTimeImmutable('2024-02-29'))
            ->setFrequency(BankRecurringRule::FREQUENCY_YEARLY);
        $schedule = new BankRecurringSchedule();

        $first = $schedule->nextOccurrence($rule, new \DateTimeImmutable('2024-02-29'));
        $second = $schedule->nextOccurrence($rule, $first);
        $third = $schedule->nextOccurrence($rule, $second);
        $fourth = $schedule->nextOccurrence($rule, $third);

        self::assertSame('2025-02-28', $first->format('Y-m-d'));
        self::assertSame('2026-02-28', $second->format('Y-m-d'));
        self::assertSame('2027-02-28', $third->format('Y-m-d'));
        self::assertSame('2028-02-29', $fourth->format('Y-m-d'));
    }

    public function testFirstOnOrAfterJumpsStraightToTheGridWithoutWalkingFromTheStart(): void
    {
        $schedule = new BankRecurringSchedule();
        $monthly = $this->rule('2020-01-31', BankRecurringRule::FREQUENCY_MONTHLY);
        self::assertSame('2026-02-28', $schedule->firstOnOrAfter($monthly, new \DateTimeImmutable('2026-02-01'))?->format('Y-m-d'));
        self::assertSame('2026-03-31', $schedule->firstOnOrAfter($monthly, new \DateTimeImmutable('2026-03-01'))?->format('Y-m-d'));
        self::assertSame('2020-01-31', $schedule->firstOnOrAfter($monthly, new \DateTimeImmutable('2019-06-01'))?->format('Y-m-d'));

        $yearly = $this->rule('2024-02-29', BankRecurringRule::FREQUENCY_YEARLY);
        self::assertSame('2027-02-28', $schedule->firstOnOrAfter($yearly, new \DateTimeImmutable('2026-03-01'))?->format('Y-m-d'));
    }

    public function testEndDateBoundsEveryLookup(): void
    {
        $schedule = new BankRecurringSchedule();
        $rule = $this->rule('2026-01-10', BankRecurringRule::FREQUENCY_MONTHLY)->setEndDate(new \DateTimeImmutable('2026-03-15'));

        self::assertNull($schedule->firstOnOrAfter($rule, new \DateTimeImmutable('2026-03-11')));
        self::assertSame('2026-03-10', $schedule->lastOnOrBefore($rule, new \DateTimeImmutable('2026-12-31'))?->format('Y-m-d'));
        self::assertNull($schedule->lastOnOrBefore($rule, new \DateTimeImmutable('2026-01-09')));
        self::assertSame(
            ['2026-01-10', '2026-02-10', '2026-03-10'],
            array_map(static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'), $schedule->between($rule, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2030-01-01'))),
        );
    }

    public function testFirstAfterIsStrict(): void
    {
        $schedule = new BankRecurringSchedule();
        $rule = $this->rule('2026-01-25', BankRecurringRule::FREQUENCY_MONTHLY);

        self::assertSame('2026-03-25', $schedule->firstAfter($rule, new \DateTimeImmutable('2026-02-25'))?->format('Y-m-d'));
        self::assertSame('2026-02-25', $schedule->firstAfter($rule, new \DateTimeImmutable('2026-02-24'))?->format('Y-m-d'));
    }

    public function testASlotIdentifiesThePeriodWhateverTheDayInIt(): void
    {
        $schedule = new BankRecurringSchedule();
        $monthly = $this->rule('2026-01-15', BankRecurringRule::FREQUENCY_MONTHLY);
        // Une occurrence generee quand la regle tombait le 8 occupe toujours le mois, meme si la regle tombe ensuite le
        // 15.
        self::assertSame($schedule->slotKey($monthly, new \DateTimeImmutable('2026-11-08')), $schedule->slotKey($monthly, new \DateTimeImmutable('2026-11-15')));
        self::assertNotSame($schedule->slotKey($monthly, new \DateTimeImmutable('2026-11-15')), $schedule->slotKey($monthly, new \DateTimeImmutable('2026-12-15')));

        $yearly = $this->rule('2026-03-10', BankRecurringRule::FREQUENCY_YEARLY);
        self::assertSame($schedule->slotKey($yearly, new \DateTimeImmutable('2027-03-10')), $schedule->slotKey($yearly, new \DateTimeImmutable('2027-04-02')));
        self::assertNotSame($schedule->slotKey($yearly, new \DateTimeImmutable('2027-03-10')), $schedule->slotKey($yearly, new \DateTimeImmutable('2028-03-10')));
    }

    public function testAmountsAreBroughtBackToAMonth(): void
    {
        $schedule = new BankRecurringSchedule();

        self::assertSame(-100.0, $schedule->monthlyEquivalent($this->rule('2026-01-05', BankRecurringRule::FREQUENCY_MONTHLY)->setSignedAmount(-100)));
        self::assertSame(-100.0, $schedule->monthlyEquivalent($this->rule('2026-01-05', BankRecurringRule::FREQUENCY_YEARLY)->setSignedAmount(-1200)));
        self::assertSame(-1200.0, $schedule->yearlyEquivalent($this->rule('2026-01-05', BankRecurringRule::FREQUENCY_MONTHLY)->setSignedAmount(-100)));
    }

    private function rule(string $start, string $frequency): BankRecurringRule
    {
        return (new BankRecurringRule())->setStartDate(new \DateTimeImmutable($start))->setFrequency($frequency);
    }
}
