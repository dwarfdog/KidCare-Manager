<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Service\BankAccountManager;
use App\Service\BankBudgetEvolution;
use App\Service\BankDebtCapacityService;
use App\Service\BankEncryptionService;
use App\Service\BankLoanCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Fenetre « Évolution : revenus, charges et prêts » de l'accueil Banque: regles de calcul.
 */
final class BankBudgetEvolutionTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $current;
    private BankAccount $other;
    private BankAccount $savings;
    private BankCategory $category;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->today = new \DateTimeImmutable('today');
        $this->user = (new User())->setUsername('budgetevo')->setEmail('budgetevo@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->current = $this->account('Courant', BankAccount::TYPE_CURRENT);
        $this->other = $this->account('Joint', BankAccount::TYPE_CURRENT);
        $this->savings = $this->account('Livret', BankAccount::TYPE_SAVINGS);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Logement')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->category);
        $this->entityManager->flush();
    }

    public function testMonthsFollowTheChosenRules(): void
    {
        $next = $this->today->modify('first day of next month');
        $previous = $this->today->modify('first day of previous month');
        $inTwo = $this->today->modify('first day of +2 months');

        // Recurrences (a partir du mois prochain): revenu, loyer jusqu'au mois +3, assurance annuelle, epargne.
        $rent = $this->rule(-500, $next, $next->modify('+2 months'));
        $this->rule(2000, $next);
        $this->rule(-600, $next, null, BankRecurringRule::FREQUENCY_YEARLY);
        $this->rule(-100, $next, null, BankRecurringRule::FREQUENCY_MONTHLY, $this->savings);
        $this->rule(-50, $next, null, BankRecurringRule::FREQUENCY_MONTHLY, $this->other);
        $this->rule(10, $next, null, BankRecurringRule::FREQUENCY_MONTHLY, null, $this->savings);
        $loan = $this->loan();

        // Mois dernier, reel.
        $day = $previous->modify('+9 days');
        $this->tx($day, 2000, BankTransaction::TYPE_INCOME);
        $this->tx($day, 30, BankTransaction::TYPE_INCOME)->setNature(BankTransaction::NATURE_REFUND);
        $this->tx($day, -500)->setRecurringRule($rent);
        $this->tx($day, -300);
        $this->tx($day, -100)->setLoanAccount($loan);
        $this->transfer($day, $this->current, $this->savings, 150);
        $this->transfer($day, $this->savings, $this->current, 200);
        $this->transfer($day, $this->current, $this->other, 70);

        // Mois en cours: un revenu et une depense ponctuels encore prevus; une depense courante reelle.
        $monthEnd = $this->today->modify('last day of this month');
        $this->tx($monthEnd, 500, BankTransaction::TYPE_INCOME, BankTransaction::STATUS_PLANNED);
        $this->tx($monthEnd, -40, BankTransaction::TYPE_EXPENSE, BankTransaction::STATUS_PLANNED);
        $this->tx($this->today, -60);

        // Dans deux mois: ponctuels prevus (depense, virement vers l'epargne, revenu) et une occurrence prevue
        // d'une recurrence (lissee: elle ne compte pas une seconde fois).
        $day2 = $inTwo->modify('+9 days');
        $this->tx($day2, -80, BankTransaction::TYPE_EXPENSE, BankTransaction::STATUS_PLANNED);
        $this->transfer($day2, $this->current, $this->savings, 25, BankTransaction::STATUS_PLANNED);
        $this->tx($day2, 300, BankTransaction::TYPE_INCOME, BankTransaction::STATUS_PLANNED);
        $this->tx($day2, -500, BankTransaction::TYPE_EXPENSE, BankTransaction::STATUS_PLANNED)->setRecurringRule($rent);
        $this->entityManager->flush();

        $data = $this->build();
        $at = fn (\DateTimeImmutable $month): int => (int) array_search($month->format('Y-m'), $data['months'], true);
        $total = $data['total'];
        $row = static fn (int $index): array => [$total['income'][$index], $total['loans'][$index], $total['charges'][$index], $total['living'][$index], $total['ratio'][$index]];

        self::assertSame($previous->format('Y-m'), $data['months'][0], 'La periode commence au premier mois avec une operation reelle.');
        self::assertSame($at($this->today), $data['today_index']);
        // Mois dernier: revenu 2000 (remboursement exclu); charges 500 (recurrence) + 150 (epargne); courses, retrait
        // d'epargne et virement interne exclus; pret 100.
        self::assertSame([2000.0, 100.0, 650.0, 1250.0, 5.0], $row($at($previous)));
        // Mois en cours: revenu prevu 500, depense ponctuelle prevue 40; la depense courante reelle ne compte pas.
        self::assertSame([500.0, 0.0, 40.0, 460.0, 0.0], $row($at($this->today)));
        // Dans deux mois: revenu 2000 (le revenu ponctuel prevu ne compte pas); charges 500 + 50 + 100 lisses + 80 +
        // 25.
        self::assertSame([2000.0, 100.0, 755.0, 1145.0, 5.0], $row($at($inTwo)));
        // Le loyer s'arrete apres sa date de fin.
        self::assertSame(150.0, $total['charges'][$at($this->today->modify('first day of +4 months'))]);
        self::assertGreaterThanOrEqual(59, count($data['months']) - 1 - $data['today_index'], 'Cinq ans au moins sont affiches.');
        self::assertNotNull($data['end_index']);
        self::assertSame(35.0, $data['limit']);
        self::assertNotEmpty($data['ends']);
    }

    public function testAMonthStartedHalfwayIsLeftOut(): void
    {
        $previous = $this->today->modify('first day of previous month');
        foreach ([$this->current, $this->other] as $account) {
            $account->setInitialBalanceDate(\DateTime::createFromImmutable($previous->modify('+9 days')));
        }
        $this->tx($previous->modify('+11 days'), 2000, BankTransaction::TYPE_INCOME);
        $this->tx($previous->modify('+11 days'), -500)->setRecurringRule($this->rule(-500, $previous->modify('+11 days')));
        $this->entityManager->flush();

        $data = $this->build();

        self::assertSame($this->today->format('Y-m'), $data['months'][0], 'Historique commence le 10: mois incomplet, non affiche.');
        self::assertSame($previous->format('Y-m'), $data['partial_month']);
        self::assertSame($previous->modify('+9 days')->format('Y-m-d'), $data['history_start']);
    }

    public function testIndicatorsCountTheSameRulesAsTheChart(): void
    {
        $next = $this->today->modify('first day of next month');
        $this->rule(2000, $next);
        $this->rule(-500, $this->today->modify('-3 months'), $this->today->modify('-1 day'));
        $this->rule(-100, $next, null, BankRecurringRule::FREQUENCY_MONTHLY, $this->savings);
        $this->rule(-50, $next, null, BankRecurringRule::FREQUENCY_MONTHLY, $this->other);
        $this->rule(10, $next, null, BankRecurringRule::FREQUENCY_MONTHLY, null, $this->savings);
        $this->rule(-600, $next, null, BankRecurringRule::FREQUENCY_YEARLY);
        $this->entityManager->flush();

        $overview = static::getContainer()->get(BankLoanCalculator::class)->overview($this->user);
        $indicators = static::getContainer()->get(BankDebtCapacityService::class)->indicators($this->user, $overview);
        // Revenu qui commence le mois prochain: compte. Recurrence terminee hier, virement entre comptes courants,
        // recurrence d'un livret: ne comptent pas. Virement vers l'epargne 100 + annuelle 600 / 12.
        self::assertSame(2000.0, $indicators['income']);
        self::assertSame(150.0, $indicators['fixed_charges']);
        self::assertSame(1850.0, $indicators['living_after_fixed']);

        $data = $this->build();
        $at = (int) array_search($next->format('Y-m'), $data['months'], true);
        self::assertSame([2000.0, 150.0, 1850.0], [$data['total']['income'][$at], $data['total']['charges'][$at], $data['total']['living'][$at]], 'Le graphique compte les memes recurrences.');
    }

    public function testTheLoansWindowShowsTheSameLivingAndRatioAsTheHome(): void
    {
        $next = $this->today->modify('first day of next month');
        $this->rule(2000, $next);
        $this->rule(-300, $next);
        $this->loan();
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/bank/evolution');
        $home = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->client->request('GET', '/bank/loans/evolution');
        self::assertResponseIsSuccessful();
        $loans = json_decode((string) $this->client->getResponse()->getContent(), true);

        $inHome = array_search($next->format('Y-m'), $home['months'], true);
        $inLoans = array_search($next->format('Y-m'), $loans['months'], true);
        self::assertSame($home['total']['living'][$inHome], $loans['total']['living'][$inLoans]);
        self::assertSame($home['total']['ratio'][$inHome], $loans['total']['ratio'][$inLoans]);
        self::assertSame(1600.0, (float) $loans['total']['living'][$inLoans], 'Revenus 2000 - charges 300 - pret 100.');
        self::assertSame(5.0, (float) $loans['total']['ratio'][$inLoans]);
    }

    public function testTheHomePageOpensTheWindowAndTheDataLoads(): void
    {
        $this->rule(1500, $this->today->modify('first day of next month'));
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/bank');
        self::assertResponseIsSuccessful();
        $window = $crawler->filter('[data-bank-loan-evolution-scope-value="budget"]');
        self::assertCount(1, $window);
        self::assertSame('/bank/evolution', $window->attr('data-bank-loan-evolution-url-value'));
        self::assertStringContainsString('Évolution : revenus, charges et prêts', $window->text());

        $this->client->request('GET', '/bank/evolution');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertNull($data['end_index'], 'Sans pret, « Jusqu\'a la fin » n\'a pas de fin.');
        self::assertSame(1500.0, (float) $data['total']['income'][$data['today_index'] + 1]);
        self::assertNull($data['total']['ratio'][$data['today_index']], 'Aucun revenu ce mois-ci: taux non calculable.');
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $overview = static::getContainer()->get(BankLoanCalculator::class)->overview($this->user);
        $indicators = static::getContainer()->get(BankDebtCapacityService::class)->indicators($this->user, $overview);

        return static::getContainer()->get(BankBudgetEvolution::class)->build($this->user, $overview, $indicators, $this->today);
    }

    private function account(string $name, string $type): BankAccount
    {
        // Historique complet depuis le 1er du mois dernier.
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt($name))->setType($type)->setInitialBalance(0)
            ->setInitialBalanceDate(\DateTime::createFromImmutable($this->today->modify('first day of previous month')));
        $this->entityManager->persist($account);

        return $account;
    }

    private function loan(): BankAccount
    {
        $loan = new BankAccount();
        $day = (int) $this->today->modify('+1 day')->format('j');
        static::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, [
            'type' => BankAccount::TYPE_LOAN, 'name' => 'Maison', 'loanStart' => BankAccountType::START_STARTED,
            'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000, 'loanReferenceDate' => $this->today,
            'loanMonthlyPayment' => 100, 'loanPaymentDay' => $day > 28 ? 1 : $day,
            'loanDebitAccount' => $this->current, 'loanCategory' => $this->category,
        ]);
        $this->entityManager->flush();

        return $loan;
    }

    private function rule(float $amount, \DateTimeImmutable $start, ?\DateTimeImmutable $end = null, string $frequency = BankRecurringRule::FREQUENCY_MONTHLY, ?BankAccount $transfer = null, ?BankAccount $account = null): BankRecurringRule
    {
        $rule = (new BankRecurringRule())->setUser($this->user)->setAccount($account ?? $this->current)->setCategory($amount < 0 ? $this->category : null)
            ->setEncryptedLabel($this->encrypt('Recurrence ' . $amount))->setSignedAmount($amount)->setFrequency($frequency)
            ->setStartDate(\DateTime::createFromImmutable($start))->setEndDate($end !== null ? \DateTime::createFromImmutable($end) : null)
            ->setActive(true)->setTransferAccount($transfer);
        $this->entityManager->persist($rule);

        return $rule;
    }

    private function tx(\DateTimeImmutable $date, float $amount, string $type = BankTransaction::TYPE_EXPENSE, string $status = BankTransaction::STATUS_REAL, ?BankAccount $account = null): BankTransaction
    {
        $transaction = (new BankTransaction())->setUser($this->user)->setAccount($account ?? $this->current)->setDate(\DateTime::createFromImmutable($date))
            ->setEncryptedLabel($this->encrypt('Operation'))->setAmount($amount)->setType($type)->setStatus($status);
        $this->entityManager->persist($transaction);

        return $transaction;
    }

    private function transfer(\DateTimeImmutable $date, BankAccount $from, BankAccount $to, float $amount, string $status = BankTransaction::STATUS_REAL): void
    {
        $out = $this->tx($date, -$amount, BankTransaction::TYPE_TRANSFER_OUT, $status, $from);
        $in = $this->tx($date, $amount, BankTransaction::TYPE_TRANSFER_IN, $status, $to);
        $out->setMirrorTransaction($in);
        $in->setMirrorTransaction($out);
    }

    private function encrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
