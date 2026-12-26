<?php

namespace App\Tests\Functional;

use App\Entity\BankBudget;
use App\Entity\BankCategory;
use App\Entity\CourseBudget;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\BankPayPeriods;
use App\Service\BankStatisticsService;
use App\Service\Course\CourseBudgetStatus;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseStatisticsService;
use App\Tests\Support\BudgetFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * « Budget courses »: reglages, ecran Depenses, Accueil, pastille et menu, donnees de « Mes courses », comptes separes.
 */
final class CourseBudgetPagesTest extends WebTestCase
{
    private const GROCERY = 'Épicerie salée';
    private const HYGIENE = 'Hygiène & Beauté';

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BudgetFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = $this->account('budget');
        $this->fixture = new BudgetFixture($this->manager, static::getContainer()->get(BankEncryptionService::class), $this->user);
        // Dans la periode: 100 € moins 10 € de remise sans famille (75 / 15), et 30 €; juste avant: 300 €.
        $this->fixture->receipt(5, [self::GROCERY => 83.33, self::HYGIENE => 16.67, '' => -10]);
        $this->fixture->receipt(20, [self::GROCERY => 30]);
        $this->fixture->receipt(21, [self::GROCERY => 300]);
        $this->fixture->receipt(115, [self::GROCERY => 1]);
        $this->fixture->receipt(2, [self::GROCERY => 84.10], false);
        $this->manager->flush();
        $this->client->loginUser($this->user);
    }

    public function testNothingIsShownWithoutATargetExceptTheInvitation(): void
    {
        $page = $this->client->request('GET', '/courses/dashboard');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Fixez un objectif de dépenses par période de paie', $page->filter('#budget-courses')->text());
        self::assertCount(0, $page->filter('[data-budget-periods], [data-budget-left]'));
        self::assertCount(0, $this->client->request('GET', '/')->filter('[data-home-course-budget]'));
        $courses = $this->client->request('GET', '/courses');
        self::assertCount(0, $courses->filter('[data-budget-pill]'));
        self::assertNull(self::config($courses)['budget']);
        // Reglages: aucun montant propose, toutes les familles comptees.
        $form = $this->client->request('GET', '/courses/settings')->filter('#budget-courses');
        self::assertSame('', $form->filter('[name="amount"]')->attr('value'));
        self::assertCount($form->filter('[name="counted[]"]')->count(), $form->filter('[name="counted[]"][checked]'));
        self::assertGreaterThan(3, $form->filter('[name="counted[]"]')->count());
    }

    public function testAllFamiliesCountedEqualsTheSpendingOfThePeriod(): void
    {
        $this->save(['amount' => '600']);
        $page = $this->client->request('GET', '/courses/dashboard');
        $budget = $page->filter('#budget-courses')->text();
        self::assertStringContainsString('Reste 480,00 €', $budget);
        self::assertStringContainsString('120,00 € dépensés sur un objectif de 600,00 €', $budget);
        self::assertStringContainsString('120,00 €', $page->filter('p.text-2xl')->eq(1)->text());
        self::assertStringContainsString('1 ticket à relire n\'est pas compté (total lu : 84,10 €)', $budget);
        self::assertStringNotContainsString('Hors budget', $budget);
        // 301 € en 90 jours, 9 jours restants: 30 €.
        self::assertStringContainsString('environ 150 € = 120 € dépensés + 30 € d\'habitude sur les 9 jours restants', $budget);
        self::assertStringContainsString('reste 480,00 € sur 600,00 €', $this->client->request('GET', '/')->filter('[data-home-course-budget]')->text());
        self::assertCount(0, $this->client->request('GET', '/courses')->filter('[data-budget-pill]'));
    }

    public function testExcludedFamiliesFamilyTargetsAndSignals(): void
    {
        $this->save(['amount' => '100', 'without' => [self::HYGIENE], 'amounts' => [self::GROCERY => '120,50', self::HYGIENE => '5']]);
        self::assertStringContainsString('(120,50 €) est plus grande que l\'objectif global', $this->flashes());
        self::assertStringContainsString('Montant non gardé, car la famille n\'est pas comptée : ' . self::HYGIENE, $this->flashes());
        $page = $this->client->request('GET', '/courses/dashboard');
        $budget = $page->filter('#budget-courses')->text();
        // 83,33 - 8,33 + 30 en epicerie; 16,67 - 1,67 hors budget.
        self::assertStringContainsString('Objectif dépassé de 5,00 €', $budget);
        self::assertStringContainsString('Hors budget : 15,00 €', $budget);
        self::assertStringContainsString('105,00 € sur 120,50 €', $page->filter('[data-budget-families]')->text());
        self::assertStringContainsString('120,00 €', $page->filter('p.text-2xl')->eq(1)->text());
        self::assertCount(1, $page->filter('[data-budget-sum]'));

        self::assertStringContainsString('Objectif dépassé de 5 €', $this->client->request('GET', '/')->filter('body')->text());
        $courses = $this->client->request('GET', '/courses');
        // L'epicerie aussi: 105 + 30 > 120,50.
        self::assertStringContainsString('Budget : objectif dépassé de 5 €', preg_replace('/\s+/', ' ', $courses->filter('[data-budget-pill]')->text()));
        self::assertGreaterThan(0, $courses->filter('.app-nav-badge')->reduce(static fn (Crawler $badge): bool => trim($badge->text()) === '2')->count());
        self::assertEquals([100, 105], [self::config($courses)['budget']['target'], self::config($courses)['budget']['spent']]);
        self::assertSame([$this->fixture->family(self::HYGIENE)->getPublicId()], self::config($courses)['budget']['excluded']);
    }

    public function testTheListStateCarriesTheBudget(): void
    {
        $this->save(['amount' => '600']);
        $list = (new CourseShoppingList())->setUser($this->manager->find(User::class, $this->user->getId()))->setName('Courses');
        $this->manager->persist($list);
        $this->manager->flush();
        $this->client->request('GET', '/courses/shop/lists/' . $list->getPublicId() . '/state');
        self::assertResponseIsSuccessful();
        $budget = json_decode((string) $this->client->getResponse()->getContent(), true)['budget'];
        self::assertEquals([600, 120, date('Y-m-d'), date('Y-m-d', strtotime('today +9 days'))], [$budget['target'], $budget['spent'], $budget['day'], $budget['end']]);
    }

    public function testAPastPeriodKeepsItsOwnTarget(): void
    {
        $key = static::getContainer()->get(BankPayPeriods::class)->forDate($this->user, new \DateTimeImmutable('today'))['key'];
        $previous = BankPayPeriods::shift($key, -1);
        $this->manager->persist((new CourseBudget($this->user, $previous))->change(25000, [], []));
        $this->manager->flush();
        $this->save(['amount' => '600']);
        self::assertCount(2, $this->manager->getRepository(CourseBudget::class)->findAll());
        $this->save(['amount' => '650']);
        self::assertCount(2, $this->manager->getRepository(CourseBudget::class)->findAll());

        $page = $this->client->request('GET', '/courses/dashboard');
        $page = $this->client->click($page->filter('[data-budget-periods]')->selectLink('Période précédente')->link());
        self::assertStringContainsString('Objectif dépassé de 50,00 €', $page->filter('[data-budget-left]')->text());
        self::assertStringContainsString('300,00 €', $page->filter('p.text-2xl')->eq(1)->text());
        self::assertCount(0, $page->filter('[data-budget-estimate]'));
        $page = $this->client->click($page->filter('[data-budget-periods]')->selectLink('Période précédente')->link());
        self::assertStringContainsString('Aucun objectif n\'était fixé pour cette période.', $page->filter('#budget-courses')->text());
        // Une cle illisible ou a venir: la periode en cours.
        foreach (['n%27importe', BankPayPeriods::shift($key, 5)] as $odd) {
            self::assertStringContainsString('Reste 530,00 €', $this->client->request('GET', '/courses/dashboard?periode=' . $odd)->filter('[data-budget-left]')->text());
        }

        // Retire: plus rien pour la periode en cours, l'ancienne garde le sien.
        $this->save(['amount' => '']);
        self::assertStringContainsString('Fixez un objectif', $this->client->request('GET', '/courses/dashboard')->filter('#budget-courses')->text());
        self::assertStringContainsString('dépassé de 50,00 €', $this->client->request('GET', '/courses/dashboard?periode=' . $previous)->filter('[data-budget-left]')->text());
    }

    public function testRefusedInputsComeBackAndNothingIsSaved(): void
    {
        foreach ([['amount' => 'abc'], ['amount' => '0'], ['amount' => '', 'amounts' => [self::GROCERY => '50']], ['amount' => '100', 'without' => 'all']] as $input) {
            $this->save($input);
            self::assertStringContainsString('Rien n\'a été enregistré.', $this->flashes());
            self::assertSame($input['amount'], $this->client->getCrawler()->filter('#budget-courses [name="amount"]')->attr('value'));
        }
        self::assertCount(0, $this->manager->getRepository(CourseBudget::class)->findAll());
    }

    public function testCsrfAndOwnership(): void
    {
        $other = $this->account('voisin');
        $this->client->request('POST', '/courses/settings/budget', ['amount' => '600']);
        self::assertResponseStatusCodeSame(403);
        $this->save(['amount' => '100']);
        $mine = $this->fixture->family(self::GROCERY)->getPublicId();

        $this->client->loginUser($other);
        self::assertStringContainsString('Fixez un objectif', $this->client->request('GET', '/courses/dashboard')->filter('#budget-courses')->text());
        $form = $this->client->request('GET', '/courses/settings')->filter('#budget-courses form')->form();
        $values = $form->getPhpValues();
        $values['amount'] = '50';
        $values['counted'][] = $mine;
        $values['amounts'][$mine] = '10';
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();
        $this->manager->clear();
        $budgets = $this->manager->getRepository(CourseBudget::class)->findAll();
        self::assertCount(2, $budgets);
        foreach ($budgets as $budget) {
            self::assertSame($budget->getUser()->getUsername() === 'voisin' ? 5000 : 10000, $budget->getAmountCents());
            self::assertSame([], $budget->getFamilyAmounts());
        }
    }

    public function testABankBudgetOnTheSameFamiliesIsExplained(): void
    {
        $this->save(['amount' => '600']);
        self::assertCount(0, $this->client->request('GET', '/courses/dashboard')->filter('[data-budget-bank]'));
        $user = $this->manager->find(User::class, $this->user->getId());
        $food = $this->manager->getRepository(BankCategory::class)->findOneBy(['user' => $user, 'name' => 'Alimentation']);
        $this->manager->persist((new BankBudget())->setUser($user)->setCategory($food)->setAmount(400)->setPeriodStart(new \DateTime('first day of this month'))->setPeriodEnd(new \DateTime('last day of this month')));
        $this->manager->flush();
        self::assertStringContainsString('« Alimentation »', $this->client->request('GET', '/courses/dashboard')->filter('[data-budget-bank]')->text());
    }

    public function testThePeriodIsTheSameEverywhereAroundAnEarlySalary(): void
    {
        $today = new \DateTimeImmutable('today');
        $container = static::getContainer();
        $period = $container->get(BankPayPeriods::class)->forDate($this->user, $today);
        self::assertSame([$today->modify('-20 days')->format('Y-m-d'), $today->modify('+9 days')->format('Y-m-d')], [$period['start']->format('Y-m-d'), $period['end']->format('Y-m-d')]);
        $bank = $container->get(BankStatisticsService::class);
        self::assertSame($period['start']->format('Y-m-d'), $bank->previousSalaryDate($this->user, $today)?->format('Y-m-d'));
        self::assertSame($period['end']->format('Y-m-d'), $bank->nextSalaryDate($this->user, $today)?->modify('-1 day')->format('Y-m-d'));
        $dashboard = $container->get(CourseStatisticsService::class)->dashboard($this->user);
        self::assertSame($period['key'], $dashboard['periodKey']);
        self::assertSame(120.0, $dashboard['periodSpend']);
        self::assertNull($container->get(CourseBudgetStatus::class)->status($this->user));
    }

    /** @param array{amount: string, without?: list<string>|string, amounts?: array<string, string>} $input */
    private function save(array $input): void
    {
        $form = $this->client->request('GET', '/courses/settings')->filter('#budget-courses form')->form();
        $values = $form->getPhpValues();
        $values['amount'] = $input['amount'];
        $without = $input['without'] ?? [];
        $values['counted'] = $without === 'all' ? [] : array_values(array_diff($values['counted'], array_map(fn (string $name): string => $this->fixture->family($name)->getPublicId(), (array) $without)));
        foreach ($input['amounts'] ?? [] as $name => $amount) {
            $values['amounts'][$this->fixture->family($name)->getPublicId()] = $amount;
        }
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();
        $this->client->followRedirect();
    }

    private function flashes(): string
    {
        $flashes = json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true, 512, \JSON_THROW_ON_ERROR);

        return implode("\n", array_merge(...array_values($flashes)));
    }

    private function account(string $name): User
    {
        $user = (new User())->setUsername($name)->setPassword('test-password')->setEmail($name . '@example.test')->setEmailVerified(true);
        $this->manager->persist($user);
        $this->manager->persist(BudgetFixture::bankCategory($user));
        $this->manager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);
        $this->manager->flush();

        return $user;
    }

    /** @return array<string, mixed> */
    private static function config(Crawler $page): array
    {
        return json_decode($page->filter('#course-shop-config')->text(null, false), true, 512, \JSON_THROW_ON_ERROR);
    }
}
