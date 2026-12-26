<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAlertSetting;
use App\Entity\BankCategory;
use App\Entity\BankHouseholdMember;
use App\Entity\BankSimulation;
use App\Entity\BankTransaction;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Service\BankAccountManager;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** Un formulaire refuse revient sur sa page avec le motif et tout ce qui etait saisi; rien n'est enregistre. */
final class RefusedFormKeepsTypedTest extends WebTestCase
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

        $this->user = (new User())->setUsername('refus')->setEmail('refus@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = $this->account('Compte');
        $this->category = (new BankCategory())->setUser($this->user)->setName('Nounou')->setType(BankCategory::TYPE_EXPENSE);
        $this->persist($this->user, $this->account, $this->category);
        $this->client->loginUser($this->user);
    }

    /** @dataProvider refusedInstallments */
    public function testAnInstallment(string $amount, string $message): void
    {
        $payment = (new MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde-test')->setNannyDisplayName('Garde test')->setMonth('2026-06');
        $due = (new MonthlyPaymentAdjustment())->setUser($this->user)->setNannySnapshotKey('garde-test')->setKind(MonthlyPaymentAdjustment::KIND_MANUAL)->setLabel('Depart')->setAmount(100)->setTargetPayment($payment);
        $other = $this->account('Second compte');
        $this->persist($payment, $due, $other);
        $page = $this->refused('/monthly-payment/show/' . $payment->getPublicId(), 'form[action$="/installments"]', [
            'amount' => $amount, 'paid_on' => '2026-06-12', 'mode' => 'cash', 'note' => 'Avance', 'report_to_bank' => '1',
            'bank_account' => $other->getPublicId(), 'bank_category' => $this->category->getPublicId(), 'bank_label' => 'Garde de juin', 'settle' => false,
        ], $message);
        self::assertStringContainsString('bank: true', (string) $page->attr('x-data'));
        self::assertSame(0, $this->manager->getRepository(MonthlyPaymentInstallment::class)->count([]));

        // Sans report dans la Banque, la case reste decochee.
        $page = $this->refused('/monthly-payment/show/' . $payment->getPublicId(), 'form[action$="/installments"]', ['amount' => '0', 'report_to_bank' => false], 'ne peut pas être nul');
        self::assertStringContainsString('bank: false', (string) $page->attr('x-data'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedInstallments(): iterable
    {
        yield 'illisible, refuse avant l\'ecriture' => ['douze', '« douze » n\'est pas un nombre'];
        yield 'nul, refuse pendant l\'ecriture' => ['0', 'ne peut pas être nul'];
    }

    public function testASavingsConversion(): void
    {
        $savings = $this->account('Livret', BankAccount::TYPE_SAVINGS);
        $operations = [];
        foreach ([10, 20] as $amount) {
            $operations[] = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setCategory($this->category)->setDate(new \DateTime('-3 days'))
                ->setEncryptedLabel($this->encrypt('Versement'))->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL);
        }
        $this->persist($savings, ...$operations);
        $url = '/bank/savings/convert?category=' . $this->category->getPublicId();
        $form = $this->client->request('GET', $url)->filter('main form[method="post"]')->form();
        $token = $form->get('_token')->getValue();
        $checked = static fn (Crawler $page): array => $page->filter('input[name="ids[]"][checked]')->each(static fn (Crawler $box): ?string => $box->attr('value'));

        // Un pret ne recoit pas d'epargne: les operations cochees et les options restent.
        $page = $this->client->request('POST', $url, ['_token' => $token, 'ids' => [$operations[1]->getPublicId()], 'target' => $this->loan()->getPublicId(), 'update_rules' => '1']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ne soit pas un prêt', $this->said($page));
        self::assertSame([$operations[1]->getPublicId()], $checked($page));
        self::assertCount(0, $page->filter('input[name="keep_balance"][checked]'));
        self::assertCount(1, $page->filter('input[name="update_rules"][checked]'));

        // Aucune operation cochee: le livret choisi reste.
        $page = $this->client->request('POST', $url, ['_token' => $token, 'target' => $savings->getPublicId(), 'keep_balance' => '1']);
        self::assertStringContainsString('Cochez au moins une opération', $this->said($page));
        self::assertSame($savings->getPublicId(), $page->filter('select[name="target"] option[selected]')->attr('value'));
        self::assertSame([], $checked($page));
        self::assertCount(1, $page->filter('input[name="keep_balance"][checked]'));
        self::assertCount(0, $page->filter('input[name="update_rules"][checked]'));
    }

    public function testAHouseholdMember(): void
    {
        $member = (new BankHouseholdMember())->setUser($this->user)->setName('Camille')->setSharePercent(50)->setIsCaredChild(true);
        $this->persist($member);
        $new = 'section > div > form[action$="/members"]';
        $edited = 'details form[action$="/members"]';
        $this->refused('/bank/household', $new, ['name' => 'Alix', 'color' => '#112233', 'share' => '140', 'cared_child' => '1'], 'entre 0 et 100');
        self::assertSame('Camille', $this->client->getCrawler()->filter($edited)->form()->get('name')->getValue(), 'Les autres formulaires ne changent pas.');
        self::assertCount(0, $this->client->getCrawler()->filter('details[open] form[action$="/members"]'));

        $this->refused('/bank/household', $edited, ['name' => 'Camille B', 'color' => '#445566', 'share' => '-3', 'cared_child' => false], 'entre 0 et 100');
        self::assertCount(1, $this->client->getCrawler()->filter('details[open] form[action$="/members"]'), 'La fiche refusée est ouverte.');
        self::assertSame('', $this->client->getCrawler()->filter($new)->form()->get('name')->getValue());
        self::assertSame(1, $this->manager->getRepository(BankHouseholdMember::class)->count([]));
    }

    public function testAnAlertSetting(): void
    {
        $loan = $this->loan();
        $second = $this->loan('Voiture');
        $this->persist((new BankAlertSetting())->setUser($this->user)->setTarget(BankAlertSetting::TARGET_LOAN, $loan->getPublicId())->setDelayDays(4)->setActive(true));
        $forms = $this->client->request('GET', '/bank/alerts')->filter('form[action$="/alerts/save"]');
        self::assertCount(3, $forms, 'General, individuel, ajout.');
        $send = function (int $index, array $body): Crawler {
            $form = $this->client->request('GET', '/bank/alerts')->filter('form[action$="/alerts/save"]')->eq($index);
            $fixed = [];
            foreach ($form->filter('input[type="hidden"]')->each(static fn (Crawler $input): array => [$input->attr('name'), $input->attr('value')]) as [$name, $value]) {
                $fixed[$name] = $value;
            }
            $page = $this->client->request('POST', '/bank/alerts/save', $body + $fixed);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Le délai doit être compris entre', $this->said($page));

            return $page->filter('form[action$="/alerts/save"]');
        };
        $state = static fn (Crawler $forms): array => $forms->each(static fn (Crawler $form): array => [$form->filter('input[name="delay"]')->attr('value'), $form->filter('input[name="active"][checked]')->count()]);
        $default = (string) BankAlertSetting::DEFAULT_DELAY_DAYS;

        self::assertSame([['900', 0], ['4', 1], [$default, 1]], $state($send(0, ['delay' => '900'])));
        self::assertSame([[$default, 1], ['901', 0], [$default, 1]], $state($send(1, ['delay' => '901'])));
        $page = $send(2, ['target_type' => 'loan', 'target_public_id' => $second->getPublicId(), 'delay' => '902']);
        self::assertSame([[$default, 1], ['4', 1], ['902', 0]], $state($page));
        self::assertStringContainsString("'loan'", (string) $page->eq(2)->attr('x-data'));
        self::assertSame($second->getPublicId(), $page->eq(2)->filter('select[name="target_public_id"] option[selected]')->attr('value'));
        self::assertSame(1, $this->manager->getRepository(BankAlertSetting::class)->count([]));
    }

    public function testAForecastHypothesis(): void
    {
        $from = (new \DateTimeImmutable('+2 months'))->format('Y-m-d');
        $form = $this->refused('/bank/forecast?months=18&spending=321', 'form[action$="/forecast/hypotheses"]', [
            'label' => 'Prime', 'direction' => 'income', 'amount' => '250,50', 'date' => $from, 'monthly' => '1', 'until' => (new \DateTimeImmutable('+1 month'))->format('Y-m-d'),
        ], 'doit suivre son début');
        self::assertStringContainsString('monthly: true', (string) $form->attr('x-data'));
        self::assertSame(['18', '321'], [$form->filter('input[name="keep_months"]')->attr('value'), $form->filter('input[name="keep_spending"]')->attr('value')], 'Les réglages de la page restent.');
        self::assertSame(0, $this->manager->getRepository(BankSimulation::class)->count([]));
    }

    public function testALoanStatement(): void
    {
        $loan = $this->loan();
        $other = $this->loan('Voiture');
        $form = 'form[action$="/loans/' . $loan->getPublicId() . '/recalibrate"]';
        $typed = ['capital' => '4321.5', 'date' => (new \DateTimeImmutable('+5 days'))->format('Y-m-d')];
        $this->refused('/bank/loans/' . $loan->getPublicId(), $form, $typed, 'dans le futur');
        self::assertCount(1, $this->client->getCrawler()->filter($form . ' input[name="return"][value="show"]'), 'La fiche du prêt, pas la liste.');

        $this->refused('/bank/loans', $form, $typed, 'dans le futur');
        $cards = $this->client->getCrawler()->filter('article[x-data*="recalibrate"]');
        self::assertCount(2, $cards);
        foreach ($cards as $node) {
            $card = new Crawler($node, $this->client->getCrawler()->getUri());
            self::assertStringContainsString($card->filter($form)->count() === 1 ? 'recalibrate: true' : 'recalibrate: false', (string) $card->attr('x-data'));
        }
        self::assertNotSame('4321.5', $this->client->getCrawler()->filter('form[action$="/loans/' . $other->getPublicId() . '/recalibrate"] input[name="capital"]')->attr('value'));
        $this->manager->clear();
        self::assertSame(5000.0, (float) $this->manager->getRepository(BankAccount::class)->find($loan->getId())?->getLoanReferenceCapital());
    }

    /**
     * Remplit le formulaire de la page, l'envoie, et verifie que la reponse le montre tel qu'il est parti.
     *
     * @param array<string, string|false> $typed false: case decochee
     */
    private function refused(string $url, string $selector, array $typed, string $message): Crawler
    {
        $form = $this->client->request('GET', $url)->filter($selector)->form();
        self::assertResponseIsSuccessful();
        $sent = $form->getPhpValues();
        foreach ($typed as $name => $value) {
            if ($value === false) {
                unset($sent[$name]);
            } else {
                $sent[$name] = $value;
            }
        }
        $page = $this->client->request('POST', $form->getUri(), $sent);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($message, $this->said($page));
        self::assertGreaterThan(0, $page->filter('nav [aria-current="page"]')->count(), 'Le menu désigne toujours la page.');
        $again = $page->filter($selector);
        self::assertCount(1, $again);
        $shown = $again->form()->getPhpValues();
        unset($sent['_token'], $shown['_token']);
        ksort($sent);
        ksort($shown);
        self::assertSame($sent, $shown);

        return $again;
    }

    private function said(Crawler $page): string
    {
        return implode(' ', array_merge([], ...array_values((array) json_decode((string) $page->filter('#flash-messages')->attr('data-flashes'), true))));
    }

    private function loan(string $name = 'Maison'): BankAccount
    {
        $loan = new BankAccount();
        static::getContainer()->get(BankAccountManager::class)->save($this->user, $loan, [
            'name' => $name, 'type' => BankAccount::TYPE_LOAN, 'loanDebitAccount' => $this->account, 'loanCategory' => $this->category, 'loanStart' => BankAccountType::START_STARTED,
            'loanInitialCapital' => 5000, 'loanReferenceCapital' => 5000, 'loanReferenceDate' => new \DateTimeImmutable('today'), 'loanMonthlyPayment' => 100, 'loanPaymentDay' => 5,
        ]);
        $this->manager->flush();

        return $loan;
    }

    private function account(string $name, string $type = BankAccount::TYPE_CURRENT): BankAccount
    {
        return (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt($name))->setType($type)->setInitialBalance(500)->setInitialBalanceDate(new \DateTime('-1 year'));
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
