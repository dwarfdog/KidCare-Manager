<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\Nanny;
use App\Entity\NannyAssignment;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BankExperienceTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testFocusLocatesTheCorrectPageAndVerificationKeepsFilters(): void
    {
        [$user, $account, $transactions] = $this->bankFixture(55);
        $this->client->loginUser($user);
        $target = $transactions[54];

        $crawler = $this->client->request('GET', '/bank/accounts/' . $account->getPublicId() . '?focus=' . $target->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#bank-transaction-' . $target->getPublicId());
        self::assertSelectorTextContains('nav[aria-label="Pagination des opérations"]', 'Page 2 / 2');

        $verificationPath = '/bank/transactions/' . $target->getPublicId() . '/verification';
        $token = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $verificationPath))->attr('value');
        $this->client->request('POST', '/bank/transactions/' . $target->getPublicId() . '/verification', [
            '_token' => $token,
            'verified' => '1',
            'return_context' => 'account',
            'return' => ['real_page' => '3', 'real_verified' => 'unverified', 'real_sort' => 'date', 'real_direction' => 'desc'],
        ]);

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringContainsString('real_verified=unverified', $location);
        self::assertStringContainsString('focus=' . $target->getPublicId(), $location);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-focus-notice]', 'ne correspond pas aux filtres en cours');
    }

    public function testHomeDashboardDoesNotMixFamiliesSharingANanny(): void
    {
        $first = $this->user('first-family');
        $second = $this->user('second-family');
        $nanny = (new Nanny())->setFirstname('Nina')->setLastname('Partagee')->setCreatedBy($first);
        $this->entityManager->persist($nanny);
        foreach ([$first, $second] as $user) {
            $assignment = (new NannyAssignment())->setUser($user)->setNanny($nanny);
            $this->entityManager->persist($assignment);
        }
        $this->entityManager->flush();
        $this->entityManager->refresh($nanny);
        // Chaque famille a son tarif et ses gardes: 2 h a 5 euros d'un cote, 9 h a 111 euros de l'autre.
        $day = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        foreach ([[$first, 5.0, '08:00', '10:00'], [$second, 111.0, '11:00', '20:00']] as [$user, $hourly, $start, $end]) {
            $rate = (new \App\Entity\NannyRate())->setUser($user)->setNanny($nanny)->setHourlyRate($hourly)->setMealRate(0)->setEffectiveFrom(new \DateTime('2020-01-01'));
            self::getContainer()->get(\App\Service\NannyRateManager::class)->add($user, $nanny, $rate);
            self::getContainer()->get(\App\Service\CareManager::class)->create($user, $nanny, new \DateTimeImmutable($day . ' ' . $start), new \DateTimeImmutable($day . ' ' . $end), 0);
        }

        $this->client->loginUser($first);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '10,00');
        self::assertSelectorTextContains('body', 'Attendu pour le mois');
        self::assertSelectorTextNotContains('body', '999,00');
    }

    public function testPlannedFocusIsVisibleWhenNoSalaryPeriodBoundsTheList(): void
    {
        [$user, $account] = $this->bankFixture(0);
        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setAccount($account)
            ->setDate(new \DateTimeImmutable('tomorrow'))
            ->setEncryptedLabel('Operation prevue ciblee')
            ->setSignedAmount(25, BankTransaction::TYPE_EXPENSE)
            ->setStatus(BankTransaction::STATUS_PLANNED);
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', sprintf('/bank/accounts/%s?focus=%s', $account->getPublicId(), $transaction->getPublicId()));

        self::assertResponseIsSuccessful();
        // Sans repere de salaire, la liste des previsions n'est pas bornee: l'operation ciblee est affichee.
        self::assertSelectorExists('#bank-transaction-' . $transaction->getPublicId());
        self::assertSelectorNotExists('[data-focus-notice]');
    }

    public function testCategoryAnalyticsAggregatesSignedRealTransactionsOnly(): void
    {
        $user = $this->user('analytics-parent');
        $account = (new BankAccount())->setUser($user)->setEncryptedName('Compte analyse')->setType(BankAccount::TYPE_CURRENT);
        $category = (new BankCategory())->setUser($user)->setName('Categorie mixte')->setType(BankCategory::TYPE_NEUTRAL);
        $this->entityManager->persist($account);
        $this->entityManager->persist($category);
        foreach ([
            ['2026-01-05', 100, BankTransaction::TYPE_INCOME, BankTransaction::STATUS_REAL, false],
            ['2026-01-08', 20, BankTransaction::TYPE_EXPENSE, BankTransaction::STATUS_REAL, false],
            ['2026-02-01', 40, BankTransaction::TYPE_TRANSFER_IN, BankTransaction::STATUS_REAL, false],
            ['2026-02-02', 40, BankTransaction::TYPE_TRANSFER_OUT, BankTransaction::STATUS_REAL, false],
            ['2026-02-10', 999, BankTransaction::TYPE_INCOME, BankTransaction::STATUS_PLANNED, false],
            ['2026-02-11', 888, BankTransaction::TYPE_INCOME, BankTransaction::STATUS_REAL, true],
        ] as [$date, $amount, $type, $status, $archived]) {
            $transaction = (new BankTransaction())
                ->setUser($user)->setAccount($account)->setCategory($category)
                ->setDate(new \DateTimeImmutable($date))->setEncryptedLabel('Analyse')
                ->setSignedAmount($amount, $type)->setStatus($status);
            if ($archived) {
                $transaction->archive();
            }
            $this->entityManager->persist($transaction);
        }
        $this->entityManager->flush();

        /** @var \App\Repository\BankReportingRepository $reporting */
        $reporting = static::getContainer()->get(\App\Repository\BankReportingRepository::class);
        // Virements internes, operations prevues et operations archivees n'entrent pas dans les analyses.
        self::assertSame([
            ['month' => '2026-01', 'category_id' => $category->getId(), 'income' => 100.0, 'expense' => 20.0, 'funding' => 0.0, 'exceptional_income' => 0.0, 'exceptional_expense' => 0.0],
        ], $reporting->monthlyCategoryTotals($user, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-02-28')));

        /** @var BankCategoryRepository $categories */
        $categories = static::getContainer()->get(BankCategoryRepository::class);
        self::assertSame([$category->getPublicId()], array_map(static fn (BankCategory $item): string => $item->getPublicId(), $categories->findActiveWithRealDataForUser($user)));

        $this->client->loginUser($user);
        foreach (['flows', 'categories', 'compare', 'budgets'] as $view) {
            $this->client->request('GET', '/bank/analytics', [
                'view' => $view,
                'accounts' => [$account->getPublicId()],
                'period' => 'custom',
                'from' => '2026-01-01',
                'to' => '2026-02-28',
            ]);
            self::assertResponseIsSuccessful();
        }
        $this->client->request('GET', '/bank/analytics', ['view' => 'flows', 'period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-02-28']);
        self::assertSelectorTextContains('table', '100,00');
    }

    public function testEveryBankPageRendersWithData(): void
    {
        [$user, $account, $transactions] = $this->bankFixture(5);
        $loan = (new BankAccount())->setUser($user)->setEncryptedName('Pret test')->setType(BankAccount::TYPE_LOAN)
            ->setLoanInitialCapital(1000)->setLoanReferenceCapital(800)->setLoanReferenceDate(new \DateTimeImmutable('today'))
            ->setLoanMonthlyPayment(100)->setLoanPaymentDay(5)->setLoanDebitAccount($account);
        $this->entityManager->persist($loan);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $pages = [
            '/bank', '/bank/accounts', '/bank/accounts/new', '/bank/accounts/new?type=loan', '/bank/accounts/' . $account->getPublicId(),
            '/bank/accounts/' . $account->getPublicId() . '/edit', '/bank/accounts/' . $loan->getPublicId() . '/edit',
            '/bank/loans', '/bank/loans/capacity', '/bank/loans/capacity?simulate=1&amount=5000&months=24&rate=3', '/bank/loans/' . $loan->getPublicId(),
            '/bank/loans/' . $loan->getPublicId() . '?lump_sum=200&extra_monthly=20',
            '/bank/transactions', '/bank/transactions?list_status=planned', '/bank/transactions?list_status=all', '/bank/transactions/new',
            '/bank/transactions/' . $transactions[0]->getPublicId() . '/edit', '/bank/transactions/' . $transactions[0]->getPublicId() . '/split',
            '/bank/transfers/new', '/bank/recurring', '/bank/categories', '/bank/category-rules', '/bank/budgets', '/bank/goals',
            '/bank/import', '/bank/balance-check', '/bank/balance-check?account=' . $account->getPublicId(), '/bank/calendar', '/bank/calendar?month=' . (new \DateTimeImmutable('+2 months'))->format('Y-m'),
            '/bank/forecast', '/bank/forecast?months=24', '/bank/forecast?spending=100&income=50', '/bank/net-worth', '/bank/alerts',
            '/bank/transactions/categorize', '/bank/transactions?list_q=test&range=all', '/bank/transactions?range=3m&list_member=-',
            '/bank/transactions/new?from=' . $transactions[0]->getPublicId(), '/bank/household', '/bank/sync', '/bank/loans/terms',
            '/bank/loans/capacity?realloc_from=' . $loan->getPublicId(), '/bank/savings/convert', '/bank/analytics?grain=pay', '/bank/export/xlsx',
            '/bank/analytics', '/bank/report', '/bank/budget-split', '/bank/export/csv', '/bank/export/pdf', '/archives', '/',
        ];
        foreach ($pages as $page) {
            $this->client->request('GET', $page);
            self::assertTrue($this->client->getResponse()->isSuccessful(), sprintf('%s a repondu %d.', $page, $this->client->getResponse()->getStatusCode()));
        }

        // Un pret s'affiche par sa fiche, jamais comme un compte a operations.
        $this->client->request('GET', '/bank/accounts/' . $loan->getPublicId());
        self::assertResponseRedirects('/bank/loans/' . $loan->getPublicId());
    }

    public function testTheGlobalAlertSettingIsSavedFromItsPage(): void
    {
        [$user] = $this->bankFixture(0);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/bank/alerts');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/bank/alerts/save"]')->first();
        self::assertSame('3', $form->filter('input[name="delay"]')->attr('value'), 'Delai par defaut.');

        $this->client->request('POST', '/bank/alerts/save', [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'target_type' => 'global',
            'delay' => '5',
            'active' => '1',
        ]);
        self::assertResponseRedirects('/bank/alerts');

        $crawler = $this->client->followRedirect();
        self::assertSame('5', $crawler->filter('form[action="/bank/alerts/save"]')->first()->filter('input[name="delay"]')->attr('value'));

        // Un delai hors bornes est refuse et ne change rien.
        $this->client->request('POST', '/bank/alerts/save', [
            '_token' => $crawler->filter('form[action="/bank/alerts/save"] input[name="_token"]')->first()->attr('value'),
            'target_type' => 'global',
            'delay' => '999',
            'active' => '1',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('5', $this->client->request('GET', '/bank/alerts')->filter('form[action="/bank/alerts/save"]')->first()->filter('input[name="delay"]')->attr('value'));
    }

    public function testAnArchivedOperationCanNoLongerBeEdited(): void
    {
        [$user, , $transactions] = $this->bankFixture(1);
        $transactions[0]->archive();
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/bank/transactions/' . $transactions[0]->getPublicId() . '/edit');
        self::assertResponseStatusCodeSame(404);
    }

    public function testProposedFamiliesOnlyFillUnclassifiedCategoriesAndSkipTheCatchAll(): void
    {
        [$user, $account] = $this->bankFixture(0);
        $food = $this->entityManager->getRepository(BankCategory::class)->findOneBy(['user' => $user, 'name' => 'Courses']);
        $leisure = (new BankCategory())->setUser($user)->setName('Loisirs')->setType(BankCategory::TYPE_EXPENSE)->setBudgetFamily(BankCategory::FAMILY_NEED);
        $catchAll = (new BankCategory())->setUser($user)->setName('À classer')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($leisure);
        $this->entityManager->persist($catchAll);
        // Un mois termine entierement suivi, sans quoi la repartition (et le classement) ne s'affiche pas.
        $this->entityManager->persist((new BankTransaction())->setUser($user)->setAccount($account)->setCategory($food)
            ->setDate(new \DateTimeImmutable('first day of -2 months'))->setEncryptedLabel('Marche')
            ->setSignedAmount(40, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/bank/budget-split');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/bank/budget-split/apply-families"]');
        self::assertCount(1, $form);
        self::assertStringContainsString('1 catégorie non classée', $form->text());
        self::assertStringContainsString('Proposé : Besoins', $crawler->filter('aside')->last()->text());

        $this->client->request('POST', '/bank/budget-split/apply-families', ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/bank/budget-split');
        $this->entityManager->clear();
        $repository = $this->entityManager->getRepository(BankCategory::class);
        self::assertSame(BankCategory::FAMILY_NEED, $repository->find($food->getId())->getBudgetFamily());
        // Un choix deja fait n'est jamais remplace, meme s'il differe de la proposition.
        self::assertSame(BankCategory::FAMILY_NEED, $repository->find($leisure->getId())->getBudgetFamily());
        self::assertNull($repository->find($catchAll->getId())->getBudgetFamily());
    }

    /** @return array{User, BankAccount, BankTransaction[]} */
    private function bankFixture(int $count): array
    {
        $user = $this->user('bank-parent');
        $account = (new BankAccount())->setUser($user)->setEncryptedName('Compte test')->setType(BankAccount::TYPE_CURRENT);
        $category = (new BankCategory())->setUser($user)->setName('Courses')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($account);
        $this->entityManager->persist($category);
        $transactions = [];
        for ($index = 0; $index < $count; ++$index) {
            $transaction = (new BankTransaction())
                ->setUser($user)
                ->setAccount($account)
                ->setCategory($category)
                ->setDate((new \DateTimeImmutable('today'))->modify(sprintf('-%d days', $index)))
                ->setEncryptedLabel('Operation ' . $index)
                ->setSignedAmount($index + 1, BankTransaction::TYPE_EXPENSE)
                ->setStatus(BankTransaction::STATUS_REAL);
            $this->entityManager->persist($transaction);
            $transactions[] = $transaction;
        }
        $this->entityManager->flush();

        return [$user, $account, $transactions];
    }

    private function user(string $username): User
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);

        return $user;
    }

    public function testAnOperationIsVerifiedInOneClickAndSeveralInOneBatch(): void
    {
        [$user, , $transactions] = $this->bankFixture(3);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/bank/transactions?range=all');
        $form = $crawler->filter('form[data-controller="bank-verify"]')->first();
        $this->client->request('POST', $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'verified' => '1',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($payload['verified']);
        self::assertStringContainsString('Vérifiée', $payload['html'] ?? '', 'Le serveur renvoie la pastille à jour.');

        $crawler = $this->client->request('GET', '/bank/transactions?range=all');
        self::assertCount(2, $crawler->filter('form[data-controller="bank-verify"]'), 'L\'operation verifiee ne propose plus la verification en un clic.');
        $this->client->request('POST', '/bank/transactions/batch', [
            '_token' => $crawler->filter('#bank-batch-form input[name="_token"]')->attr('value'),
            'batch_action' => 'verify',
            'ids' => array_map(static fn (BankTransaction $transaction): string => $transaction->getPublicId(), $transactions),
        ]);
        self::assertResponseRedirects();
        $verified = (int) $this->entityManager->createQuery('SELECT COUNT(t.id) FROM ' . BankTransaction::class . ' t WHERE t.verifiedAt IS NOT NULL')->getSingleScalarResult();
        self::assertSame(3, $verified);

        // Une operation verifiee refuse l'archivage tant que la verification n'est pas retiree.
        $crawler = $this->client->request('GET', '/bank/transactions/' . $transactions[0]->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action$="/archive"]'));
        self::assertSelectorTextContains('body', 'verrouillés');
    }

    public function testABankFileIsPreviewedThenIntegratedWithoutDuplicates(): void
    {
        [$user, $account, $transactions] = $this->bankFixture(1);
        // Le compte est suivi depuis un mois: une ligne d'hier est donc posterieure a son solde initial.
        $account->setInitialBalanceDate(new \DateTime('-1 month'));
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $today = new \DateTimeImmutable('today');
        $content = "Date;Libelle;Montant\n"
            . $today->format('d/m/Y') . ";CARTE OPERATION 0;-1,00\n"
            . $today->modify('-1 day')->format('d/m/Y') . ";PRLV EDF;-89,90\n";

        $upload = function () use ($account, $content): \Symfony\Component\DomCrawler\Crawler {
            $crawler = $this->client->request('GET', '/bank/import');
            $path = (string) tempnam(sys_get_temp_dir(), 'bank');
            file_put_contents($path, $content);
            $this->client->request('POST', '/bank/import', [
                '_token' => $crawler->filter('form[enctype="multipart/form-data"] input[name="_token"]')->attr('value'),
                'account' => $account->getPublicId(),
            ], ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'releve.csv', 'text/csv', null, true)]);
            self::assertResponseRedirects();

            return $this->client->followRedirect();
        };

        $crawler = $upload();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Aperçu');
        self::assertCount(1, $crawler->filter('select[name^="action["] option[value="match"]'), 'La ligne de 1,00 EUR correspond a l\'operation deja saisie.');

        $this->client->request('POST', $this->client->getRequest()->getPathInfo(), [
            '_token' => $crawler->filter('input[name="step"][value="apply"]')->closest('form')->filter('input[name="_token"]')->attr('value'),
            'step' => 'apply',
        ]);
        self::assertResponseRedirects('/bank/accounts/' . $account->getPublicId());

        $this->entityManager->clear();
        $all = $this->entityManager->getRepository(BankTransaction::class)->findAll();
        self::assertCount(2, $all, 'Une operation rapprochee, une creee: aucun doublon.');
        foreach ($all as $transaction) {
            self::assertTrue($transaction->isVerified());
        }

        // Le reglage de lecture du fichier est garde sans le nom du compte, qui est chiffre ailleurs.
        $settings = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM bank_import_profile');
        self::assertCount(1, $settings);
        self::assertStringNotContainsString('Compte test', (string) json_encode($settings));

        // Le meme fichier, importe de nouveau, ne propose plus rien.
        $crawler = $upload();
        self::assertCount(0, $crawler->filter('select[name^="action["]'));
        self::assertCount(2, $crawler->filter('tbody tr.bg-slate-50'), 'Les deux lignes sont reconnues comme deja integrees.');

        // Import annule: la ligne qu'il avait creee est de nouveau proposee, celle qu'il avait rapprochee reste integree.
        $crawler = $this->client->request('GET', '/bank/import');
        self::assertStringContainsString('sauf si son import a été annulé', $crawler->filter('main')->text());
        $form = $crawler->filter('form[action$="/undo"]');
        self::assertStringContainsString('pourront être importées de nouveau', (string) $form->attr('data-confirm-text-value'));
        $this->client->submit($form->form());
        $crawler = $upload();
        self::assertSame(['create'], $crawler->filter('select[name^="action["]')->each(static fn ($select): string => (string) $select->filter('option')->first()->attr('value')));
        self::assertCount(1, $crawler->filter('tbody tr.bg-slate-50'));
        $this->client->request('POST', $this->client->getRequest()->getPathInfo(), [
            '_token' => $crawler->filter('input[name="step"][value="apply"]')->closest('form')->filter('input[name="_token"]')->attr('value'),
            'step' => 'apply',
        ]);
        self::assertResponseRedirects('/bank/accounts/' . $account->getPublicId());
        $this->entityManager->clear();
        self::assertSame(2, $this->entityManager->getRepository(BankTransaction::class)->count(['archivedAt' => null]));
    }

    public function testQuickEntryReopensTheFormWithTheSameAccountAndDate(): void
    {
        [$user, $account] = $this->bankFixture(0);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/bank/transactions/new?account=' . $account->getPublicId());
        $form = $crawler->selectButton('Enregistrer et saisir une autre')->form();
        $form['bank_transaction[label]'] = 'Péage';
        $form['bank_transaction[amount]'] = '12.5';
        $this->client->submit($form);

        $date = (new \DateTimeImmutable('today'))->format('Y-m-d');
        self::assertResponseRedirects('/bank/transactions/new?account=' . $account->getPublicId() . '&date=' . $date);
        $created = $this->entityManager->getRepository(BankTransaction::class)->findAll();
        self::assertCount(1, $created);
        self::assertSame(-12.5, $created[0]->getAmount());

        // Dupliquer: le formulaire reprend les valeurs de l'operation.
        $crawler = $this->client->request('GET', '/bank/transactions/new?from=' . $created[0]->getPublicId());
        self::assertSame('Péage', $crawler->filter('input[name="bank_transaction[label]"]')->attr('value'));
    }

    public function testTheBalanceCheckAndTheHouseholdPagesAcceptTheirForms(): void
    {
        [$user, $account] = $this->bankFixture(2);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/bank/balance-check');
        $this->client->request('POST', '/bank/balance-check', [
            '_token' => $crawler->filter('input[name="_token"]')->first()->attr('value'),
            'account' => $account->getPublicId(),
            'date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'balance' => '-3,00',
            'verify' => '1',
        ]);
        self::assertResponseRedirects('/bank/balance-check?account=' . $account->getPublicId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main aside', 'Égal');

        $crawler = $this->client->request('GET', '/bank/household');
        $this->client->request('POST', '/bank/household/members', [
            '_token' => $crawler->filter('form[action="/bank/household/members"] input[name="_token"]')->first()->attr('value'),
            'name' => 'Camille',
            'color' => '#0f766e',
            'share' => '55',
        ]);
        self::assertResponseRedirects('/bank/household');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main aside', 'Camille');

        $crawler = $this->client->request('GET', '/bank/forecast');
        $this->client->request('POST', '/bank/forecast/hypotheses', [
            '_token' => $crawler->filter('form[action="/bank/forecast/hypotheses"] input[name="_token"]')->attr('value'),
            'label' => 'Chaudière',
            'direction' => 'expense',
            'amount' => '1500',
            'date' => (new \DateTimeImmutable('+40 days'))->format('Y-m-d'),
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Chaudière');
    }
}
