<?php

namespace App\Tests\Unit\Bank;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Service\BankLoanCalculator;
use App\Service\BankLoanEvolution;
use PHPUnit\Framework\TestCase;

/**
 * Evolution des prets mois par mois (fenetre « Évolution »): passe reconstitue a partir du capital constate, avenir
 * tire de l'echeancier, decoupage de la mensualite, taux d'endettement et reste a vivre, fins de pret.
 */
final class BankLoanEvolutionTest extends TestCase
{
    private const INDICATORS = ['income' => 2000.0, 'fixed_charges' => 500.0, 'limit' => 35.0];

    public function testThePastIsRebuiltBackwardsFromTheStatedCapitalAndTheFutureFollowsTheSchedule(): void
    {
        // Capital constate: 800 le 15 novembre, apres les echeances de septembre et d'octobre.
        $row = $this->row('Auto', 800.0, '2026-11-15', ['2026-09-05', '2026-10-05', '2026-11-20'], 100.0, 7);
        $result = $this->evolution()->build(new User(), $this->overview([$row]), self::INDICATORS, null, new \DateTimeImmutable('2026-12-01'));

        self::assertSame('2026-09', $result['months'][0]);
        self::assertSame(3, $result['today_index']);
        self::assertSame([900.0, 800.0, 700.0, 600.0, 500.0], array_slice($result['total']['capital'], 0, 5));
        self::assertSame([100.0, 100.0, 100.0, 100.0], array_slice($result['total']['payment'], 0, 4));
        self::assertSame(0.0, $result['total']['capital'][count($result['months']) - 1], 'Le capital tombe a zero a la derniere echeance.');
        self::assertSame(array_sum($result['total']['payment']), array_sum($result['total']['principal']), 'Sans taux ni assurance, toute la mensualite rembourse du capital.');
        self::assertFalse($result['loans'][0]['rated'], 'Sans taux: la fenetre le signale dans sa note.');
    }

    public function testOnlyAPositiveRateCountsAsRated(): void
    {
        $rated = $this->row('Avec taux', 800.0, '2026-11-15', [], 100.0, 7);
        $rated['rate'] = 1.5;
        $zero = $this->row('Taux zero', 800.0, '2026-11-15', [], 100.0, 7);
        $zero['rate'] = 0.0;
        $result = $this->evolution()->build(new User(), $this->overview([$rated, $zero]), self::INDICATORS, null, new \DateTimeImmutable('2026-12-01'));
        $byName = array_column($result['loans'], 'rated', 'name');

        self::assertSame(['Avec taux' => true, 'Taux zero' => false], $byName);
    }

    public function testInsuranceAndInterestAreSplitOutOfTheScheduledPayment(): void
    {
        $row = $this->row('Immo', 1000.0, '2026-11-15', [], 100.0, 2);
        $row['insurance'] = 10.0;
        foreach ($row['schedule'] as $index => $item) {
            $row['schedule'][$index]['interest'] = 15.0; // Interets 5 + assurance 10.
        }
        $result = $this->evolution()->build(new User(), $this->overview([$row]), self::INDICATORS, null, new \DateTimeImmutable('2026-12-01'));
        $index = array_search('2026-12', $result['months'], true);

        self::assertSame(10.0, $result['total']['insurance'][$index]);
        self::assertSame(5.0, $result['total']['interest'][$index]);
        self::assertSame(85.0, $result['total']['principal'][$index]);
    }

    public function testLoanEndsAreMarkedWithTheFreedPayment(): void
    {
        $short = $this->row('Court', 200.0, '2026-11-15', [], 100.0, 2);
        $long = $this->row('Long', 500.0, '2026-11-15', [], 50.0, 10);
        $result = $this->evolution()->build(new User(), $this->overview([$short, $long]), self::INDICATORS, null, new \DateTimeImmutable('2026-12-01'));

        self::assertSame(['Court', 'Long'], array_column($result['ends'], 'name'));
        self::assertSame([100.0, 50.0], array_column($result['ends'], 'freed'));
        self::assertSame('2027-01', $result['months'][$result['ends'][0]['index']]);
        self::assertFalse($result['ends'][0]['past']);
        self::assertCount(2, $result['loans']);
    }

    public function testRatioAndLivingComeFromTheHomeChartAndAreUnknownBeforeItsFirstMonth(): void
    {
        $row = $this->row('Auto', 800.0, '2026-11-15', ['2026-09-05', '2026-10-05', '2026-11-20'], 100.0, 7);
        $evolution = $this->evolution();
        $result = $evolution->build(new User(), $this->overview([$row]), self::INDICATORS, null, new \DateTimeImmutable('2026-12-01'));
        self::assertSame([null], array_unique($result['total']['living'], SORT_REGULAR), 'build() seul: taux et reste a vivre inconnus.');

        // Accueil: historique complet des comptes courants a partir d'octobre 2026.
        $budget = $this->budget(array_values(array_filter($result['months'], static fn (string $key): bool => $key >= '2026-10')), 2000.0, 1400.0, 5.0);
        $budget['total']['living'][0] = 900.0;
        $result = $evolution->attachBudget($result, $budget);

        self::assertSame('2026-09', $result['months'][0]);
        self::assertSame([null, 900.0, 1400.0], array_slice($result['total']['living'], 0, 3), 'Les memes valeurs que l\'accueil, inconnues avant son premier mois.');
        self::assertSame([null, 5.0], array_slice($result['total']['ratio'], 0, 2));
        self::assertSame(2000.0, $result['total']['income'][1]);
        self::assertSame('2026-10', $result['budget']['first']);
    }

    public function testFocusKeepsOneLoanItsShareOfTheRatioAndTheGlobalLivingAmount(): void
    {
        $first = $this->row('Premier', 1000.0, '2026-11-15', [], 100.0, 10);
        $second = $this->row('Second', 1000.0, '2026-11-15', [], 300.0, 4);
        $evolution = $this->evolution();
        $result = $evolution->build(new User(), $this->overview([$first, $second]), self::INDICATORS, $first['account'], new \DateTimeImmutable('2026-12-01'));
        $index = $result['today_index'];
        $result = $evolution->attachBudget($result, $this->budget($result['months'], 2000.0, 1100.0, 20.0));

        self::assertSame([], $result['loans'], 'La fiche d\'un pret ne transmet pas le detail des autres prets.');
        self::assertSame('Premier', $result['focus']['name']);
        self::assertSame(5.0, $result['focus']['ratio'][$index], 'Part de ce pret: sa mensualite / revenus du mois.');
        self::assertSame(20.0, $result['total']['ratio'][$index]);
        self::assertSame(1100.0, $result['total']['living'][$index], 'Le reste a vivre reste celui de tous les prets.');
        self::assertSame(['Premier'], array_column($result['ends'], 'name'));
    }

    public function testWithoutIncomeTheRatioIsUnknown(): void
    {
        $row = $this->row('Auto', 300.0, '2026-11-15', [], 100.0, 3);
        $evolution = $this->evolution();
        $result = $evolution->build(new User(), $this->overview([$row]), ['income' => 0.0, 'fixed_charges' => 0.0, 'limit' => 35.0], $row['account'], new \DateTimeImmutable('2026-12-01'));
        $result = $evolution->attachBudget($result, $this->budget($result['months'], 0.0, -100.0, null));

        self::assertSame([null], array_unique($result['total']['ratio'], SORT_REGULAR));
        self::assertSame([null], array_unique($result['focus']['ratio'], SORT_REGULAR), 'Sans revenu, la part du taux est inconnue.');
    }

    public function testLoanStartsAreTheFirstPaymentOrTheFundsAndTheRepayment(): void
    {
        $later = $this->row('Plus tard', 1000.0, '2026-11-15', [], 100.0, 10);
        $later['first_capital_date'] = new \DateTimeImmutable('2027-03-05');
        $deferred = $this->row('Differe', 1000.0, '2026-11-15', [], 100.0, 10);
        $deferred['deferral'] = ['funds_date' => new \DateTime('2026-10-20'), 'until' => new \DateTimeImmutable('2027-01-05'), 'payment' => 30.0];
        $deferred['first_capital_date'] = new \DateTimeImmutable('2027-02-05');
        $started = $this->row('Deja en cours', 1000.0, '2026-11-15', [], 100.0, 10);
        $result = $this->evolution()->build(new User(), $this->overview([$later, $deferred, $started]), self::INDICATORS, null, new \DateTimeImmutable('2026-12-01'));

        $starts = array_map(static fn (array $start): array => [$start['name'], $start['kind'], $result['months'][$start['index']], $start['date'], $start['amount'], $start['until'], $start['past']], $result['starts']);
        self::assertSame([
            ['Differe', 'funds', '2026-10', '2026-10-20', 30.0, '2027-01-05', true],
            ['Differe', 'repayment', '2027-02', '2027-02-05', 100.0, null, false],
            ['Plus tard', 'first', '2027-03', '2027-03-05', 100.0, null, false],
        ], $starts, 'Fonds verses avant le capital constate: le mois est ajoute. Un pret saisi deja en cours n\'a pas de debut.');
    }

    /**
     * Resultat minimal de BankBudgetEvolution::build(): memes revenus, reste a vivre et taux chaque mois.
     *
     * @param list<string> $months
     *
     * @return array<string, mixed>
     */
    private function budget(array $months, float $income, float $living, ?float $ratio): array
    {
        $count = count($months);

        return [
            'months' => $months,
            'has_accounts' => true,
            'history_start' => $months[0] . '-01',
            'partial_month' => null,
            'total' => ['income' => array_fill(0, $count, $income), 'living' => array_fill(0, $count, $living), 'ratio' => array_fill(0, $count, $ratio)],
        ];
    }

    private function evolution(): BankLoanEvolution
    {
        $repository = $this->createMock(BankAccountRepository::class);
        $repository->method('findBy')->willReturn([]);
        // Le calculateur ne sert qu'aux prets clotures, absents ici.
        $calculator = (new \ReflectionClass(BankLoanCalculator::class))->newInstanceWithoutConstructor();

        return new BankLoanEvolution($calculator, $repository);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function overview(array $rows): array
    {
        return [BankLoanCalculator::STATUS_ACTIVE => $rows, BankLoanCalculator::STATUS_INCOMPLETE => [], BankLoanCalculator::STATUS_FINISHED => []];
    }

    /**
     * Ligne au format de BankLoanCalculator::describe(): echeances realisees aux dates donnees, puis un echeancier
     * mensuel le 5 a partir de decembre 2026 jusqu'a solder le capital restant.
     *
     * @param list<string> $realizedDates
     *
     * @return array<string, mixed>
     */
    private function row(string $name, float $referenceCapital, string $referenceDate, array $realizedDates, float $monthly, int $initialMonths): array
    {
        $account = (new BankAccount())->setType(BankAccount::TYPE_LOAN);
        $realized = [];
        $reference = new \DateTimeImmutable($referenceDate);
        $remaining = $referenceCapital;
        foreach ($realizedDates as $date) {
            $realized[] = (new BankTransaction())->setDate(new \DateTime($date))->setAmount(-$monthly)->setStatus(BankTransaction::STATUS_REAL);
            if (new \DateTimeImmutable($date) > $reference) {
                $remaining -= $monthly;
            }
        }
        $schedule = [];
        $date = new \DateTimeImmutable('2026-12-05');
        $left = $remaining;
        while ($left > 0.005) {
            $payment = min($monthly, $left);
            $left = round($left - $payment, 2);
            $schedule[] = ['date' => $date, 'occurrence' => $date, 'payment' => $payment, 'expected' => $payment, 'interest' => 0.0, 'capital' => $payment, 'remaining' => $left, 'transaction' => null];
            $date = $date->modify('+1 month');
        }

        return [
            'account' => $account,
            'name' => $name,
            'status' => BankLoanCalculator::STATUS_ACTIVE,
            'rate' => null,
            'insurance' => 0.0,
            'reference_capital' => $referenceCapital,
            'reference_date' => $reference,
            'realized' => $realized,
            'schedule' => $schedule,
            'remaining' => $remaining,
            'initial' => $monthly * $initialMonths,
            'monthly' => $monthly,
            'end_date' => $schedule !== [] ? $schedule[count($schedule) - 1]['date'] : null,
            'never_ends' => false,
        ];
    }
}
