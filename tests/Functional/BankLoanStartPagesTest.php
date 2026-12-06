<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Repository\BankTransactionRepository;
use App\Service\BankAccountManager;
use App\Service\BankBudgetEvolution;
use App\Service\BankDebtCapacityService;
use App\Service\BankLoanCalculator;
use App\Service\BankLoanPostponer;
use App\Service\BankDashboardSynchronizer;
use App\Service\BankEncryptionService;
use App\Service\BankForecastService;
use App\Service\BankLoanManager;
use App\Service\BankTransactionManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Pages de la Banque avec un pret qui commence plus tard, un pret en differe et un report en fin de pret. */
final class BankLoanStartPagesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $account;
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
        $this->user = (new User())->setUsername('loanpages')->setEmail('loanpages@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Compte courant'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(1000);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Credits')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->account);
        $this->entityManager->persist($this->category);
        $this->entityManager->flush();
    }

    public function testLoanPagesShowStartsDeferralsAndPostponements(): void
    {
        $day = (int) $this->today->modify('+1 day')->format('j');
        $started = $this->save(['name' => 'Maison', 'loanStart' => BankAccountType::START_STARTED, 'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000, 'loanReferenceDate' => $this->today, 'loanMonthlyPayment' => 100, 'loanPaymentDay' => $day > 28 ? 1 : $day]);
        $later = $this->save(['name' => 'Voiture', 'loanStart' => BankAccountType::START_LATER, 'loanInitialCapital' => 8000, 'loanFirstPaymentDate' => $this->today->modify('first day of +2 months')->modify('+4 days'), 'loanMonthlyPayment' => 150]);
        $deferral = $this->save(['name' => 'Travaux', 'loanStart' => BankAccountType::START_DEFERRAL, 'loanInitialCapital' => 10000, 'loanFundsDate' => $this->today->modify('-50 days'), 'loanDeferralMonths' => 4, 'loanPaymentDay' => 1, 'loanAnnualRate' => 3.6, 'loanMonthlyPayment' => 200, 'loanDeferralInterestPaid' => true, 'loanDeferralInsurancePaid' => false, 'loanDeferralInsuranceToCapital' => 'none', 'loanDeferralPayment' => 30]);
        $this->client->loginUser($this->user);

        $pages = ['/bank', '/bank/accounts', '/bank/loans', '/bank/loans/evolution', '/bank/loans/capacity', '/bank/forecast', '/bank/calendar', '/archives', '/bank/loans/terms'];
        foreach ([$started, $later, $deferral] as $loan) {
            $pages[] = '/bank/loans/' . $loan->getPublicId();
            $pages[] = '/bank/loans/' . $loan->getPublicId() . '/evolution';
            $pages[] = '/bank/accounts/' . $loan->getPublicId() . '/edit';
        }
        foreach ($pages as $page) {
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
        }

        $this->client->request('GET', '/bank/loans');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Commence le', $html);
        self::assertStringContainsString('En différé jusqu', $html);

        $this->client->request('GET', '/bank/loans/' . $deferral->getPublicId());
        self::assertSelectorTextContains('main', 'En différé jusqu');

        // Report depuis l'echeancier, puis annulation.
        $crawler = $this->client->request('GET', '/bank/loans/' . $started->getPublicId());
        self::assertStringNotContainsString('Reportée en fin de prêt', (string) $this->client->getResponse()->getContent());
        $this->client->submit($crawler->filter('form[action$="/postpone"]')->first()->form());
        self::assertResponseRedirects('/bank/loans/' . $started->getPublicId());
        $crawler = $this->client->followRedirect();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Reportée en fin de prêt', $html);
        self::assertStringContainsString('est report', $html, 'Message de confirmation (encode dans les donnees des notifications).');
        $this->client->submit($crawler->filter('form[action$="/undo"]')->first()->form());
        $this->client->followRedirect();
        self::assertStringNotContainsString('Reportée en fin de prêt', (string) $this->client->getResponse()->getContent());

        // Report depuis la page de l'operation: l'echeance n'apparait pas dans les Archives.
        $installment = $this->planned($started)[0];
        $crawler = $this->client->request('GET', '/bank/transactions/' . $installment->getPublicId() . '/edit');
        self::assertStringContainsString('Reporter en fin de prêt', (string) $this->client->getResponse()->getContent());
        $this->client->submit($crawler->filter('form[action$="/postpone"]')->first()->form());
        self::assertResponseRedirects('/bank/loans/' . $started->getPublicId());
        $label = static::getContainer()->get(BankTransactionManager::class)->label($installment);
        self::assertNotSame('', $label);
        $this->client->request('GET', '/archives');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($label, (string) $this->client->getResponse()->getContent(), "Une echeance reportee n'est pas une operation archivee.");
        self::assertTrue($this->entityManager->getRepository(BankTransaction::class)->find($installment->getId())?->isArchived());

        // Un prelevement de differe ne se reporte pas.
        $manager = static::getContainer()->get(BankTransactionManager::class);
        $debits = array_values(array_filter($this->planned($deferral), static fn (BankTransaction $t): bool => str_contains($manager->label($t), '(différé)')));
        self::assertNotEmpty($debits);
        $this->client->request('GET', '/bank/transactions/' . $debits[0]->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Reporter en fin de prêt', (string) $this->client->getResponse()->getContent());
    }

    public function testTermsKeepTheRateOfADeferralWhoseInterestGoesToCapital(): void
    {
        $deferral = $this->save(['name' => 'Travaux', 'loanStart' => BankAccountType::START_DEFERRAL, 'loanInitialCapital' => 10000, 'loanFundsDate' => $this->today->modify('-20 days'), 'loanDeferralMonths' => 6, 'loanPaymentDay' => 1, 'loanAnnualRate' => 3.6, 'loanMonthlyPayment' => 200, 'loanDeferralInterestPaid' => false, 'loanDeferralInsurancePaid' => false, 'loanDeferralInsuranceToCapital' => 'none']);

        try {
            static::getContainer()->get(BankLoanManager::class)->updateTerms($this->user, [$deferral], [$deferral->getPublicId() => ['rate' => '', 'insurance' => '', 'end_date' => '']]);
            self::fail('Le taux d\'un différé aux intérêts capitalisés ne doit pas pouvoir être vidé.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('le taux annuel ne peut pas être vidé', $exception->getMessage());
        }
        self::assertSame(3.6, (float) $deferral->getLoanAnnualRate());

        // 0 % reste possible: un prêt sans intérêts.
        self::assertSame(1, static::getContainer()->get(BankLoanManager::class)->updateTerms($this->user, [$deferral], [$deferral->getPublicId() => ['rate' => '0', 'insurance' => '', 'end_date' => '']]));
    }

    public function testTheForecastSkipsDeferralMonthsWithoutPaymentAndNamesTheOthers(): void
    {
        // Différés de 12 mois: au-delà des trois mois enregistrés, l'échéancier est projeté par la trésorerie à venir.
        $this->save(['name' => 'Travaux', 'loanStart' => BankAccountType::START_DEFERRAL, 'loanInitialCapital' => 10000, 'loanFundsDate' => $this->today->modify('-20 days'), 'loanDeferralMonths' => 12, 'loanPaymentDay' => 1, 'loanAnnualRate' => 3.6, 'loanMonthlyPayment' => 200, 'loanDeferralInterestPaid' => false, 'loanDeferralInsurancePaid' => false, 'loanDeferralInsuranceToCapital' => 'none']);
        $this->save(['name' => 'Atelier', 'loanStart' => BankAccountType::START_DEFERRAL, 'loanInitialCapital' => 6000, 'loanFundsDate' => $this->today->modify('-20 days'), 'loanDeferralMonths' => 12, 'loanPaymentDay' => 1, 'loanAnnualRate' => 3.6, 'loanMonthlyPayment' => 150, 'loanDeferralInterestPaid' => true, 'loanDeferralInsurancePaid' => false, 'loanDeferralInsuranceToCapital' => 'none', 'loanDeferralPayment' => 18]);

        $events = static::getContainer()->get(BankForecastService::class)->events($this->user, $this->today, $this->today->modify('+10 months'));
        $projected = array_values(array_filter($events, static fn (array $event): bool => $event['projected'] && $event['loan'] !== null));
        $labels = array_unique(array_map(static fn (array $event): string => $event['label'], $projected));
        self::assertContains('Échéance prêt Atelier (différé)', $labels, 'Prélèvement de différé: nommé comme tel.');
        self::assertSame([], array_values(array_filter($projected, static fn (array $event): bool => abs((float) $event['amount']) <= 0.005)), 'Différé total: rien n\'est prélevé, aucune ligne à 0 €.');
        self::assertNotContains('Échéance prêt Travaux (différé)', $labels);
    }

    public function testAnInstallmentAlreadyInTheStatementIsNeitherPostponedNorOffered(): void
    {
        $paid = $this->today->modify('first day of last month')->modify('+14 days');
        $loan = $this->save(['name' => 'Maison', 'loanStart' => BankAccountType::START_STARTED, 'loanInitialCapital' => 5000, 'loanReferenceCapital' => 4800,
            'loanReferenceDate' => $this->today->modify('last day of last month'), 'loanMonthlyPayment' => 100, 'loanPaymentDay' => 15]);
        $installment = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setLoanAccount($loan)->setCategory($this->category)
            ->setDate(\DateTime::createFromImmutable($paid))->setOccurrenceDate(\DateTime::createFromImmutable($paid))
            ->setEncryptedLabel((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Échéance Maison'))
            ->setSignedAmount(-100)->setStatus(BankTransaction::STATUS_REAL);
        $this->entityManager->persist($installment);
        $this->entityManager->flush();

        try {
            static::getContainer()->get(BankLoanPostponer::class)->postpone($this->user, $loan, $paid->format('Y-m'));
            self::fail('Une echeance comprise dans le capital constate ne se reporte pas.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('déjà comprise dans le capital constaté le ' . $this->today->modify('last day of last month')->format('d/m/Y'), $exception->getMessage());
        }

        $this->client->loginUser($this->user);
        $this->client->request('GET', '/bank/loans/' . $loan->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->client->getCrawler()->filter('form[action$="/postpone"] input[name="month"][value="' . $paid->format('Y-m') . '"]')->count(), 'Pas de bouton « Reporter » avant le constat.');
    }

    public function testATotalDeferralCountsTheFullMonthlyOnlyFromTheFirstCapitalMonth(): void
    {
        // Fonds le 10 d'il y a deux mois, deux mois de differe total, prelevements le 1er: le dernier prelevement du differe
        // est le 1er de ce mois, la premiere echeance de capital le 1er du mois prochain.
        $loan = $this->save(['name' => 'Travaux', 'loanStart' => BankAccountType::START_DEFERRAL, 'loanInitialCapital' => 10000,
            'loanFundsDate' => $this->today->modify('first day of -2 months')->modify('+9 days'), 'loanDeferralMonths' => 2, 'loanPaymentDay' => 1,
            'loanAnnualRate' => 3.6, 'loanMonthlyPayment' => 200, 'loanDeferralInterestPaid' => false, 'loanDeferralInsurancePaid' => false,
            'loanDeferralInsuranceToCapital' => 'none']);
        $row = static::getContainer()->get(BankLoanCalculator::class)->describe($loan);

        self::assertSame($this->today->modify('first day of next month')->format('Y-m'), $row['first_capital_date']?->format('Y-m'), 'Precondition: premiere echeance de capital le mois prochain.');
        self::assertSame(0.0, $row['current_monthly'], 'Ce mois-ci, rien a payer de plus: la mensualite de 200 € compte a partir du mois prochain.');
    }

    public function testTheTermsPageCountsThePostponements(): void
    {
        $day = (int) $this->today->modify('+1 day')->format('j');
        $loan = $this->save(['name' => 'Maison', 'loanStart' => BankAccountType::START_STARTED, 'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000,
            'loanReferenceDate' => $this->today, 'loanMonthlyPayment' => 100, 'loanPaymentDay' => $day > 28 ? 1 : $day, 'loanEndDate' => $this->today->modify('+4 years')]);
        $month = $this->planned($loan)[0]->getDate()->format('Y-m');
        static::getContainer()->get(BankLoanPostponer::class)->postpone($this->user, $loan, $month);

        $this->client->loginUser($this->user);
        $this->client->request('GET', '/bank/loans/terms');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'dont 1 échéance reportée : +1 mois par rapport à l\'offre');
    }

    public function testUntilTheEndFollowsTheLatestKnownEndAndCountsOpenEndedLoans(): void
    {
        $this->save(['name' => 'Maison', 'loanStart' => BankAccountType::START_STARTED, 'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000,
            'loanReferenceDate' => $this->today, 'loanMonthlyPayment' => 100, 'loanPaymentDay' => 10]);
        // 12 % sur 100 000 €: 1 000 € d'interets par mois, une mensualite de 500 € ne rembourse jamais.
        $this->save(['name' => 'Sans fin', 'loanStart' => BankAccountType::START_STARTED, 'loanInitialCapital' => 100000, 'loanReferenceCapital' => 100000,
            'loanReferenceDate' => $this->today, 'loanMonthlyPayment' => 500, 'loanPaymentDay' => 10, 'loanAnnualRate' => 12.0]);
        $calculator = static::getContainer()->get(BankLoanCalculator::class);
        $overview = $calculator->overview($this->user);
        self::assertTrue($overview['totals']['has_open_ended'], 'Precondition: un pret sans date de fin.');
        $indicators = static::getContainer()->get(BankDebtCapacityService::class)->indicators($this->user, $overview, $this->today);
        $data = static::getContainer()->get(BankBudgetEvolution::class)->build($this->user, $overview, $indicators, $this->today);

        self::assertSame(1, $data['open_ended']);
        self::assertNotNull($data['end_index'], 'La fin connue de la Maison reste atteignable.');
        self::assertSame($overview['totals']['debt_free_date']->format('Y-m'), $data['months'][$data['end_index']]);
    }

    /** @param array<string, mixed> $data */
    private function save(array $data): BankAccount
    {
        $loan = new BankAccount();
        static::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, $data + [
            'type' => BankAccount::TYPE_LOAN,
            'loanDebitAccount' => $this->account,
            'loanCategory' => $this->category,
        ]);
        $this->entityManager->flush();
        static::getContainer()->get(BankDashboardSynchronizer::class)->synchronize($this->user);

        return $loan;
    }

    /** @return list<BankTransaction> */
    private function planned(BankAccount $loan): array
    {
        return static::getContainer()->get(BankTransactionRepository::class)->createQueryBuilder('t')
            ->andWhere('t.loanAccount = :loan')->andWhere('t.archivedAt IS NULL')->andWhere('t.status = :status')
            ->setParameter('loan', $loan)->setParameter('status', BankTransaction::STATUS_PLANNED)->orderBy('t.date', 'ASC')->getQuery()->getResult();
    }
}
