<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Service\BankAccountManager;
use App\Service\BankDashboardSynchronizer;
use App\Service\BankEncryptionService;
use App\Service\BankForecastService;
use App\Service\BankSpendingBaseline;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Tresorerie a venir: moyenne corrigee des charges anticipees, part nounou, encadre et graphique. */
final class BankForecastScenarioTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $current;
    private BankAccount $savings;
    private BankCategory $hair;
    private BankCategory $car;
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
        $this->user = (new User())->setUsername('forecast')->setEmail('forecast@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->current = $this->account('Courant', BankAccount::TYPE_CURRENT);
        $this->savings = $this->account('Livret', BankAccount::TYPE_SAVINGS);
        $this->hair = (new BankCategory())->setUser($this->user)->setName('Coiffure')->setType(BankCategory::TYPE_EXPENSE);
        $this->car = (new BankCategory())->setUser($this->user)->setName('Voiture')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->hair);
        $this->entityManager->persist($this->car);
        $this->entityManager->flush();
    }

    public function testTheAverageLeavesOutWhatAnAnticipatedChargeAlreadyReserves(): void
    {
        [$m1, $m2, $m3] = $this->averageMonths();
        // Coiffure: 40 puis 10, rien le dernier mois. Voiture: 100 chaque mois. Nounou: 60 le deuxieme mois.
        $this->tx($m1->modify('+2 days'), -40, $this->hair);
        $this->tx($m2->modify('+2 days'), -10, $this->hair);
        foreach ([$m1, $m2, $m3] as $month) {
            $this->tx($month->modify('+5 days'), -100, $this->car);
        }
        $this->tx($m2->modify('+7 days'), -60, null, BankTransaction::SOURCE_KIDCARE);

        $before = $this->baseline();
        self::assertSame(136.67, $before['expense']);
        self::assertSame(0.0, $before['anticipated']);
        self::assertSame(20.0, $before['nanny']);

        // Mensuelle creee aujourd'hui: 30 retires le 1er mois, 10 le 2e (tout ce qui a ete depense), rien le 3e.
        $this->charge('Coiffeur', 30, $this->hair, $this->today);
        // Annuelle: seulement dans son mois, le 2e de la moyenne.
        $this->charge('Vignette', 78, $this->car, $this->today, (int) $m2->format('n'));
        // Commencee le 15 du 3e mois: seuls les deux premiers mois finissent avant son debut.
        $this->charge('Lavage', 20, $this->car, $m3->modify('+14 days'));
        // Sans categorie: rien a comparer, signalee. Sur un livret: hors des comptes de la moyenne.
        $this->charge('Cadeaux', 50, null, $this->today);
        $this->charge('Livret', 500, $this->car, $this->today, null, $this->savings);

        $after = $this->baseline();
        // 1er mois: 30 + 20; 2e mois: 10 + (78 + 20, sous les 100 depenses); 3e mois: rien. 158 sur 3 mois.
        self::assertSame(52.67, $after['anticipated']);
        self::assertSame(84.0, $after['expense']);
        self::assertEqualsCanonicalizing(['Coiffeur', 'Vignette', 'Lavage'], $after['anticipated_labels']);
        self::assertSame(['Cadeaux'], $after['uncategorized_labels']);
        self::assertSame(20.0, $after['nanny']);
    }

    public function testAMonthWithAnExpectedNannyPaymentGetsLessEverydaySpending(): void
    {
        $today = new \DateTimeImmutable('2027-01-15');
        $row = static fn (string $month, float $nanny, bool $partial = false): array => ['month' => new \DateTimeImmutable($month), 'partial' => $partial, 'low' => 1000.0, 'end_balance' => 1000.0, 'nanny' => $nanny];
        $projection = ['end' => 1000.0, 'months' => [$row('2027-01-01', 10.0, true), $row('2027-02-01', 29.74), $row('2027-03-01', 100.0), $row('2027-04-01', 0.0)]];
        $forecast = static::getContainer()->get(BankForecastService::class);

        $scenario = $forecast->withScenario($projection, 2882.52, 188.32, [], $today, 62.90);
        // Mois en cours: 16 jours sur 31; le retrait reste sous ce qui est attendu (10).
        self::assertSame(10.0, $scenario['months'][0]['nanny_cut']);
        self::assertSame(-1380.55, $scenario['months'][0]['extra']);
        self::assertSame(29.74, $scenario['months'][1]['nanny_cut']);
        self::assertSame(-2664.46, $scenario['months'][1]['extra']);
        self::assertSame(2882.52, $scenario['months'][1]['scenario_spending']);
        self::assertSame(188.32, $scenario['months'][1]['scenario_income']);
        // Au plus la part nounou de la moyenne.
        self::assertSame(62.9, $scenario['months'][2]['nanny_cut']);
        self::assertSame(-2631.3, $scenario['months'][2]['extra']);
        self::assertSame(0.0, $scenario['months'][3]['nanny_cut']);
        self::assertSame(-2694.2, $scenario['months'][3]['extra']);

        // Sans part nounou (montant saisi): aucun retrait.
        $typed = $forecast->withScenario($projection, 2882.52, 188.32, [], $today);
        self::assertSame(0.0, $typed['months'][1]['nanny_cut']);
        self::assertSame(-2694.2, $typed['months'][1]['extra']);
    }

    public function testThePageExplainsTheScenarioAndListsTheLoansThatStartOrEnd(): void
    {
        [, $m2] = $this->averageMonths();
        $this->tx($m2->modify('+7 days'), -60, null, BankTransaction::SOURCE_KIDCARE);
        $day = (int) $this->today->modify('+1 day')->format('j');
        $this->loan(['name' => 'Maison', 'loanStart' => BankAccountType::START_STARTED, 'loanInitialCapital' => 500, 'loanReferenceCapital' => 500, 'loanReferenceDate' => $this->today, 'loanMonthlyPayment' => 100, 'loanPaymentDay' => $day > 28 ? 1 : $day]);
        $this->loan(['name' => 'Voiture', 'loanStart' => BankAccountType::START_LATER, 'loanInitialCapital' => 8000, 'loanFirstPaymentDate' => $this->today->modify('first day of +2 months')->modify('+4 days'), 'loanMonthlyPayment' => 150]);
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/bank/forecast');
        self::assertResponseIsSuccessful();
        $box = $this->text($crawler->filter('section[aria-labelledby="forecast-why"]')->text());
        self::assertStringContainsString('premier mois complet de la projection', $box);
        self::assertStringContainsString('Variation du solde sur le mois, scénario', $box);
        self::assertStringContainsString('début de Voiture, soit 150,00 € de plus chaque mois.', $box);
        self::assertStringContainsString('fin de Maison, soit 100,00 € de moins chaque mois ensuite.', $box);
        self::assertStringContainsString("Simuler le report d'une mensualité libérée", $box);

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Prêts qui se terminent sur la période', $html, "Les prets qui se terminent sont presentes dans l'encadre, sans section a part.");
        $page = $this->text($crawler->filter('main')->text());
        self::assertLessThan(strpos($page, 'Dans 12 mois, engagements seuls'), strpos($page, 'Dans 12 mois, scénario'));
        self::assertStringContainsString('Sans courses, essence ni loisirs : trop optimiste pris seul.', $page);
        self::assertStringContainsString('En pointillé, vos engagements connus seuls', $page);

        $config = json_decode((string) $crawler->filter('[data-controller="bank-graph"]')->attr('data-bank-graph-config-value'), true);
        self::assertIsArray($config);
        self::assertStringStartsWith('Scénario', $config['datasets'][0]['label']);
        self::assertArrayNotHasKey('dashed', $config['datasets'][0]);
        self::assertTrue($config['datasets'][1]['dashed']);

        // La part nounou ne vaut que pour la moyenne: un montant saisi est pris tel quel.
        self::assertStringContainsString('Dont 20,00 € par mois de nounou', $page);
        $crawler = $this->client->request('GET', '/bank/forecast?spending=1000');
        $page = $this->text($crawler->filter('main')->text());
        self::assertStringContainsString('Montant saisi : la part nounou de la moyenne (20,00 € par mois)', $page);
        self::assertStringNotContainsString('Dont 20,00 € par mois de nounou', $page);
    }

    public function testALoanPaidFromAnotherAccountIsNotListed(): void
    {
        $this->loan(['name' => 'Moto', 'loanStart' => BankAccountType::START_LATER, 'loanInitialCapital' => 3000, 'loanFirstPaymentDate' => $this->today->modify('first day of +2 months')->modify('+4 days'), 'loanMonthlyPayment' => 90, 'loanDebitAccount' => $this->savings]);
        $projection = static::getContainer()->get(BankForecastService::class)->monthlyProjection($this->user, 12, [$this->current], $this->today);

        self::assertSame([], $projection['starts']);
        self::assertSame([], $projection['releases']);
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: \DateTimeImmutable} les trois mois complets de la moyenne */
    private function averageMonths(): array
    {
        $first = $this->today->modify('first day of this month');
        // Une operation plus ancienne: le suivi a commence avant les trois mois de la moyenne.
        $this->tx($first->modify('-4 months')->modify('+3 days'), -1, $this->car);

        return [$first->modify('-3 months'), $first->modify('-2 months'), $first->modify('-1 month')];
    }

    /** @return array<string, mixed> */
    private function baseline(): array
    {
        return static::getContainer()->get(BankSpendingBaseline::class)->monthly($this->user, [$this->current], 3, $this->today);
    }

    private function charge(string $label, float $amount, ?BankCategory $category, \DateTimeImmutable $start, ?int $month = null, ?BankAccount $account = null): BankAnticipatedCharge
    {
        $charge = (new BankAnticipatedCharge())->setUser($this->user)->setAccount($account ?? $this->current)->setCategory($category)
            ->setEncryptedLabel($this->encrypt($label))->setAmount($amount)
            ->setFrequency($month !== null ? BankAnticipatedCharge::FREQUENCY_YEARLY : BankAnticipatedCharge::FREQUENCY_MONTHLY)
            ->setMonth($month)->setStartDate(\DateTime::createFromImmutable($start));
        $this->entityManager->persist($charge);
        $this->entityManager->flush();

        return $charge;
    }

    /** @param array<string, mixed> $data */
    private function loan(array $data): BankAccount
    {
        $loan = new BankAccount();
        static::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, $data + [
            'type' => BankAccount::TYPE_LOAN,
            'loanDebitAccount' => $this->current,
            'loanCategory' => $this->car,
        ]);
        $this->entityManager->flush();
        static::getContainer()->get(BankDashboardSynchronizer::class)->synchronize($this->user);

        return $loan;
    }

    private function tx(\DateTimeImmutable $date, float $amount, ?BankCategory $category, ?string $source = null): void
    {
        $transaction = (new BankTransaction())->setUser($this->user)->setAccount($this->current)->setDate(\DateTime::createFromImmutable($date))
            ->setEncryptedLabel($this->encrypt('Operation'))->setSignedAmount($amount)->setStatus(BankTransaction::STATUS_REAL)->setCategory($category);
        if ($source !== null) {
            $transaction->setSource($source);
        }
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();
    }

    private function account(string $name, string $type): BankAccount
    {
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt($name))->setType($type)->setInitialBalance(1000)
            ->setInitialBalanceDate(new \DateTime('2025-01-01'));
        $this->entityManager->persist($account);

        return $account;
    }

    private function text(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', $text)));
    }

    private function encrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
