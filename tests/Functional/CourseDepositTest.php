<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseDeposits;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use App\Tests\Support\DepositFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use App\Tests\Support\Readable;

/**
 * Consignes: le montant de « Dépenses », la proposition tiree des tickets et sa validation, les deux prix de la fiche,
 * et la reprise des anciens tickets (app:courses:repair-deposits).
 *
 * Tout est invente.
 */
final class CourseDepositTest extends WebTestCase
{
    private const PAGE = '/courses/complete/deposits';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private CatalogueFixture $catalogue;
    private DepositFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('consignes')->setEmail('consignes@example.test')->setEmailVerified(true)->setPassword('x');
        $this->entityManager->persist($this->user);
        $this->entityManager->flush();
        $encryption = $container->get(BankEncryptionService::class);
        $this->catalogue = new CatalogueFixture($this->entityManager, $encryption, $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $this->user);
        $this->fixture = new DepositFixture($this->entityManager, $encryption, $this->user, $this->catalogue);
        $this->client->loginUser($this->user);
    }

    public function testThePageOfSpendingSaysTheDepositsPaidAndHidesAZero(): void
    {
        $this->fixture->receipt($this->catalogue, [['LEERGUT', 1, -2.00, CourseReceiptLine::KIND_DEPOSIT]]);
        $page = $this->client->request('GET', '/courses/dashboard');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('dont consignes payées : 6,00 €', $page->filter('main, body')->text());

        $this->reload();
        foreach ($this->entityManager->getRepository(CourseReceipt::class)->findAll() as $receipt) {
            foreach ($receipt->getLines() as $line) {
                $line->setKind($line->getKind() === CourseReceiptLine::KIND_DEPOSIT ? CourseReceiptLine::KIND_ADJUSTMENT : $line->getKind());
            }
        }
        $this->entityManager->flush();
        self::assertStringNotContainsString('consignes payées', $this->client->request('GET', '/courses/dashboard')->filter('main, body')->text());
    }

    public function testADepositThatFollowsAnArticleInTheSameQuantityIsProposedNeverApplied(): void
    {
        $deposits = static::getContainer()->get(CourseDeposits::class);
        $found = array_map(static fn (array $one): float => $one['amount'], $deposits->proposals($this->user));
        // Le jus (3 consignes pour 1 bouteille) et l'eau (deux consignes de suite) ne sont pas proposes.
        self::assertSame([$this->fixture->articles['bouteille']->getId() => 0.25, $this->fixture->articles['pack']->getId() => 1.5], $found);
        self::assertNull($this->fixture->articles['bouteille']->getDepositAmount());

        $page = $this->client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $page->filter('[data-deposit-row]'));
        self::assertSame(['', ''], $page->filter('[data-deposit-row] input[type="text"]')->each(static fn ($field): string => (string) $field->attr('value')));
        self::assertStringContainsString('Consigne possible : 0,25 €', $page->filter('[data-deposit-row]')->first()->text());

        $form = $this->client->request('GET', '/courses/products/' . $this->fixture->articles['bouteille']->getPublicId() . '/edit');
        self::assertSame('', (string) $form->filter('input[name="course_product[deposit]"]')->attr('value'));
        self::assertStringContainsString('Consigne possible : 0,25 €', $form->filter('main, body')->text());
    }

    public function testComparerSaysTheDepositNextToThePriceAndComparesWithoutIt(): void
    {
        $bottle = $this->fixture->articles['bouteille'];
        $key = static::getContainer()->get(\App\Service\Course\CourseCatalog::class)->keyOf($bottle);
        $read = function () use ($key): array {
            $page = $this->client->request('GET', '/courses/analytics/compare', ['k' => [$key]], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
            self::assertResponseIsSuccessful();

            return [$page->filter('td > span.tabular-nums')->each(static fn ($cell): string => trim($cell->text())), $page->filter('[data-deposit]')->each(static fn ($cell): string => trim($cell->text()))];
        };
        [$prices, $deposits] = $read();
        self::assertNotSame([], $prices);
        self::assertSame([], $deposits);

        $this->reload();
        $this->fixture->articles['bouteille']->setDeposit(0.25);
        $this->entityManager->flush();
        [$after, $deposits] = $read();
        self::assertSame($prices, $after);
        self::assertSame(['+ consigne 0,25 €'], array_values(array_unique($deposits)));
    }

    public function testAValidatedDepositLeavesTheListAndSoDoesNoDeposit(): void
    {
        [$bottle, $pack] = [$this->fixture->articles['bouteille'], $this->fixture->articles['pack']];
        $token = (string) $this->client->request('GET', self::PAGE)->filter('form input[name="_token"]')->attr('value');
        $this->client->request('POST', self::PAGE, ['_token' => $token, 'rows' => [$bottle->getPublicId() => ['deposit' => '0,25'], $pack->getPublicId() => ['deposit' => 'beaucoup']]]);
        // La page revient avec la saisie refusee.
        self::assertResponseIsSuccessful();
        $page = $this->client->getCrawler();
        self::assertStringContainsString('1 consigne enregistrée', $this->flashes());
        self::assertStringContainsString('1 montant n\'a pas été compris', $this->flashes());
        self::assertStringContainsString('(« beaucoup »)', $this->flashes());
        self::assertSame('beaucoup', $page->filter('input[name="rows[' . $pack->getPublicId() . '][deposit]"]')->attr('value'));
        self::assertSame([$pack->getPublicId()], $page->filter('[data-deposit-row]')->each(static fn ($row): string => (string) $row->attr('data-deposit-row')));

        $this->client->request('POST', self::PAGE, ['_token' => $token, 'rows' => [$pack->getPublicId() => ['deposit' => '0']]]);
        self::assertStringContainsString('Aucune consigne à valider', $this->client->followRedirect()->text());
        $this->reload();
        [$bottle, $pack] = [$this->fixture->articles['bouteille'], $this->fixture->articles['pack']];
        self::assertSame([0.25, true, 0.0, true], [$bottle->getDepositAmount(), $bottle->isDepositByUser(), $pack->getDepositAmount(), $pack->isDepositByUser()]);
        // Un nouvel achat ne la propose pas de nouveau.
        $this->fixture->receipt($this->catalogue, [['COLA PACK 6X50CL', 1, 3.60, 'pack'], ['PFAND', 6, 1.50, CourseReceiptLine::KIND_DEPOSIT]]);
        self::assertSame([], static::getContainer()->get(CourseDeposits::class)->proposals($this->user));

        $this->client->request('POST', self::PAGE, ['_token' => 'faux', 'rows' => [$pack->getPublicId() => ['deposit' => '1']]]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testNobodyWritesTheDepositOfAnotherAccount(): void
    {
        $other = (new User())->setUsername('voisin')->setEmail('voisin@example.test')->setEmailVerified(true)->setPassword('x');
        $this->entityManager->persist($other);
        $this->entityManager->flush();
        $token = (string) $this->client->request('GET', self::PAGE)->filter('form input[name="_token"]')->attr('value');
        $mine = $this->fixture->articles['bouteille'];
        $this->client->loginUser($other);
        $page = $this->client->request('GET', self::PAGE);
        self::assertCount(0, $page->filter('[data-deposit-row]'));
        $this->client->request('POST', self::PAGE, ['_token' => $token, 'rows' => [$mine->getPublicId() => ['deposit' => '9']]]);
        $this->reload();
        self::assertNull($this->fixture->articles['bouteille']->getDepositAmount());
    }

    public function testTheArticleFormKeepsAndRemovesTheDeposit(): void
    {
        $bottle = $this->fixture->articles['bouteille'];
        $url = '/courses/products/' . $bottle->getPublicId() . '/edit';
        $save = function (string $amount) use ($url): void {
            $form = $this->client->request('GET', $url)->selectButton('Enregistrer')->form();
            $form['course_product[deposit]'] = $amount;
            $this->client->submit($form);
            if ($amount !== '-1') {
                self::assertResponseRedirects(null, null, implode(' ', $this->client->getCrawler()->filter('.text-rose-700, .form-error, li')->each(static fn ($row): string => $row->text())));
            }
            $this->reload();
        };
        $save('-1');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('ne peut pas être négative', (string) $this->client->getResponse()->getContent());
        $save('0');
        $bottle = $this->fixture->articles['bouteille'];
        self::assertSame([0.0, true], [$bottle->getDepositAmount(), $bottle->isDepositByUser()]);
        $save('');
        $bottle = $this->fixture->articles['bouteille'];
        self::assertSame([null, false], [$bottle->getDepositAmount(), $bottle->isDepositByUser()]);
        self::assertArrayHasKey($bottle->getId(), static::getContainer()->get(CourseDeposits::class)->proposals($this->user));
    }

    public function testTheCardShowsBothPricesAndComparesWithoutTheDeposit(): void
    {
        $card = '/courses/card/g' . $this->fixture->articles['bouteille']->getGroup()?->getPublicId();
        self::assertCount(0, $this->client->request('GET', $card)->filter('[data-with-deposit]'));
        $this->reload();
        $this->fixture->articles['bouteille']->setDeposit(0.25);
        $this->fixture->articles['pack']->setDeposit(1.5);
        $this->entityManager->flush();
        $page = $this->client->request('GET', $card);
        self::assertResponseIsSuccessful();
        // La bouteille: 1,00 € le litre, 1,25 € avec sa consigne. Le pack: 3,60 € les 3 l, 5,10 € avec ses six
        // consignes.
        self::assertSame('1,25 € / l consigne comprise', $page->filter('[data-with-deposit]')->text());
        self::assertStringContainsString('1,00 € / l', $page->filter('[data-with-deposit]')->closest('div')->text());
        $articles = $page->filter('[data-deposit]')->each(static fn ($row): string => $row->text());
        sort($articles);
        self::assertSame(['Consigne : 0,25 € · dernier prix connu : 1,00 € / l hors consigne, 1,25 € / l consigne comprise', 'Consigne : 1,50 € · dernier prix connu : 1,20 € / l hors consigne, 1,70 € / l consigne comprise'], $articles);
        $observations = $this->entityManager->getRepository(CoursePriceObservation::class)->findBy(['product' => $this->fixture->articles['bouteille']]);
        self::assertSame([1.0], array_map(static fn (CoursePriceObservation $one): float => (float) $one->getUnitPrice(), $observations), 'Le relevé des prix reste hors consigne.');
    }

    public function testMergedArticlesKeepTheDepositThatWasSaid(): void
    {
        [$kept, $gone] = [$this->fixture->articles['eau'], $this->fixture->articles['jus']];
        $gone->setDeposit(0.15);
        $this->entityManager->flush();
        static::getContainer()->get(CourseProductManager::class)->merge($this->user, $gone, $kept);
        self::assertSame([0.15, true], [$kept->getDepositAmount(), $kept->isDepositByUser()]);
    }

    public function testTheRepairTurnsOnlyCertainLabelsAndNeverTouchesAmounts(): void
    {
        $article = $this->article('Pfand');
        $this->fixture->articles['pfand'] = $article;
        $receipt = $this->fixture->receipt($this->catalogue, [['COLA 1L', 1, 1.00, 'bouteille'], ['PFAND', 1, 0.25, 'pfand'], ['EINWEGPFAND', 1, 0.25, CourseReceiptLine::KIND_ADJUSTMENT], ['COLA PFAND', 1, 1.10, 'jus']]);
        $prices = fn (): int => count($this->entityManager->getRepository(CoursePriceObservation::class)->findBy(['product' => $article]));
        self::assertSame(1, $prices());

        $text = $this->repair(['--dry-run' => true]);
        self::assertStringContainsString('Deviendraient des consignes : 2 ligne(s) sur 1 ticket(s)', $text);
        self::assertStringContainsString('Rien n\'a été écrit', $text);
        self::assertStringContainsString('« COLA PFAND », 1,10 €', $text);
        self::assertStringContainsString('« Pfand » (article n° ' . $article->getId() . ')', $text);
        self::assertSame('product,product,adjustment,product', $this->kinds($receipt));

        self::assertStringContainsString('Devenues des consignes : 2 ligne(s) sur 1 ticket(s)', $this->repair([]));
        self::assertSame('product,deposit,deposit,product', $this->kinds($receipt));
        $lines = $receipt->getLines()->toArray();
        self::assertNull($lines[1]->getProduct());
        self::assertSame('Boissons', $lines[2]->getCategory()?->getName());
        self::assertSame([2.6, 1.0, 0.25, 0.25, 1.1], [$receipt->getTotalAmount(), ...array_map(static fn (CourseReceiptLine $line): float => $line->getPaidAmount(), $lines)]);
        self::assertSame(0, $prices(), 'La consigne n\'est plus un prix d\'article.');
        self::assertStringContainsString('Devenues des consignes : 0 ligne(s)', $this->repair(['--user' => 'consignes']));
        self::assertStringContainsString('Compte introuvable', $this->repair(['--user' => 'personne']));
    }

    public function testTheRepairLeavesReceiptsThatTheBankHolds(): void
    {
        $this->fixture->articles['pfand'] = $this->article('Pfand');
        $row = [['COLA 1L', 1, 1.00, 'bouteille'], ['PFAND', 1, 0.25, 'pfand']];
        $verified = $this->fixture->receipt($this->catalogue, $row);
        $this->pay($verified)->markVerified();
        $free = $this->fixture->receipt($this->catalogue, $row);
        $this->pay($free);
        // Un ajustement sans famille est reparti sur tout le ticket: lui en donner une deplacerait de l'argent dans la
        // Banque.
        $drugs = Readable::one($this->entityManager->getRepository(\App\Entity\CourseCategory::class), 'name', 'Boissons', ['user' => $this->user]);
        $moving = $this->fixture->receipt($this->catalogue, [['COLA 1L', 1, 1.00, 'bouteille'], ['PILES', 1, 1.00, 'jus'], ['PFAND', 1, 1.00, CourseReceiptLine::KIND_ADJUSTMENT]]);
        $elsewhere = (new \App\Entity\BankCategory())->setUser($this->user)->setName('Maison')->setType(\App\Entity\BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($elsewhere);
        $family = Readable::one($this->entityManager->getRepository(\App\Entity\CourseCategory::class), 'name', 'Autres', ['user' => $this->user]);
        self::assertNotNull($family);
        self::assertNotNull($drugs);
        $family->setParentCategory($elsewhere);
        $moving->getLines()->toArray()[1]->setCategory($family);
        $this->pay($moving);
        $this->entityManager->flush();

        $text = $this->repair([]);
        self::assertStringContainsString('Tickets NON touchés, à cause de la Banque (2)', $text);
        self::assertStringContainsString('rapproché d\'une opération vérifiée de la Banque', $text);
        self::assertStringContainsString('sa répartition entre les catégories de la Banque changerait', $text);
        self::assertSame(['product,product', 'product,deposit', 'product,product,adjustment'], array_map($this->kinds(...), [$verified, $free, $moving]));
    }

    /** Entre deux pages, l'application oublie ses objets: ceux du test se relisent. */
    private function reload(): void
    {
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->clear();
        $this->user = $this->entityManager->find(User::class, $this->user->getId()) ?? throw new \LogicException('Compte absent.');
        foreach ($this->fixture->articles as $key => $article) {
            $this->fixture->articles[$key] = $this->entityManager->find(CourseProduct::class, $article->getId()) ?? throw new \LogicException('Article absent.');
        }
        $this->fixture->user = $this->user;
        $this->fixture->manager = $this->entityManager;
        foreach ($this->catalogue->stores as $key => $store) {
            $this->catalogue->stores[$key] = $this->entityManager->find(\App\Entity\CourseStore::class, $store->getId()) ?? throw new \LogicException('Magasin absent.');
        }
    }

    /** Les messages que la page montre apres un enregistrement. */
    private function flashes(): string
    {
        $flashes = json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true);

        return implode(' ', array_merge(...array_values((array) $flashes)));
    }

    private function article(string $name): CourseProduct
    {
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $article = (new CourseProduct())->setUser($this->user)->setEncryptedName((string) $encryption->encrypt($name))->setCategory($this->fixture->articles['bouteille']->getCategory())->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->entityManager->persist($article);
        $this->entityManager->flush();

        return $article;
    }

    private function pay(CourseReceipt $receipt): BankTransaction
    {
        $secret = static::getContainer()->get(BankEncryptionService::class);
        $account = $this->entityManager->getRepository(BankAccount::class)->findOneBy(['user' => $this->user]);
        if ($account === null) {
            $account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) $secret->encrypt('Compte'));
            $this->entityManager->persist($account);
        }
        $transaction = (new BankTransaction())->setUser($this->user)->setAccount($account)->setDate(new \DateTime('today'))->setSignedAmount(-$receipt->getTotalAmount())->setEncryptedLabel((string) $secret->encrypt('CB COURSES'));
        $this->entityManager->persist($transaction);
        $receipt->addPayment((new CourseReceiptPayment())->setUser($this->user)->setKind(CourseParsedPayment::KIND_CARD)->setAmount($receipt->getTotalAmount())->setAccount($account)->setBankTransaction($transaction));
        $this->entityManager->flush();

        return $transaction;
    }

    private function kinds(CourseReceipt $receipt): string
    {
        return implode(',', $receipt->getLines()->map(static fn (CourseReceiptLine $line): string => $line->getKind())->toArray());
    }

    /** @param array<string, mixed> $options */
    private function repair(array $options): string
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:courses:repair-deposits'));
        $tester->execute($options);

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
