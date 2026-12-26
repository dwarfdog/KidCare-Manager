<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankBudget;
use App\Entity\BankCategory;
use App\Entity\BankCategoryRule;
use App\Entity\BankGoal;
use App\Entity\BankHouseholdMember;
use App\Entity\BankSimulation;
use App\Entity\BankTransaction;
use App\Entity\BankTransactionSplit;
use App\Entity\CourseBudget;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseSettings;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Service\BankAccountManager;
use App\Service\BankEncryptionService;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Ce qui est tape dans un champ de montant est lu par la regle de tests/Fixtures/amounts.json, ou refuse avec un message
 * qui le montre: jamais enregistre autrement, ni remplace par une valeur par defaut, une moyenne ou un champ vide.
 */
final class TypedAmountTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;
    private BankCategory $category;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = (new User())->setUsername('saisie')->setEmail('saisie@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(500);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Divers')->setType(BankCategory::TYPE_EXPENSE);
        $this->persist($this->user, $this->account, $this->category);
        $this->client->loginUser($this->user);
    }

    /** Un champ « number » du navigateur change ou vide un montant colle avant que le serveur le voie. */
    public function testNoAmountFieldIsFilteredByTheBrowser(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (['/templates', '/src/Form'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                foreach (file($file->getPathname()) as $number => $line) {
                    if (preg_match('/type="number"[^>]*step="0?\.|step="0?\.[^>]*type="number"|\'html5\' => true/', $line) === 1) {
                        $found[] = $file->getFilename() . ':' . ($number + 1);
                    }
                }
            }
        }
        self::assertSame([], $found);
    }

    /**
     * Le clavier « decimal » d'un telephone peut n'avoir aucune touche « - »: un champ qui accepte un montant negatif
     * demande le clavier ordinaire, les autres gardent les chiffres.
     */
    public function testASignedAmountHasAKeyboardWithAMinus(): void
    {
        $payment = (new MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde-test')->setNannyDisplayName('Garde test')->setMonth('2026-06');
        $receipt = (new CourseReceipt())->setUser($this->user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setPurchaseDate(new \DateTime('2026-08-01'))->setTotalAmount(1.0);
        $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->encrypt('Remise'))->setQuantity(1)->setUnit('piece')->setLineTotal(1.0));
        $this->persist($payment, $receipt);
        $paid = '/monthly-payment/show/' . $payment->getPublicId();
        $review = '/courses/receipts/' . $receipt->getPublicId() . '/review';
        $fields = [
            ['text', '/bank/accounts/new', '[name="bank_account[initialBalance]"]'],
            ['text', '/bank/accounts/new', '[name="bank_account[lowBalanceThreshold]"]'],
            ['decimal', '/bank/accounts/new', '[name="bank_account[loanMonthlyPayment]"]'],
            ['text', '/bank/balance-check', '[name="balance"]'],
            ['text', '/bank/forecast', 'form[method="post"] [name="amount"]'],
            ['decimal', '/bank/forecast', '[name="spending"]'],
            ['decimal', '/bank/transactions/new', '[name="bank_transaction[amount]"]'],
            ['text', $paid, 'form[action$="/adjustments"] [name="amount"]'],
            ['decimal', $paid, 'form[action$="/installments"] [name="amount"]'],
            ['text', $review, '[name="lines[0][lineTotal]"]'],
            ['decimal', $review, '[name="lines[0][quantity]"]'],
            ['decimal', $review, '[name="totalToPay"]'],
        ];
        $read = array_map(fn (array $field): array => [$this->client->request('GET', $field[1])->filter($field[2])->first()->attr('inputmode'), $field[1], $field[2]], $fields);
        self::assertSame($fields, $read);
    }

    public function testAnOperation(): void
    {
        $url = '/bank/transactions/new';
        $page = $this->client->request('GET', $url);
        self::assertSame(['text', 'decimal'], [$page->filter('[name="bank_transaction[amount]"]')->attr('type'), $page->filter('[name="bank_transaction[amount]"]')->attr('inputmode')]);
        foreach (['1.234,56' => 1234.56, '12€95' => 12.95, '+12' => 12.0] as $typed => $expected) {
            $form = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]')->form();
            $values = $form->getPhpValues();
            $values['bank_transaction'] = ['label' => 'Achat ' . $typed, 'amount' => (string) $typed, 'type' => BankTransaction::TYPE_EXPENSE] + $values['bank_transaction'];
            $this->client->request('POST', $form->getUri(), $values);
            self::assertResponseRedirects(null, null, $typed);
            $this->manager->clear();
            $saved = $this->manager->getRepository(BankTransaction::class)->findBy([], ['id' => 'DESC'], 1);
            self::assertSame($expected, abs((float) $saved[0]->getAmount()), (string) $typed);
        }
        foreach (['12 euros', '-5,00', '1e3', '12,50 %'] as $typed) {
            $form = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]')->form();
            $values = $form->getPhpValues();
            $values['bank_transaction'] = ['label' => 'Refus', 'amount' => $typed, 'type' => BankTransaction::TYPE_EXPENSE] + $values['bank_transaction'];
            $page = $this->client->request('POST', $form->getUri(), $values);
            self::assertFalse($this->client->getResponse()->isRedirection(), $typed);
            self::assertSame($typed, $page->filter('[name="bank_transaction[amount]"]')->attr('value'));
        }
        self::assertCount(3, $this->manager->getRepository(BankTransaction::class)->findAll());
    }

    public function testTheShareOfAPerson(): void
    {
        $member = (new BankHouseholdMember())->setUser($this->user)->setName('Lou')->setSharePercent(60);
        $this->persist($member);
        $selector = 'details form[action$="/members"]';
        $page = $this->send('/bank/household', $selector, ['share' => 'environ 60']);
        self::assertStringContainsString('« environ 60 » n\'est pas un nombre', $this->said($page));
        self::assertSame('environ 60', $page->filter($selector . ' [name="share"]')->attr('value'));
        self::assertSame(60.0, (float) $this->reread($member)->getSharePercent());

        $this->send('/bank/household', $selector, ['share' => '55,5 %']);
        self::assertSame(55.5, (float) $this->reread($member)->getSharePercent());
        $this->send('/bank/household', $selector, ['share' => '']);
        self::assertNull($this->reread($member)->getSharePercent(), 'Vide: parts egales.');
    }

    public function testTheRateOfALoan(): void
    {
        $loan = $this->loan();
        $this->send('/bank/loans/terms', 'main form[method="post"]', ['loans' => [$loan->getPublicId() => ['rate' => '3,5 %', 'insurance' => '', 'end_date' => '']]]);
        self::assertSame(3.5, (float) $this->reread($loan)->getLoanAnnualRate());
        $page = $this->send('/bank/loans/terms', 'main form[method="post"]', ['loans' => [$loan->getPublicId() => ['rate' => '3,5', 'insurance' => '12 %', 'end_date' => '']]]);
        self::assertStringContainsString('« 12 % » n\'est pas un nombre', $this->said($page));
    }

    public function testACategoryRule(): void
    {
        $page = $this->send('/bank/category-rules', '[name="minimum_amount"]', ['pattern' => 'marche', 'category' => $this->category->getPublicId(), 'minimum_amount' => '10 euros', 'maximum_amount' => '']);
        self::assertStringContainsString('« 10 euros » n\'est pas un nombre', $this->said($page));
        self::assertSame('10 euros', $page->filter('[name="minimum_amount"]')->attr('value'));
        self::assertSame(0, $this->manager->getRepository(BankCategoryRule::class)->count([]));
    }

    public function testTheSuggestedBudgets(): void
    {
        $food = (new BankCategory())->setUser($this->user)->setName('Marché')->setType(BankCategory::TYPE_EXPENSE);
        $this->persist($food);
        foreach ([1, 2, 3] as $month) {
            foreach ([$food, $this->category] as $category) {
                $this->persist((new BankTransaction())->setUser($this->user)->setAccount($this->account)->setCategory($category)->setDate(new \DateTime('first day of -' . $month . ' months'))
                    ->setEncryptedLabel($this->encrypt('Achat'))->setSignedAmount(100, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
            }
        }
        [$one, $two] = [$food->getPublicId(), $this->category->getPublicId()];
        $page = $this->send('/bank/budgets', 'form[action$="/budgets/suggested"]', ['selected' => [$one, $two], 'amounts' => [$one => '120 euros', $two => '80']]);
        $said = $this->said($page);
        self::assertStringContainsString('1 budget mensuel créé', $said);
        self::assertStringContainsString('Marché (« 120 euros »)', $said);
        self::assertStringNotContainsString('Aucun budget coché', $said);
        self::assertSame('120 euros', $page->filter('[name="amounts[' . $one . ']"]')->attr('value'));
        self::assertCount(1, $page->filter('input[name="selected[]"][value="' . $one . '"][checked]'));
        $budgets = $this->manager->getRepository(BankBudget::class)->findAll();
        self::assertSame([80.0], array_map(static fn (BankBudget $budget): float => (float) $budget->getAmount(), $budgets));
    }

    public function testTheScenarioOfTheForecast(): void
    {
        $page = $this->client->request('GET', '/bank/forecast?months=12&spending=beaucoup&income=-50');
        self::assertResponseIsSuccessful();
        $said = $this->said($page);
        self::assertStringContainsString('Dépenses courantes par mois : « beaucoup » n\'est pas un nombre', $said);
        self::assertStringContainsString('Entrées non récurrentes par mois : un montant négatif (« -50 ») n\'est pas accepté', $said);
        self::assertSame(['beaucoup', '-50'], [$page->filter('form[method="get"] [name="spending"]')->attr('value'), $page->filter('form[method="get"] [name="income"]')->attr('value')]);
    }

    public function testTheLoanSimulators(): void
    {
        $page = $this->client->request('GET', '/bank/loans/capacity?simulate=1&amount=10+000+euros&months=24&rate=3,5+%25&monthly=');
        self::assertStringContainsString('« 10 000 euros » n\'est pas un nombre', $this->said($page));
        self::assertSame(['10 000 euros', '3,5 %'], [$page->filter('[name="amount"]')->attr('value'), $page->filter('[name="rate"]')->attr('value')]);
        $loan = $this->loan();
        $page = $this->client->request('GET', '/bank/loans/' . $loan->getPublicId() . '?lump_sum=mille&extra_monthly=');
        self::assertStringContainsString('« mille » n\'est pas un nombre', $this->said($page));
        self::assertSame('mille', $page->filter('[name="lump_sum"]')->attr('value'));
    }

    public function testTheBalanceOfTheBank(): void
    {
        $page = $this->send('/bank/balance-check', '[name="balance"]', ['balance' => '500 euros', 'verify' => false]);
        self::assertStringContainsString('« 500 euros » n\'est pas un nombre', $this->said($page));
        self::assertSame('500 euros', $page->filter('[name="balance"]')->attr('value'));
        self::assertCount(0, $page->filter('[name="verify"][checked]'), 'La case decochee le reste.');
    }

    public function testTheLinesOfASplit(): void
    {
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setCategory($this->category)->setDate(new \DateTime('-3 days'))
            ->setEncryptedLabel($this->encrypt('Achat'))->setSignedAmount(30, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL);
        $this->persist($operation);
        $category = $this->category->getPublicId();
        foreach (['5 euros' => '« 5 euros » n\'est pas un nombre', '-5' => '« -5 »'] as $typed => $message) {
            $page = $this->send('/bank/transactions/' . $operation->getPublicId() . '/split', '[name="lines[0][amount]"]', ['lines' => [
                ['label' => 'Un', 'amount' => '10', 'category' => $category], ['label' => 'Deux', 'amount' => '20', 'category' => $category], ['label' => 'Trois', 'amount' => (string) $typed, 'category' => $category],
            ]]);
            self::assertStringContainsString($message, $this->said($page));
            self::assertSame((string) $typed, $page->filter('[name="lines[2][amount]"]')->attr('value'));
        }
        self::assertSame(0, $this->manager->getRepository(BankTransactionSplit::class)->count([]));
    }

    public function testAGoal(): void
    {
        $page = $this->client->request('GET', '/bank/goals');
        $form = $page->filter('[name="bank_goal[name]"]')->closest('form')?->form() ?? self::fail('Formulaire absent.');
        $values = $form->getPhpValues();
        $values['bank_goal'] = ['name' => 'Vacances', 'targetAmount' => '1 000', 'currentAmount' => '-50,00'] + $values['bank_goal'];
        $page = $this->client->request('POST', $form->getUri(), $values);
        self::assertStringContainsString('Le montant de départ ne peut pas être négatif.', $page->filter('main')->text());
        self::assertSame('-50,00', $page->filter('[name="bank_goal[currentAmount]"]')->attr('value'));
        self::assertSame(0, $this->manager->getRepository(BankGoal::class)->count([]));
    }

    /** Des espaces passent le champ obligatoire du navigateur: le serveur les refuse, rien n'est cree a zero. */
    public function testABlankAmountIsRefused(): void
    {
        $this->persist((new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Second'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(0));
        foreach (['bank_transaction' => '/bank/transactions/new', 'bank_transfer' => '/bank/transfers/new', 'bank_recurring_rule' => '/bank/recurring', 'bank_anticipated_charge' => '/bank/anticipated-charges'] as $name => $url) {
            $page = $this->client->request('GET', $url);
            $form = ($page->filter('[name="' . $name . '[amount]"]')->closest('form') ?? self::fail($url))->form();
            $values = $form->getPhpValues();
            $values[$name] = ['label' => 'Blanc', 'amount' => '  '] + $values[$name];
            $page = $this->client->request('POST', $form->getUri(), $values);
            self::assertFalse($this->client->getResponse()->isRedirection(), $url);
            self::assertStringContainsString('Indiquez le montant.', $page->filter('[data-errors-for="' . $name . '[amount]"]')->text(''), $url);
        }
        self::assertSame(0, $this->manager->getRepository(BankTransaction::class)->count([]));
    }

    /** Tout champ dont la valeur doit depasser zero refuse aussi le vide, que GreaterThan laisse passer. */
    public function testEveryPositiveFieldRefusesABlank(): void
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Form/*.php') ?: [] as $path) {
            foreach (file($path) ?: [] as $number => $line) {
                if (preg_match('/new (?:GreaterThan|Positive)\(/', $line) === 1 && !str_contains($line, 'NotBlank(')) {
                    $found[] = basename($path) . ':' . ($number + 1);
                }
            }
        }
        self::assertSame([], $found);
    }

    /** Une entree negative est refusee, jamais changee de signe. */
    public function testAHypothesisKeepsItsSign(): void
    {
        $selector = 'form[action$="/forecast/hypotheses"]';
        $typed = ['label' => 'Prime', 'amount' => '-7,5', 'date' => (new \DateTimeImmutable('+10 days'))->format('Y-m-d')];
        $page = $this->send('/bank/forecast', $selector, ['direction' => 'income'] + $typed);
        self::assertStringContainsString('« -7,5 » est négatif, et une entrée ne peut pas l\'être', $this->said($page));
        self::assertSame('-7,5', $page->filter($selector . ' [name="amount"]')->attr('value'));
        self::assertSame(0, $this->manager->getRepository(BankSimulation::class)->count([]));

        $page = $this->send('/bank/forecast', $selector, ['label' => '', 'amount' => '7,5', 'direction' => 'income'] + $typed);
        self::assertStringContainsString('Donnez un nom à cette hypothèse.', $this->said($page));
        foreach (['income' => ['7,5', 7.5], 'expense' => ['-7,5', -7.5]] as $direction => [$amount, $expected]) {
            $this->send('/bank/forecast', $selector, ['amount' => $amount, 'direction' => $direction] + $typed);
            $this->manager->clear();
            $saved = $this->manager->getRepository(BankSimulation::class)->findBy([], ['id' => 'DESC'], 1);
            self::assertSame($expected, (float) $saved[0]->getAssumptions()['amount']);
        }
    }

    /** Au-dela du maximum commun, la saisie est refusee avec sa raison, dans un formulaire comme dans un champ ecrit a la main. */
    public function testAnAmountAboveTheMaximum(): void
    {
        $page = $this->send('/bank/balance-check', '[name="balance"]', ['balance' => '100 000 000']);
        self::assertStringContainsString('« 100 000 000 » est trop grand : le maximum est ' . FrenchNumber::decimal(FrenchNumber::MAXIMUM), $this->said($page));
        $this->refusedOperation('1234567890123', '« 1234567890123 » est trop grand');
    }

    /** Un signe final ou une espace hors des milliers ne multiplie pas un montant par cent. */
    public function testAnAmountIsNeverReadAHundredTimesTooLarge(): void
    {
        foreach (['3,50.', '12 95', '12.5,0'] as $typed) {
            $this->refusedOperation($typed, '« ' . $typed . ' » n\'est pas un nombre');
        }
    }

    private function refusedOperation(string $typed, string $message): void
    {
        $form = $this->client->request('GET', '/bank/transactions/new')->filter('form[name="bank_transaction"]')->form();
        $values = $form->getPhpValues();
        $values['bank_transaction'] = ['label' => 'Refus', 'amount' => $typed] + $values['bank_transaction'];
        $page = $this->client->request('POST', $form->getUri(), $values);
        self::assertFalse($this->client->getResponse()->isRedirection(), $typed);
        self::assertSame($typed, $page->filter('[name="bank_transaction[amount]"]')->attr('value'));
        self::assertStringContainsString($message, $page->filter('[data-errors-for="bank_transaction[amount]"]')->text(''));
        self::assertSame(0, $this->manager->getRepository(BankTransaction::class)->count([]));
    }

    public function testAnAdjustmentOfTheNanny(): void
    {
        $payment = (new MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde-test')->setNannyDisplayName('Garde test')->setMonth('2026-06');
        $this->persist($payment);
        $selector = 'form[action$="/adjustments"]';
        $url = '/monthly-payment/show/' . $payment->getPublicId();
        $page = $this->send($url, $selector, ['amount' => '5 euros', 'label' => 'Garde oubliée']);
        self::assertStringContainsString('« 5 euros » n\'est pas un nombre', $this->said($page));
        self::assertSame(['5 euros', 'Garde oubliée'], [$page->filter($selector . ' [name="amount"]')->attr('value'), $page->filter($selector . ' [name="label"]')->attr('value')]);
        self::assertNotSame('5 euros', $page->filter('form[action$="/installments"] [name="amount"]')->attr('value'), 'Le versement garde le sien.');
        $page = $this->send($url, 'form[action$="/installments"]', ['amount' => '7 euros', 'paid_on' => '2026-06-12', 'mode' => 'cash']);
        self::assertStringContainsString('« 7 euros » n\'est pas un nombre', $this->said($page));
        self::assertSame('7 euros', $page->filter('form[action$="/installments"] [name="amount"]')->attr('value'));
        self::assertSame('', (string) $page->filter($selector . ' [name="amount"]')->attr('value'));
        self::assertSame(0, $this->manager->getRepository(MonthlyPaymentAdjustment::class)->count([]));
    }

    public function testTheContentOfTheArticlesToComplete(): void
    {
        [$butter, $milk] = [$this->product('Beurre doux', 'kg'), $this->product('Lait', 'l')];
        [$one, $two] = [$butter->getPublicId(), $milk->getPublicId()];
        $rows = static fn (string $each): array => ['rows' => [$one => ['unitCount' => '', 'unitQuantity' => $each, 'contentUnit' => 'g'], $two => ['unitCount' => '', 'unitQuantity' => '500', 'contentUnit' => 'ml']]];
        $page = $this->send('/courses/complete', '[name="rows[' . $one . '][unitQuantity]"]', $rows('250 g'));
        $said = $this->said($page);
        self::assertStringContainsString('1 article complété', $said);
        self::assertStringContainsString('1 ligne n\'a pas été enregistrée', $said);
        self::assertStringContainsString('(« 250 g »)', $said);
        self::assertSame('250 g', $page->filter('[name="rows[' . $one . '][unitQuantity]"]')->attr('value'));
        self::assertSame([null, 500.0], [$this->reread($butter)->getPackageQuantity(), (float) $this->reread($milk)->getPackageQuantity()]);

        $token = $page->filter('[name="rows[' . $one . '][unitQuantity]"]')->closest('form')?->filter('[name="_token"]')->attr('value');
        foreach (['0', '0,0004'] as $typed) {
            $this->client->request('POST', '/courses/complete/prices', ['_token' => $token] + $rows($typed));
            $said = $this->said($this->page());
            self::assertStringContainsString('1 ligne n\'a pas été enregistrée', $said);
            self::assertStringContainsString('(« ' . $typed . ' »)', $said);
            self::assertStringNotContainsString('Rien à enregistrer', $said);
        }
    }

    public function testTheGoalOfTheCourses(): void
    {
        foreach (['1.234,56' => 123456, '612,' => 61200, '€ 85,50' => 8550] as $typed => $cents) {
            $this->send('/courses/settings', 'form[action$="/settings/budget"]', ['amount' => (string) $typed]);
            $this->manager->clear();
            $saved = $this->manager->getRepository(CourseBudget::class)->findBy([], ['id' => 'DESC'], 1);
            self::assertSame($cents, $saved[0]->getAmountCents(), (string) $typed);
        }
        $page = $this->send('/courses/settings', 'form[action$="/settings/budget"]', ['amount' => '600 euros']);
        self::assertStringContainsString('« 600 euros »', $this->said($page));
        self::assertSame('600 euros', $page->filter('form[action$="/settings/budget"] [name="amount"]')->attr('value'));
    }

    public function testTheSettingsOfTheCourses(): void
    {
        $this->send('/courses/settings', '[name="routeMinGain"]', ['priceMaxAgeDays' => '90', 'routeMinGain' => '4,50']);
        foreach (['', '4 euros', '-3'] as $typed) {
            $page = $this->send('/courses/settings', '[name="routeMinGain"]', ['priceMaxAgeDays' => '', 'routeMinGain' => $typed]);
            $said = $this->said($page);
            self::assertStringContainsString('« Un prix est signalé comme ancien après » garde sa valeur (90 jours)', $said);
            self::assertStringContainsString('« Un magasin de plus à partir de » garde sa valeur (4,50', $said);
            $this->manager->clear();
            $settings = $this->manager->getRepository(CourseSettings::class)->findOneBy([]);
            self::assertSame([90, 4.5], [$settings?->getPriceMaxAgeDays(), $settings?->getRouteMinGain()], $typed);
        }
        $this->send('/courses/settings', '[name="routeMinGain"]', ['routeMinGain' => '0']);
        $this->manager->clear();
        self::assertSame(0.0, $this->manager->getRepository(CourseSettings::class)->findOneBy([])?->getRouteMinGain());
    }

    /** Un nombre entier vide n'est pas zero. */
    public function testAnEmptyDelay(): void
    {
        $page = $this->send('/bank/alerts', 'form[action$="/alerts/save"]', ['delay' => '']);
        self::assertStringContainsString('Le délai doit être compris entre', $this->said($page));
        $page = $this->send('/bank/category-rules', '[name="minimum_amount"]', ['pattern' => 'marche', 'category' => $this->category->getPublicId(), 'priority' => '']);
        self::assertStringContainsString('La priorité est un nombre entier de 0 à 1000', $this->said($page));
        self::assertSame(0, $this->manager->getRepository(BankCategoryRule::class)->count([]));
    }

    /** @param array<string, mixed> $typed */
    private function send(string $url, string $selector, array $typed): Crawler
    {
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $node = $page->filter($selector)->first();
        $form = ($node->nodeName() === 'form' ? $node : $node->closest('form') ?? self::fail('Champ hors d\'un formulaire.'))->form();
        $values = array_replace($form->getPhpValues(), $typed);
        $this->client->request('POST', $form->getUri(), array_filter($values, static fn (mixed $value): bool => $value !== false));

        return $this->page();
    }

    private function page(): Crawler
    {
        $page = $this->client->getResponse()->isRedirection() ? $this->client->followRedirect() : $this->client->getCrawler();
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function said(Crawler $page): string
    {
        return implode(' ', array_merge([], ...array_values((array) json_decode((string) $page->filter('#flash-messages')->attr('data-flashes'), true))));
    }

    private function product(string $name, string $unit): CourseProduct
    {
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->encrypt($name))->setCompareUnit($unit);
        $this->persist($product);

        return $product;
    }

    private function loan(): BankAccount
    {
        $loan = new BankAccount();
        static::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, [
            'name' => 'Maison', 'type' => BankAccount::TYPE_LOAN, 'loanDebitAccount' => $this->account, 'loanCategory' => $this->category, 'loanStart' => BankAccountType::START_STARTED,
            'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000, 'loanReferenceDate' => new \DateTimeImmutable('today'), 'loanMonthlyPayment' => 100, 'loanPaymentDay' => 5,
        ]);
        $this->manager->flush();

        return $loan;
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function reread(object $entity): object
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();

        return $manager->getRepository($entity::class)->findOneBy(['publicId' => $entity->getPublicId()]) ?? self::fail('Absent de la base.');
    }

    private function encrypt(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
    }
}
