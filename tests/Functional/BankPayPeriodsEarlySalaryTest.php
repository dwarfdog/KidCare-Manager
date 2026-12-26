<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Repository\BankTransactionRepository;
use App\Service\BankAnticipatedChargeManager;
use App\Service\BankAnticipatedChargeReader;
use App\Service\BankEncryptionService;
use App\Service\BankIncomingService;
use App\Service\BankPayPeriods;
use App\Service\BankStatisticsService;
use App\Service\BankTransactionManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Salaire de decembre verse le 15 au lieu du 25: periodes de paie obtenues selon la facon de le signaler.
 *
 * Scenario en decembre 2025 (passe), pour pouvoir saisir et importer un salaire reel date du 15. Une entree d'un autre
 * montant se rapproche de l'occurrence du revenu recurrent (import et case de remplacement a la saisie), le montant
 * exact passant d'abord; les reservations deja creees ne sont pas recalees.
 */
final class BankPayPeriodsEarlySalaryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $current;
    private BankRecurringRule $salary;
    private BankCategory $hair;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('payperiods')->setEmail('payperiods@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->current = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Courant'))->setType(BankAccount::TYPE_CURRENT)
            ->setInitialBalance(1000)->setInitialBalanceDate(new \DateTime('2025-01-01'));
        $this->entityManager->persist($this->current);
        $this->hair = (new BankCategory())->setUser($this->user)->setName('Coiffure')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->hair);
        $this->salary = (new BankRecurringRule())->setUser($this->user)->setAccount($this->current)->setEncryptedLabel($this->encrypt('Salaire'))
            ->setSignedAmount(2000)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2025-01-25'))->setActive(true)->setSalaryReference(true);
        $this->entityManager->persist($this->salary);
        // Occurrences du 25: realisees jusqu'en novembre, prevues ensuite (situation au 05/12/2025).
        foreach (['2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03'] as $month) {
            $date = new \DateTime($month . '-25');
            $this->entityManager->persist((new BankTransaction())->setUser($this->user)->setAccount($this->current)->setDate($date)->setOccurrenceDate($date)
                ->setEncryptedLabel($this->encrypt('Salaire'))->setSignedAmount(2000)->setNature(BankTransaction::NATURE_INCOME)
                ->setStatus($month <= '2025-11' ? BankTransaction::STATUS_REAL : BankTransaction::STATUS_PLANNED)
                ->setSource(BankTransaction::SOURCE_RECURRING)->setRecurringRule($this->salary));
        }
        // Charge anticipee mensuelle (30 EUR) pour voir ses reservations.
        $this->entityManager->persist((new BankAnticipatedCharge())->setUser($this->user)->setAccount($this->current)->setCategory($this->hair)
            ->setEncryptedLabel($this->encrypt('Coiffeur'))->setAmount(30)->setFrequency(BankAnticipatedCharge::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2025-11-01')));
        $this->entityManager->flush();
        static::getContainer()->get(BankPayPeriods::class)->reset();
    }

    public function testNothingSignaled(): void
    {
        $out = $this->report('2025-12-05');
        self::assertPeriods($out, '25/11/2025 -> 24/12/2025', '25/12/2025 -> 24/01/2026');
        self::assertSame('25/11/2025 -> 24/12/2025', $out['dashboard_period']);
        self::assertSame(['2025-12-10' => '2025-12', '2025-12-16' => '2025-12', '2025-12-20' => '2025-12'], $out['expense_period']);
        self::assertSame(['2025-12 le 24/12/2025', '2026-01 le 24/01/2026', '2026-02 le 24/02/2026', '2026-03 le 24/03/2026'], $out['reservations']);
    }

    public function testThePlannedOccurrenceMovedToThe15th(): void
    {
        $december = $this->occurrence('2025-12');
        static::getContainer()->get(BankTransactionManager::class)->save($this->user, $december, [
            'account' => $this->current, 'type' => BankTransaction::TYPE_INCOME, 'date' => new \DateTime('2025-12-15'),
            'status' => BankTransaction::STATUS_PLANNED, 'amount' => 2000, 'label' => 'Salaire', 'category' => null,
        ]);
        $this->entityManager->flush();
        $out = $this->report('2025-12-05');
        // Ce qui est attendu: decembre du 25/11 au 14/12, janvier du 15/12 au 24/01.
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        self::assertSame('25/11/2025 -> 14/12/2025', $out['dashboard_period']);
        self::assertSame(['2025-12-10' => '2025-12', '2025-12-16' => '2026-01', '2025-12-20' => '2026-01'], $out['expense_period']);
        self::assertSame(['2025-12 le 14/12/2025', '2026-01 le 24/01/2026', '2026-02 le 24/02/2026', '2026-03 le 24/03/2026'], $out['reservations']);
    }

    public function testReservationsCreatedBeforeTheMove(): void
    {
        // Le 05/12, les reservations existent deja (decembre au 24/12); puis le salaire de decembre est deplace au 15.
        static::getContainer()->get(BankAnticipatedChargeManager::class)->synchronize($this->user, new \DateTimeImmutable('2025-12-05'));
        $this->entityManager->flush();
        $december = $this->occurrence('2025-12');
        static::getContainer()->get(BankTransactionManager::class)->save($this->user, $december, [
            'account' => $this->current, 'type' => BankTransaction::TYPE_INCOME, 'date' => new \DateTime('2025-12-15'),
            'status' => BankTransaction::STATUS_PLANNED, 'amount' => 2000, 'label' => 'Salaire', 'category' => null,
        ]);
        $this->entityManager->flush();
        $out = $this->report('2025-12-05');
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        // La reservation de decembre deja creee garde la date du 24/12, hors de sa periode.
        self::assertSame(['2025-12 le 24/12/2025', '2026-01 le 24/01/2026', '2026-02 le 24/02/2026', '2026-03 le 24/03/2026'], $out['reservations']);
    }

    public function testMovedThenRealizedThenImportedWithAnotherAmount(): void
    {
        // Deplacee au 15, l'occurrence passe en reelle le 15 (comme le fait la synchronisation), puis le releve arrive.
        $december = $this->occurrence('2025-12');
        static::getContainer()->get(BankTransactionManager::class)->save($this->user, $december, [
            'account' => $this->current, 'type' => BankTransaction::TYPE_INCOME, 'date' => new \DateTime('2025-12-15'),
            'status' => BankTransaction::STATUS_REAL, 'amount' => 2000, 'label' => 'Salaire', 'category' => null,
        ]);
        $this->entityManager->flush();
        $this->import(2012.34);
        $out = $this->report('2025-12-16');
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        // Deja reelle, pas encore confirmee par la banque, 0 jour d'ecart: rapprochee, la banque donne le montant.
        self::assertSame(['action' => 'match', 'candidate' => '2025-12-15'], $out['import_plan']);
        self::assertSame(['created' => 0, 'matched' => 1], $out['import_result']);
        self::assertSame(['15/12/2025 real 2012.34 (occurrence du 25/12)'], array_values(array_filter($out['salaries'], static fn (string $s): bool => str_starts_with($s, '15/12/2025'))));
    }

    public function testImportedOnThe15thWithTheSameAmount(): void
    {
        $this->import(2000.0);
        $out = $this->report('2025-12-16');
        // Meme montant, 10 jours d'ecart: rapprochee de l'occurrence du 25/12, qui prend la date de la banque.
        self::assertSame(['action' => 'match', 'candidate' => '2025-12-25'], $out['import_plan']);
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        self::assertSame('15/12/2025 -> 24/01/2026', $out['dashboard_period']);
        self::assertContains('15/12/2025 real 2000.00 (occurrence du 25/12)', $out['salaries']);
    }

    public function testImportedOnThe15thWithAnotherAmount(): void
    {
        $this->import(2012.34);
        $out = $this->report('2025-12-16');
        // Montant different: rapprochee de l'occurrence prevue du 25/12 (10 jours), qui prend le montant et la date de
        // la banque.
        self::assertSame(['action' => 'match', 'candidate' => '2025-12-25'], $out['import_plan']);
        self::assertSame(['created' => 0, 'matched' => 1], $out['import_result']);
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        self::assertSame('15/12/2025 -> 24/01/2026', $out['dashboard_period']);
        self::assertSame(['25/11/2025 real 2000.00 (occurrence du 25/11)', '15/12/2025 real 2012.34 (occurrence du 25/12)', '25/01/2026 planned 2000.00 (occurrence du 25/01)'], $out['salaries']);
    }

    public function testTheExactAmountKeepsPriorityOverAnotherAmount(): void
    {
        // Deux lignes: un autre montant le 15/12 (en premier dans le fichier), le montant exact le 25/12.
        $plan = static::getContainer()->get(BankIncomingService::class)->plan($this->user, $this->current, [
            new BankIncomingLine(new \DateTimeImmutable('2025-12-15'), 2012.34, 'VIR PRIME'),
            new BankIncomingLine(new \DateTimeImmutable('2025-12-25'), 2000.0, 'VIR SALAIRE DECEMBRE'),
        ]);
        self::assertSame('create', $plan[0]['action'], 'L\'occurrence revient au montant exact, l\'autre ligne est creee.');
        self::assertSame('match', $plan[1]['action']);
        self::assertSame('2025-12-25', $plan[1]['candidate']?->getOccurrenceDate()?->format('Y-m-d'));
    }

    public function testAnExpenseNeverReplacesAnIncomeOccurrence(): void
    {
        $plan = static::getContainer()->get(BankIncomingService::class)->plan($this->user, $this->current, [
            new BankIncomingLine(new \DateTimeImmutable('2025-12-20'), -2000.0, 'PRLV'),
        ]);
        self::assertSame(['create', null], [$plan[0]['action'], $plan[0]['candidate']]);
    }

    public function testTypedOnThe15thWithoutTheBox(): void
    {
        static::getContainer()->get(BankTransactionManager::class)->save($this->user, new BankTransaction(), [
            'account' => $this->current, 'type' => BankTransaction::TYPE_INCOME, 'date' => new \DateTime('2025-12-15'),
            'status' => BankTransaction::STATUS_REAL, 'amount' => 2000, 'label' => 'Salaire', 'category' => null,
        ]);
        $this->entityManager->flush();
        $out = $this->report('2025-12-16');
        // Case de remplacement decochee, l'operation est separee; les periodes ne bougent pas.
        self::assertPeriods($out, '25/11/2025 -> 24/12/2025', '25/12/2025 -> 24/01/2026');
        self::assertContains('15/12/2025 real 2000.00 (sans lien avec la regle)', $out['salaries']);
        self::assertContains('25/12/2025 planned 2000.00 (occurrence du 25/12)', $out['salaries']);
    }

    public function testTypedOnThe15thReplacingTheOccurrence(): void
    {
        $manager = static::getContainer()->get(BankTransactionManager::class);
        $manager->replaceOccurrence($this->user, $this->occurrence('2025-12'), $this->current, new \DateTime('2025-12-15'), 2012.34, BankTransaction::STATUS_REAL);
        $this->entityManager->flush();
        $out = $this->report('2025-12-16');
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        self::assertSame(['25/11/2025 real 2000.00 (occurrence du 25/11)', '15/12/2025 real 2012.34 (occurrence du 25/12)', '25/01/2026 planned 2000.00 (occurrence du 25/01)'], $out['salaries']);
        $december = $this->occurrence('2025-12');
        self::assertSame('Salaire', static::getContainer()->get(BankEncryptionService::class)->decrypt($december->getEncryptedLabel()), 'Le libelle de l\'occurrence est garde.');
        self::assertTrue($december->isMoved());
    }

    public function testTypedAsPlannedMovesTheOccurrence(): void
    {
        $manager = static::getContainer()->get(BankTransactionManager::class);
        $manager->replaceOccurrence($this->user, $this->occurrence('2025-12'), $this->current, new \DateTime('2025-12-15'), 2000.0, BankTransaction::STATUS_PLANNED);
        $this->entityManager->flush();
        $out = $this->report('2025-12-05');
        self::assertPeriods($out, '25/11/2025 -> 14/12/2025', '15/12/2025 -> 24/01/2026');
        self::assertContains('15/12/2025 planned 2000.00 (occurrence du 25/12)', $out['salaries']);
    }

    public function testTheReplacementRefusesWhatDoesNotFit(): void
    {
        $manager = static::getContainer()->get(BankTransactionManager::class);
        $cases = [
            'plus de 10 jours' => [$this->occurrence('2025-12'), new \DateTime('2025-12-14'), BankTransaction::STATUS_REAL],
            'entree prevue sur une occurrence reelle' => [$this->occurrence('2025-11'), new \DateTime('2025-11-24'), BankTransaction::STATUS_PLANNED],
            'reelle a plus de 4 jours' => [$this->occurrence('2025-11'), new \DateTime('2025-11-30'), BankTransaction::STATUS_REAL],
        ];
        foreach ($cases as $name => [$occurrence, $date, $status]) {
            try {
                $manager->replaceOccurrence($this->user, $occurrence, $this->current, $date, 2012.34, $status);
                self::fail($name . ': le remplacement aurait du etre refuse.');
            } catch (\InvalidArgumentException) {
                self::assertSame(2000.0, $occurrence->getAmount(), $name);
            }
        }
        // Une occurrence deja confirmee par la banque (importee) n'est plus remplacable.
        $november = $this->occurrence('2025-11')->setImportHash('deja-importee');
        $this->expectException(\InvalidArgumentException::class);
        $manager->replaceOccurrence($this->user, $november, $this->current, new \DateTime('2025-11-25'), 2012.34, BankTransaction::STATUS_REAL);
    }

    private function import(float $amount): void
    {
        $service = static::getContainer()->get(BankIncomingService::class);
        $line = new BankIncomingLine(new \DateTimeImmutable('2025-12-15'), $amount, 'VIR SALAIRE DECEMBRE');
        $plan = $service->plan($this->user, $this->current, [$line]);
        $this->extra['import_plan'] = ['action' => $plan[0]['action'], 'candidate' => $plan[0]['candidate']?->getDate()->format('Y-m-d')];
        $result = $service->apply($this->user, $this->current, [$line], [], 'releve.csv');
        $this->extra['import_result'] = ['created' => $result['created'], 'matched' => $result['matched']];
        $this->entityManager->flush();
    }

    /** @var array<string, mixed> */
    private array $extra = [];

    /** @return array<string, mixed> periodes, accueil, depenses a l'import, reservations et salaires obtenus */
    private function report(string $today): array
    {
        $periods = static::getContainer()->get(BankPayPeriods::class);
        $periods->reset();
        $day = new \DateTimeImmutable($today);
        $statistics = static::getContainer()->get(BankStatisticsService::class);
        $out = ['today' => $today];
        foreach (['2025-11', '2025-12', '2026-01', '2026-02'] as $key) {
            $period = $periods->forKey($this->user, $key);
            $out['periods'][$key] = $period['start']->format('d/m/Y') . ' -> ' . $period['end']->format('d/m/Y');
        }
        $out['next_salary'] = $statistics->nextSalaryDate($this->user, $day)?->format('d/m/Y');
        $out['previous_salary'] = $statistics->previousSalaryDate($this->user, $day)?->format('d/m/Y');
        $out['dashboard_period'] = ($statistics->previousSalaryDate($this->user, $day)?->format('d/m/Y') ?? '?') . ' -> ' . ($statistics->nextSalaryDate($this->user, $day)?->modify('-1 day')->format('d/m/Y') ?? '?');
        $reader = static::getContainer()->get(BankAnticipatedChargeReader::class);
        foreach (['2025-12-10', '2025-12-16', '2025-12-20'] as $date) {
            $out['expense_period'][$date] = $reader->periodOf($this->user, new \DateTimeImmutable($date))['key'];
        }
        static::getContainer()->get(BankAnticipatedChargeManager::class)->synchronize($this->user, $day);
        $this->entityManager->flush();
        foreach (static::getContainer()->get(BankTransactionRepository::class)->findAnticipatedReservations($this->user) as $reservation) {
            $out['reservations'][] = $reservation->getAnticipatedPeriod() . ' le ' . $reservation->getDate()->format('d/m/Y');
        }
        sort($out['reservations']);
        $salaries = $this->entityManager->getRepository(BankTransaction::class)->findBy(['user' => $this->user, 'account' => $this->current], ['date' => 'ASC']);
        foreach ($salaries as $transaction) {
            if ($transaction->getAmount() > 0 && $transaction->getDate()->format('Y-m') >= '2025-11' && $transaction->getDate()->format('Y-m') <= '2026-01') {
                $out['salaries'][] = $transaction->getDate()->format('d/m/Y') . ' ' . $transaction->getStatus() . ' ' . number_format($transaction->getAmount(), 2, '.', '')
                    . ($transaction->getRecurringRule() !== null ? ' (occurrence du ' . $transaction->getOccurrenceDate()?->format('d/m') . ')' : ' (sans lien avec la regle)');
            }
        }
        $out['analyse_starts'] = array_values(array_filter(static::getContainer()->get(BankTransactionRepository::class)->salaryPeriodStarts($this->user), static fn (string $d): bool => $d >= '2025-11-01'));
        return $out + $this->extra;
    }

    /** @param array<string, mixed> $out */
    private static function assertPeriods(array $out, string $december, string $january): void
    {
        self::assertSame([
            '2025-11' => '25/10/2025 -> 24/11/2025',
            '2025-12' => $december,
            '2026-01' => $january,
            '2026-02' => '25/01/2026 -> 24/02/2026',
        ], $out['periods']);
    }

    private function occurrence(string $month): BankTransaction
    {
        $transaction = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['recurringRule' => $this->salary, 'occurrenceDate' => new \DateTime($month . '-25')]);
        self::assertInstanceOf(BankTransaction::class, $transaction);

        return $transaction;
    }

    private function encrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
