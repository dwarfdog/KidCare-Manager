<?php

namespace App\Tests\Unit\Course;

use App\Entity\BankRecurringRule;
use App\Entity\CourseBudget;
use App\Entity\CourseCategory;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Repository\BankBudgetRepository;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\CourseBudgetRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankPayPeriods;
use App\Service\Course\CourseBudgetCalculator;
use App\Service\Course\CourseBudgetStatus;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * « Budget courses »: repartition d'un ticket par famille, bornes de periode, familles comptees, estimation.
 *
 * Salaire le 25, « aujourd'hui » le 15/12/2026.
 */
final class CourseBudgetTest extends TestCase
{
    /** @var array<string, CourseCategory> */
    private array $families = [];

    protected function setUp(): void
    {
        foreach (['Épicerie', 'Boissons', 'Maison'] as $name) {
            $this->families[$name] = (new CourseCategory())->setName($name);
        }
    }

    public function testAReceiptIsSpreadOverItsFamiliesToTheCent(): void
    {
        self::assertSame(['a' => 700, 'b' => 300], CourseBudgetCalculator::spread(1000, ['a' => 700, 'b' => 300]));
        // Remise de 1,00 € sans famille: au prorata, et la somme reste le total du ticket.
        self::assertSame(['a' => 600, 'b' => 300], CourseBudgetCalculator::spread(900, ['a' => 667, 'b' => 333]));
        $thirds = CourseBudgetCalculator::spread(1000, ['a' => 300, 'b' => 300, 'c' => 300]);
        self::assertSame(1000, array_sum($thirds));
        self::assertSame([333, 333, 334], [min($thirds), $thirds['c'], max($thirds)]);
        // Une consigne rendue garde son montant et ne recoit rien de la remise.
        self::assertSame(['a' => 900, 'b' => -200], CourseBudgetCalculator::spread(700, ['a' => 1000, 'b' => -200]));
        self::assertSame([CourseBudgetCalculator::NO_FAMILY => 500], CourseBudgetCalculator::spread(500, []));
    }

    public function testTheUsualSpendingNeedsThreePeriods(): void
    {
        $past = [['cents' => 60000, 'days' => 30], ['cents' => 90000, 'days' => 30], ['cents' => 30000, 'days' => 30]];
        self::assertSame(18000, CourseBudgetCalculator::usual($past, 9));
        self::assertSame(0, CourseBudgetCalculator::usual($past, 0));
        self::assertNull(CourseBudgetCalculator::usual(array_slice($past, 1), 9));
    }

    public function testCountedFamiliesEstimateAndSignals(): void
    {
        // 92 jours a 10 € par jour en epicerie, 1 € par jour en boissons, et de la maison, hors budget.
        $status = $this->status(['2026-11-25' => ['Épicerie' => 400, 'Boissons' => 50, 'Maison' => 30], '2026-10-25' => ['Épicerie' => 920, 'Maison' => 500], '2026-09-25' => [], '2026-08-25' => ['Boissons' => 92]], 500, ['Maison'], ['Boissons' => 45, 'Épicerie' => 470]);
        self::assertNotNull($status);
        self::assertSame(['2026-12', '2026-11-25', '2026-12-24'], [$status['period']['key'], $status['period']['start']->format('Y-m-d'), $status['period']['end']->format('Y-m-d')]);
        self::assertSame([45000, 3000, 5000], [$status['spent'], $status['outside'], $status['remaining']]);
        // 11 € par jour sur les 9 jours restants.
        self::assertSame(['spent' => 45000, 'usual' => 9900, 'total' => 54900, 'days' => 9], $status['estimate']);
        self::assertSame([CourseBudgetStatus::RISK, 'À ce rythme, l\'objectif serait dépassé d\'environ 49 €'], [$status['state'], $status['message']]);
        self::assertSame([[null, false], ['Épicerie', false], ['Boissons', true]], array_map(static fn (array $one): array => [$one['family'], $one['over']], $status['signals']));
        $rows = array_column($status['families'], null, 'name');
        self::assertSame(['Objectif dépassé de 5 €', -500], [$rows['Boissons']['message'], $rows['Boissons']['remaining']]);
        self::assertSame(['Maison'], array_column($status['outsideFamilies'], 'name'));
        // 45 + 470 > 500: dit, pas refuse.
        self::assertSame(51500, $status['familyTargets']);
    }

    public function testNoEstimateWithoutThreeCompletePeriods(): void
    {
        // Premier ticket le 26/09: la periode du 25/09 n'est pas couverte en entier.
        $status = $this->status(['2026-11-25' => ['Épicerie' => 100], '2026-10-25' => ['Épicerie' => 3000]], 200, first: '2026-09-26');
        self::assertNotNull($status);
        self::assertNull($status['estimate']);
        self::assertSame([1, CourseBudgetStatus::OK], [$status['pastPeriods'], $status['state']]);
    }

    public function testOverrunAndPendingReceipts(): void
    {
        $pending = [
            (new CourseReceipt())->setPurchaseDate(new \DateTime('2026-12-10'))->setTotalAmount(60),
            (new CourseReceipt())->setPurchaseDate(null)->setTotalAmount(24.10),
            (new CourseReceipt())->setPurchaseDate(new \DateTime('2026-11-24'))->setTotalAmount(10),
        ];
        $status = $this->status(['2026-11-25' => ['Épicerie' => 623]], 600, pending: $pending);
        self::assertNotNull($status);
        self::assertSame([CourseBudgetStatus::OVER, 'Objectif dépassé de 23 €'], [$status['state'], $status['message']]);
        self::assertSame(['count' => 2, 'cents' => 8410, 'unread' => 0], $status['pending']);
    }

    public function testAPastPeriodHasNeitherEstimateNorUndatedReceipts(): void
    {
        $status = $this->status(['2026-10-25' => ['Épicerie' => 90]], 100, pending: [(new CourseReceipt())->setTotalAmount(24.10)], key: '2026-11');
        self::assertNotNull($status);
        self::assertSame([false, null, 0, 1000], [$status['current'], $status['estimate'], $status['pending']['count'], $status['remaining']]);
        self::assertSame('2026-11-24', $status['period']['end']->format('Y-m-d'));
    }

    public function testNothingWithoutATarget(): void
    {
        self::assertNull($this->status(['2026-11-25' => ['Épicerie' => 90]], null));
    }

    /**
     * @param array<string, array<string, float|int>> $spending euros par famille, par debut de periode (un ticket chacune)
     * @param list<string>                            $excluded
     * @param array<string, int>                      $goals    euros
     * @param CourseReceipt[]                         $pending
     * @return array<string, mixed>|null
     */
    private function status(array $spending, ?int $target, array $excluded = [], array $goals = [], string $first = '2026-01-01', array $pending = [], ?string $key = null): ?array
    {
        $user = new User();
        $id = fn (string $name): string => $this->families[$name]->getPublicId();
        $budget = (new CourseBudget($user, '2026-01'))->change($target !== null ? $target * 100 : null, array_map($id, $excluded), array_combine(array_map($id, array_keys($goals)), array_map(static fn (int $euros): int => $euros * 100, $goals)));
        $budgets = $this->createMock(CourseBudgetRepository::class);
        $budgets->method('findInForce')->willReturn($budget);
        $receipts = $this->createMock(CourseReceiptRepository::class);
        $receipts->method('familyTotalsForUserPeriod')->willReturnCallback(static function (User $user, \DateTimeInterface $from) use ($spending, $id): array {
            $rows = $spending[$from->format('Y-m-d')] ?? [];

            return array_map(static fn (string $name): array => ['receipt' => 1, 'total' => (float) array_sum($rows), 'family' => $id($name), 'paid' => (float) $rows[$name]], array_keys($rows));
        });
        $receipts->method('firstConfirmedDate')->willReturn(new \DateTimeImmutable($first));
        $receipts->method('findPendingReviewForUser')->willReturn($pending);
        $categories = $this->createMock(CourseCategoryRepository::class);
        $categories->method('findBy')->willReturn(array_values($this->families));
        $rule = (new BankRecurringRule())->setStartDate(new \DateTime('2025-01-25'))->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setSalaryReference(true);
        (new \ReflectionProperty($rule, 'id'))->setValue($rule, 1);
        $rules = $this->createMock(BankRecurringRuleRepository::class);
        $rules->method('findActiveForUser')->willReturn([$rule]);

        return (new CourseBudgetStatus($budgets, $receipts, $categories, new BankPayPeriods($rules, $this->createMock(Connection::class)), $this->createMock(BankBudgetRepository::class)))
            ->status($user, $key, new \DateTimeImmutable('2026-12-15'));
    }
}
