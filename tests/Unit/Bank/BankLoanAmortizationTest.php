<?php

namespace App\Tests\Unit\Bank;

use App\Service\BankDebtCapacityService;
use App\Service\BankLoanAmortization;
use PHPUnit\Framework\TestCase;

final class BankLoanAmortizationTest extends TestCase
{
    public function testWithoutRateEachPaymentReducesTheCapitalInFull(): void
    {
        self::assertSame(700.0, BankLoanAmortization::remainingAfter(1000.0, null, [100.0, 100.0, 100.0]));
        self::assertSame(0.0, BankLoanAmortization::interest(1000.0, null));
    }

    public function testWithARateInterestIsPaidFirst(): void
    {
        // 12 % par an = 1 % par mois: 10 EUR d'interets sur 1 000 EUR, donc 90 EUR de capital pour une echeance de 100
        // EUR.
        self::assertSame(10.0, BankLoanAmortization::interest(1000.0, 12.0));
        self::assertSame(90.0, BankLoanAmortization::capitalPart(1000.0, 12.0, 100.0));
        self::assertSame(910.0, BankLoanAmortization::remainingAfter(1000.0, 12.0, [100.0]));
        // Deuxieme echeance: 9,10 EUR d'interets sur 910 EUR.
        self::assertSame(819.1, BankLoanAmortization::remainingAfter(1000.0, 12.0, [100.0, 100.0]));
    }

    public function testCapitalNeverGoesBelowZeroNorUp(): void
    {
        self::assertSame(0.0, BankLoanAmortization::remainingAfter(150.0, null, [100.0, 100.0]));
        // Une echeance inferieure aux interets ne fait pas remonter le capital.
        self::assertSame(1000.0, BankLoanAmortization::remainingAfter(1000.0, 12.0, [5.0]));
    }

    public function testMonthsToRepay(): void
    {
        self::assertSame(10, BankLoanAmortization::monthsToRepay(1000.0, 100.0, null));
        self::assertSame(11, BankLoanAmortization::monthsToRepay(1001.0, 100.0, null));
        self::assertSame(0, BankLoanAmortization::monthsToRepay(0.0, 100.0, null));
        self::assertSame(11, BankLoanAmortization::monthsToRepay(1000.0, 100.0, 12.0));
        self::assertNull(BankLoanAmortization::monthsToRepay(1000.0, 10.0, 12.0), 'La mensualite ne couvre que les interets.');
        self::assertNull(BankLoanAmortization::monthsToRepay(1000.0, 0.0, null));
    }

    public function testAnnuityAndPrincipalAreInverse(): void
    {
        self::assertSame(250.0, BankDebtCapacityService::annuity(3000.0, null, 12));
        $monthly = BankDebtCapacityService::annuity(10000.0, 4.0, 48);
        self::assertEqualsWithDelta(225.79, $monthly, 0.01);
        self::assertEqualsWithDelta(10000.0, BankDebtCapacityService::principal($monthly, 4.0, 48), 0.5);
    }

    public function testTheRateIsRecoveredFromTwoStatementsAndThePaymentsBetweenThem(): void
    {
        $payments = array_fill(0, 12, 1000.0);
        $after = BankLoanAmortization::remainingAfter(100000.0, 3.0, $payments);

        self::assertEqualsWithDelta(3.0, BankLoanAmortization::estimateRate(100000.0, $after, $payments), 0.02);
        self::assertSame(0.0, BankLoanAmortization::estimateRate(12000.0, 0.0, $payments), 'Tout le versement a rembourse le capital: taux nul.');
        self::assertNull(BankLoanAmortization::estimateRate(100000.0, 80000.0, $payments), 'Le capital ne peut pas baisser plus que les sommes versees.');
        self::assertNull(BankLoanAmortization::estimateRate(100000.0, 99000.0, []));
    }

    public function testInsuranceDoesNotRepayTheCapital(): void
    {
        self::assertSame(900.0, BankLoanAmortization::capitalPart(100000.0, null, 1000.0, 100.0));
        self::assertSame(98200.0, BankLoanAmortization::remainingAfter(100000.0, null, [1000.0, 1000.0], 100.0));
        $withInsurance = BankLoanAmortization::estimateRate(100000.0, BankLoanAmortization::remainingAfter(100000.0, 2.0, array_fill(0, 12, 1000.0), 50.0), array_fill(0, 12, 1000.0), 50.0);
        self::assertEqualsWithDelta(2.0, $withInsurance, 0.02);
    }
}
