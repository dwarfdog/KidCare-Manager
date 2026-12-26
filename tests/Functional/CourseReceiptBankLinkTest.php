<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankAttachment;
use App\Entity\BankCategory;
use App\Entity\BankCategoryRule;
use App\Entity\BankHouseholdMember;
use App\Entity\BankTransaction;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankAttachmentManager;
use App\Service\BankCategoryRuleMatcher;
use App\Service\BankChoiceProvider;
use App\Service\BankEncryptionService;
use App\Service\BankIncomingService;
use App\Service\BankLoanManager;
use App\Service\BankTransactionManager;
use App\Service\BankTransferManager;
use App\Service\Course\CourseBankBridge;
use App\Service\Course\CourseBankCategoryMissing;
use App\Service\Course\CourseBankDistribution;
use App\Service\Course\CourseBankFallback;
use App\Service\Course\CourseBankMatcher;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\CourseReceiptAutoConfirmer;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\Course\CourseStoreManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Lien entre un ticket et son operation de la Banque: categorie du reste d'une operation, virement interne, ticket
 * partenaire archive, categorie de la Banque d'une famille modifiee, listes de categories.
 */
final class CourseReceiptBankLinkTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;
    private CourseStore $store;
    /** @var array<string, BankCategory> */
    private array $bank = [];
    /** @var array<string, CourseCategory> */
    private array $families = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('prudence')->setPassword('test-password')->setEmail('prudence@example.test')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Compte courant'))->setType(BankAccount::TYPE_CURRENT);
        $this->store = (new CourseStore())->setUser($this->user)->setEncryptedName($this->secret('Marché Exemple'))->setChain('Exemple')->setCountry('FR');
        foreach ([$this->user, $this->account, $this->store] as $entity) {
            $this->manager->persist($entity);
        }
        foreach (['Alimentation', 'Maison', 'Loisirs'] as $name) {
            $this->bank[$name] = (new BankCategory())->setUser($this->user)->setName($name)->setType(BankCategory::TYPE_EXPENSE);
            $this->families[$name] = (new CourseCategory())->setUser($this->user)->setName('Famille ' . $name)->setParentCategory($this->bank[$name]);
            $this->manager->persist($this->bank[$name]);
            $this->manager->persist($this->families[$name]);
        }
        $this->manager->flush();
    }

    /** Une commande laisse le ticket qu'un autre processus a regle apres le debut de sa liste. */
    public function testACommandLeavesAReceiptSettledElsewhereMeanwhile(): void
    {
        foreach (['app:courses:confirm-sure' => [CourseReceipt::STATUS_PENDING_REVIEW, 'confirmé, archivé ou en cours de lecture entre-temps, laissé.'], 'app:courses:read' => [CourseReceipt::STATUS_PROCESSING, 'lu ou archivé entre-temps, laissé.']] as $command => [$status, $message]) {
            $first = $this->pending([['PAIN', 2.0, 'Alimentation', null]])->setStatus($status);
            $second = $this->pending([['SEL', 3.0, 'Alimentation', null]])->setStatus($status);
            $this->manager->flush();
            $listener = new class((int) $second->getId()) {
                public bool $done = false;

                public function __construct(private readonly int $id)
                {
                }

                public function postFlush(\Doctrine\ORM\Event\PostFlushEventArgs $event): void
                {
                    if (!$this->done) {
                        $this->done = true;
                        $event->getObjectManager()->getConnection()->executeStatement('UPDATE course_receipt SET status = ?, total_amount = 77 WHERE id = ?', [CourseReceipt::STATUS_CONFIRMED, $this->id]);
                    }
                }
            };
            $this->manager->getEventManager()->addEventListener(Events::postFlush, $listener);
            $tester = new CommandTester((new Application(self::$kernel))->find($command));
            $tester->execute([]);
            $this->manager->getEventManager()->removeEventListener(Events::postFlush, $listener);
            self::assertTrue($listener->done);
            self::assertStringContainsString(sprintf('Ticket %s : %s', $second->getPublicId(), $message), (string) preg_replace('/\s+/u', ' ', $tester->getDisplay()), $command);
            $second = $this->reload($second);
            self::assertSame([CourseReceipt::STATUS_CONFIRMED, 77.0, 1], [$second->getStatus(), $second->getTotalAmount(), $second->getLines()->count()], $command);
            $this->refreshFixture();
        }
    }

    /** Operation sans categorie: le reste prend la categorie par defaut, une correction identique ne change rien. */
    public function testTheRestOfAnUnfiledOperationIsNotGivenToAFamily(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $operation = $this->expense(50);
        $receipt = $this->pending([['BROSSE', 30.0, 'Maison', $brush]]);
        $this->pending([['PAIN', 20.0, 'Alimentation', null]]);
        $rows = [$this->row('BROSSE', 30.0, 'Maison', $brush)];
        $this->confirm($receipt, $rows, 30.0, $operation);
        self::assertSame(['Alimentation' => 20.0, 'Maison' => 30.0], $this->splits($operation));
        self::assertNull($this->difference($operation, $receipt), 'La répartition vient d\'être écrite.');
        $this->confirm($receipt, $rows, 30.0, $operation);
        self::assertSame(['Alimentation' => 20.0, 'Maison' => 30.0], $this->splits($operation));
    }

    /** Le reste d'une operation n'est demande qu'une fois, et n'est pas annonce comme une part du ticket. */
    public function testTheRestOfASharedOperationIsAskedOnceAndNamed(): void
    {
        $sport = (new BankCategory())->setUser($this->user)->setName('Sport')->setType(BankCategory::TYPE_EXPENSE);
        $this->manager->persist($sport);
        $brush = $this->article('BROSSE', 'Maison');
        $operation = $this->expense(100)->setCategory($sport);
        $sport->archive();
        $this->manager->flush();
        $rows = [$this->row('BROSSE', 30.0, 'Maison', $brush)];
        $first = $this->pending([['BROSSE', 30.0, 'Maison', $brush]]);
        $second = $this->pending([['BROSSE', 20.0, 'Maison', $brush]]);
        $this->pending([['PAIN', 50.0, 'Alimentation', null]]);
        try {
            $this->confirm($first, $rows, 30.0, $operation);
            self::fail('La catégorie du reste est demandée.');
        } catch (CourseBankCategoryMissing $exception) {
            self::assertSame([70.0, 70.0], [$exception->amount, $exception->rest]);
            self::assertStringNotContainsString('70,00 € de ce ticket', $exception->getMessage());
        }
        $first = $this->reload($first);
        $this->refreshFixture();
        $operation = $this->manager->find(BankTransaction::class, $operation->getId());
        $brush = $this->manager->find(CourseProduct::class, $brush->getId());
        $this->confirm($first, [$this->row('BROSSE', 30.0, 'Maison', $brush)], 30.0, $operation, bankCategory: 'Loisirs');
        $second = $this->manager->find(CourseReceipt::class, $second->getId());
        $this->confirm($second, [$this->row('BROSSE', 20.0, 'Maison', $brush)], 20.0, $operation);
        self::assertSame(['Loisirs' => 50.0, 'Maison' => 50.0], $this->splits($operation));
    }

    /** Une operation qui paie un ticket ne devient pas un virement; la repartition n'ecrit jamais dans un virement. */
    public function testAnOperationWithAReceiptIsNotConvertedToATransfer(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $receipt = $this->confirmed([['BROSSE', 18.0, 'Maison', $brush]], $this->expense(18));
        $operation = $this->operation($receipt);
        $savings = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Livret'))->setType(BankAccount::TYPE_SAVINGS);
        $this->manager->persist($savings);
        $this->manager->flush();
        $transfers = static::getContainer()->get(BankTransferManager::class);
        try {
            $transfers->convertToTransfer($this->user, $operation, $savings);
            self::fail('Le ticket doit être détaché d\'abord.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('elle paie le ticket du 07/11/2026 (18,00 € payés par cette opération). Détachez d\'abord ce ticket', $exception->getMessage());
        }
        self::assertFalse($operation->isTransfer());

        // Virement auquel un ticket est deja rattache.
        $payment = $receipt->getPayments()->first();
        $payment->setBankTransaction(null);
        $this->manager->flush();
        $transfers->convertToTransfer($this->user, $operation, $savings);
        $payment->setBankTransaction($operation);
        $this->families['Maison']->setParentCategory($this->bank['Loisirs']);
        $this->manager->flush();
        $category = $operation->getCategory();
        $splits = $this->splits($operation);
        $distribution = static::getContainer()->get(CourseBankDistribution::class);
        self::assertNull($this->difference($operation, $receipt));
        self::assertSame(0, $distribution->reapplyCategories($this->user, $receipt, [])['done']);
        $this->manager->flush();
        self::assertSame([$category, $splits], [$operation->getCategory(), $this->splits($operation)]);
    }

    /** Part d'une operation dont l'autre ticket est archive: corrigeable tant que le montant paye reste le meme. */
    public function testAPartOfAnOperationStaysCorrectableAfterThePartnerIsArchived(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $operation = $this->expense(50);
        $kept = $this->pending([['PAIN', 30.0, 'Alimentation', $bread]]);
        $partner = $this->pending([['BROSSE', 20.0, 'Maison', $brush]]);
        $this->confirm($kept, [$this->row('PAIN', 30.0, 'Alimentation', $bread)], 30.0, $operation, bankCategory: 'Loisirs');
        $this->confirm($partner, [$this->row('BROSSE', 20.0, 'Maison', $brush)], 20.0, $operation);
        static::getContainer()->get(CourseReceiptReviewService::class)->archive($this->user, $partner);
        $this->manager->flush();
        $this->confirm($kept, [$this->row('PAIN COMPLET', 30.0, 'Maison', $bread)], 30.0, $operation);
        self::assertSame([50.0, $operation], [$operation->getAbsoluteAmount(), $this->operation($kept)]);
        self::assertSame(30.0, $this->splits($operation)['Maison'] ?? null);

        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $kept->getPublicId();
        $this->client->request('GET', $url . '/edit');
        self::assertResponseIsSuccessful();
        $before = $this->splits($operation);
        try {
            $this->confirm($kept, [$this->row('PAIN', 25.0, 'Alimentation', $bread)], 25.0, $operation);
            self::fail('Un montant payé différent est refusé.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('ce ticket porte 30,00 € d\'une opération de la Banque de 50,00 €, qui garde son montant ; cette part ne peut pas passer à 25,00 €. Trois possibilités', $exception->getMessage());
        }
        $this->manager->clear();
        self::assertSame($before, $this->splits($this->manager->find(BankTransaction::class, $operation->getId())));
    }

    /** Changer la categorie de la Banque d'une famille demande si les repartitions sont a refaire. */
    public function testChangingTheBankCategoryOfAFamilyAsksAboutTheConfirmedReceipts(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $free = $this->confirmed([['BROSSE', 10.0, 'Maison', $brush]]);
        $verified = $this->confirmed([['BROSSE', 11.0, 'Maison', $brush]]);
        $this->operation($verified)->markVerified();
        $byHand = $this->confirmed([['BROSSE', 12.0, 'Maison', $brush]]);
        $this->operation($byHand)->setCategory($this->bank['Alimentation']);
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $family = $this->families['Maison'];
        $url = '/courses/categories/' . $family->getPublicId() . '/edit';
        $category = fn (CourseReceipt $receipt): ?string => $this->operation($this->reload($receipt))->getCategory()?->getName();
        $save = function (string $bank, ?string $answer) use ($url) {
            $form = $this->client->request('GET', $url)->filter('main form[name]')->form();
            $field = $form->getName() . '[parentCategory]';
            $values = $form->getPhpValues();
            $values[$form->getName()]['parentCategory'] = $this->client->getCrawler()->filter('select[name="' . $field . '"] option')
                ->reduce(static fn ($option): bool => $option->text() === $bank)->attr('value');

            return $this->client->request('POST', $url, $values + ($answer !== null ? ['splits' => $answer] : []));
        };

        $question = $save('Loisirs', null)->filter('[data-family-question]');
        self::assertStringContainsString('1 ticket confirmé a dans la Banque une répartition écrite avec l\'ancienne catégorie', $question->text());
        self::assertStringContainsString('1 ticket dont la répartition a été modifiée dans la Banque', $question->text());
        self::assertStringContainsString('1 ticket dont l\'opération est vérifiée', $question->text());
        self::assertCount(0, $question->filter('input[checked]'));
        self::assertSame('Maison', $this->reload($family)->getParentCategory()?->getName(), 'Rien n\'est enregistré sans réponse.');

        $save('Loisirs', 'keep');
        self::assertStringContainsString('3 tickets confirmés gardent dans la Banque leur répartition d\'avant ce changement', $this->flash());
        self::assertSame(['Maison', 'Maison', 'Alimentation'], [$category($free), $category($verified), $category($byHand)]);
        $page = $this->client->request('GET', $url)->filter('[data-family-splits]');
        self::assertStringContainsString('1 ticket garde la répartition écrite avant le changement de catégorie', $page->text());
        // La ponctuation reste avec le lien qu'elle suit: jamais seule en debut de rangee.
        foreach ([$page, $question] as $zone) {
            self::assertGreaterThan(0, $zone->filter('span.whitespace-nowrap > a')->count());
            self::assertDoesNotMatchRegularExpression('/<\/a>\s*[.,]|<\/a>\s*<\/span>\s*[.,]/', preg_replace('/(<span class="whitespace-nowrap"><a [^>]*>[^<]*<\/a>)[.,]<\/span>/', '', $zone->html()) ?? '');
        }
        $receiptPage = $this->client->request('GET', '/courses/receipts/' . $free->getPublicId());
        self::assertStringContainsString('Elle a été écrite avant qu\'un article du ticket ne change de famille', $receiptPage->filter('main')->text());
        self::assertGreaterThan(0, $receiptPage->filter('[data-confirm-confirm-text-value="La refaire"]')->count());

        $this->client->submit($this->client->request('GET', $url)->filter('form[action$="/redo-splits"]')->form());
        self::assertStringContainsString('La répartition par catégorie de 1 ticket confirmé a été refaite dans la Banque.', $this->flash());
        self::assertSame(['Loisirs', 'Maison', 'Alimentation'], [$category($free), $category($verified), $category($byHand)]);

        // « Refaire » directement a l'enregistrement.
        $save('Maison', 'redo');
        self::assertSame(['Maison', 'Maison', 'Alimentation'], [$category($free), $category($verified), $category($byHand)]);
    }

    /** Changer la famille d'un article demande si la repartition des operations verifiees est a refaire. */
    public function testChangingTheFamilyOfAnArticleAsksAboutVerifiedOperations(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $free = $this->confirmed([['BROSSE', 10.0, 'Maison', $brush]]);
        $verified = $this->confirmed([['BROSSE', 11.0, 'Maison', $brush]]);
        $this->operation($verified)->markVerified();
        $byHand = $this->confirmed([['BROSSE', 12.0, 'Maison', $brush]]);
        $this->operation($byHand)->setCategory($this->bank['Alimentation'])->markVerified();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $url = '/courses/products/' . $brush->getPublicId() . '/edit';
        $category = fn (CourseReceipt $receipt): ?string => $this->operation($this->reload($receipt))->getCategory()?->getName();
        $save = function (string $family, ?string $answer) use ($url) {
            $form = $this->client->request('GET', $url)->filter('main form[name]')->form();
            $values = $form->getPhpValues();
            $values[$form->getName()]['category'] = $this->client->getCrawler()->filter('select[name="' . $form->getName() . '[category]"] option')
                ->reduce(static fn ($option): bool => $option->text() === 'Famille ' . $family)->attr('value');

            return $this->client->request('POST', $url, $values + ($answer !== null ? ['splits' => $answer] : []));
        };

        $page = $save('Loisirs', null);
        $question = $page->filter('[data-family-question]')->text();
        self::assertStringContainsString('L\'article n\'est pas encore enregistré. 3 tickets confirmés ont des lignes qui prendraient la nouvelle famille.', $question);
        self::assertStringContainsString('1 opération vérifiée de la Banque aurait alors une autre répartition', $question);
        self::assertStringContainsString('(11,00 €)', $question);
        self::assertStringNotContainsString('(12,00 €)', $question);
        self::assertCount(0, $page->filter('[data-family-question] input[checked]'));
        self::assertSame('Famille Loisirs', $page->filter('select[name$="[category]"] option[selected]')->text(), 'Le choix reste dans le formulaire.');
        self::assertSame(['Famille Maison', 'Maison'], [$this->reload($brush)->getCategory()?->getName(), $category($free)], 'Rien n\'est enregistré sans réponse.');

        $save('Loisirs', 'keep');
        self::assertStringContainsString('1 opération vérifiée garde sa répartition par catégorie dans la Banque', $this->flash());
        self::assertSame(['Loisirs', 'Maison', 'Alimentation'], [$category($free), $category($verified), $category($byHand)]);
        self::assertSame('Famille Loisirs', $this->reload($verified)->getLines()->first()->getCategory()?->getName(), 'La ligne du ticket suit.');
        $receiptPage = $this->client->request('GET', '/courses/receipts/' . $verified->getPublicId());
        self::assertStringContainsString('L\'opération est vérifiée : elle garde cette répartition tant que vous ne demandez pas de la refaire.', $receiptPage->filter('[data-bank-difference]')->text());
        self::assertCount(1, $receiptPage->filter('[data-confirm-confirm-text-value="La refaire"]'));

        $save('Alimentation', 'redo');
        self::assertSame(['Alimentation', 'Alimentation', 'Alimentation'], [$category($free), $category($verified), $category($byHand)]);
        self::assertTrue($this->operation($this->reload($verified))->isVerified());

        // Aucune operation verifiee concernee: pas de question.
        $this->operation($this->reload($verified))->markUnverified();
        $this->manager->flush();
        $save('Maison', null);
        self::assertResponseRedirects();
        self::assertSame('Maison', $category($verified));
    }

    /** Le classement de plusieurs articles pose la meme question et garde les choix de la page. */
    public function testClassifyingArticlesAsksAboutVerifiedOperations(): void
    {
        $this->families['Loisirs']->setName('Autres');
        $brush = $this->article('BROSSE', 'Loisirs');
        $receipt = $this->confirmed([['BROSSE', 11.0, 'Loisirs', $brush]]);
        $this->operation($receipt)->markVerified();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $url = '/courses/products/classify';
        $house = $this->families['Maison']->getPublicId();
        $send = function (array $more) use ($url, $brush, $house) {
            $token = $this->client->request('GET', $url)->filter('main input[name="_token"]')->attr('value');

            return $this->client->request('POST', $url, ['_token' => $token, 'category' => [$brush->getPublicId() => $house]] + $more);
        };
        $page = $send([]);
        self::assertStringContainsString('Les familles choisies ne sont pas encore enregistrées. 1 ticket confirmé', $page->filter('[data-family-question]')->text());
        self::assertSame($house, $page->filter('#classify-' . $brush->getPublicId() . ' option[selected]')->attr('value'));
        self::assertSame('Autres', $this->reload($brush)->getCategory()?->getName());
        $send(['splits' => 'keep']);
        self::assertResponseRedirects();
        self::assertSame(['Famille Maison', 'Loisirs'], [$this->reload($brush)->getCategory()?->getName(), $this->operation($this->reload($receipt))->getCategory()?->getName()]);
    }

    /** Sans personne pour repondre, une operation verifiee garde sa repartition et le compte rendu le dit. */
    public function testAnAutomaticFamilyChangeLeavesVerifiedOperations(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $free = $this->confirmed([['BROSSE', 10.0, 'Maison', $brush]]);
        $verified = $this->confirmed([['BROSSE', 11.0, 'Maison', $brush]]);
        $this->operation($verified)->markVerified();
        $brush->setCategory($this->families['Loisirs']);
        $followed = static::getContainer()->get(CourseProductCategoryFollower::class)->followProductCategories($this->user, [['product' => $brush, 'from' => $this->families['Maison']]]);
        self::assertSame(['lines' => 2, 'receipts' => 1, 'kept' => 0, 'verified' => 1, 'failed' => 0, 'reason' => null], $followed);
        self::assertSame(['Loisirs', 'Maison'], [$this->operation($free)->getCategory()?->getName(), $this->operation($verified)->getCategory()?->getName()]);
        self::assertStringContainsString('"verified_kept":1', implode(' ', array_map(static fn (array $row): string => (string) json_encode(array_map(static fn (mixed $value): mixed => is_string($value) ? json_decode($value, true) ?? $value : $value, $row)), $this->manager->getConnection()->fetchAllAssociative('SELECT * FROM course_audit_log'))));
    }

    /**
     * La commande de rattachement ne refait que les tickets des familles qu'elle rattache, et aucune repartition
     * gardee.
     */
    public function testTheRemapCommandOnlyRedoesTheReceiptsOfTheFamiliesItReattaches(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $game = $this->article('JEU', 'Loisirs');
        // Gardee avec l'ancienne categorie lors d'un premier changement, puis un ticket ecrit avec la nouvelle.
        $kept = $this->confirmed([['BROSSE', 9.0, 'Maison', $brush]]);
        $this->families['Maison']->setName('Hygiène & Beauté')->setParentCategory($this->bank['Alimentation']);
        $written = $this->confirmed([['BROSSE', 10.0, 'Maison', $brush]]);
        $verified = $this->confirmed([['BROSSE', 11.0, 'Maison', $brush]]);
        $this->operation($verified)->markVerified();
        // Une autre famille, gardee de la meme facon et non rattachee par la commande.
        $elsewhere = $this->confirmed([['JEU', 12.0, 'Loisirs', $game]]);
        $this->families['Loisirs']->setParentCategory($this->bank['Maison']);
        $this->bank['Alimentation']->archive();
        $this->manager->persist((new BankCategory())->setUser($this->user)->setName('Hygiène- Produits d\'entretien')->setType(BankCategory::TYPE_EXPENSE));
        $this->manager->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:courses:remap-categories'));
        self::assertSame(0, $tester->execute([]));
        $output = (string) preg_replace('/[\s!]+/u', ' ', $tester->getDisplay());
        self::assertStringContainsString('répartition refaite sur les opérations de 1 ticket(s) confirmé(s) de ces familles', $output);
        self::assertStringContainsString('(9,00 €) : la répartition de son opération ne suivait déjà plus cette famille', $output);
        self::assertStringContainsString('(11,00 €) : son opération est vérifiée dans la Banque', $output);
        $category = fn (CourseReceipt $receipt): ?string => $this->operation($this->reload($receipt))->getCategory()?->getName();
        self::assertSame(['Maison', 'Hygiène- Produits d\'entretien', 'Alimentation', 'Loisirs'], [$category($kept), $category($written), $category($verified), $category($elsewhere)]);
    }

    /** L'operation d'un ticket reste une depense: le refus nomme le ticket. */
    public function testAnOperationThatPaysAReceiptKeepsItsDirection(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $operation = $this->operation($this->confirmed([['BROSSE', 18.0, 'Maison', $brush]]));
        $this->client->loginUser($this->user);
        $url = '/bank/transactions/' . $operation->getPublicId() . '/edit';
        $form = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]')->form();
        $form['bank_transaction[type]'] = BankTransaction::TYPE_INCOME;
        $form['bank_transaction[nature]'] = BankTransaction::NATURE_REFUND;
        $page = $this->client->submit($form);
        self::assertStringContainsString('ne peut pas devenir une entrée : elle paie le ticket du 07/11/2026 (18,00 € payés par cette opération). Détachez d\'abord ce ticket', $page->filter('main')->text());
        self::assertSame(-18.0, $this->reload($operation)->getAmount());
    }

    /** La categorie d'une famille ne change pas sans un choix, et seules les categories de depense sont proposees. */
    public function testAFamilyKeepsItsArchivedBankCategoryUntilAnotherIsChosen(): void
    {
        $this->manager->persist((new BankCategory())->setUser($this->user)->setName('Salaire')->setType(BankCategory::TYPE_INCOME));
        $this->bank['Maison']->archive();
        $this->manager->persist((new BankCategory())->setUser($this->user)->setName('Maison')->setType(BankCategory::TYPE_EXPENSE));
        $this->manager->flush();
        $old = $this->bank['Maison']->getId();
        $this->client->loginUser($this->user);
        $url = '/courses/categories/' . $this->families['Maison']->getPublicId() . '/edit';
        $page = $this->client->request('GET', $url);
        $labels = $page->filter('select[name$="[parentCategory]"] option')->each(static fn ($option): string => $option->text());
        self::assertContains('Maison (archivée)', $labels);
        self::assertNotContains('Salaire', $labels);
        $this->client->submit($page->filter('main form[name]')->form());
        self::assertResponseRedirects('/courses/categories');
        self::assertSame($old, $this->reload($this->families['Maison'])->getParentCategory()?->getId());
    }

    /** Une regle dont la categorie est archivee ne classe rien, et la page des regles le dit. */
    public function testARuleOfAnArchivedCategoryHasNoEffect(): void
    {
        $rule = (new BankCategoryRule())->setUser($this->user)->setCategory($this->bank['Loisirs'])->setMatchType(BankCategoryRule::MATCH_CONTAINS)->setPattern('marche');
        $this->manager->persist($rule);
        $this->manager->flush();
        $matcher = static::getContainer()->get(BankCategoryRuleMatcher::class);
        self::assertSame($rule, $matcher->apply($this->user, $this->expense(5)));
        $this->bank['Loisirs']->archive();
        $this->manager->flush();
        $operation = $this->expense(6);
        self::assertNull($matcher->apply($this->user, $operation));
        self::assertNull($operation->getCategory());
        $this->client->loginUser($this->user);
        $url = static::getContainer()->get('router')->generate('app_bank_category_rules');
        self::assertStringContainsString('sa catégorie « Loisirs » est archivée', $this->client->request('GET', $url)->filter('[data-rule-without-effect]')->text());
    }

    /**
     * Versement de garde: categories de depense seulement, dans l'ordre des listes de la Banque, verifiees sur le
     * serveur.
     */
    public function testANannyPaymentOnlyTakesAnExpenseCategory(): void
    {
        $salary = (new BankCategory())->setUser($this->user)->setName('Salaire')->setType(BankCategory::TYPE_INCOME);
        $month = (new MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde')->setNannyDisplayName('Garde')->setMonth('2026-11');
        $adjustment = (new MonthlyPaymentAdjustment())->setUser($this->user)->setNannySnapshotKey('garde')->setKind(MonthlyPaymentAdjustment::KIND_MANUAL)->setLabel('Depart')->setAmount(100)->setTargetPayment($month);
        foreach ([$salary, $month, $adjustment, ...array_map(fn (string $name): BankCategory => (new BankCategory())->setUser($this->user)->setName($name)->setType(BankCategory::TYPE_EXPENSE), ['Autres', 'Zoo', 'École'])] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/monthly-payment/show/' . $month->getPublicId());
        self::assertResponseIsSuccessful();
        $offered = $page->filter('select[name="bank_category"] option[value!=""]')->each(static fn ($option): string => $option->text());
        $expected = array_map(strval(...), array_keys(static::getContainer()->get(BankChoiceProvider::class)->expenseCategories($this->user)['Dépenses']));
        self::assertSame(['Alimentation', 'Autres', 'École', 'Loisirs', 'Maison', 'Zoo'], $expected);
        self::assertSame($expected, $offered);
        self::assertSame($expected, array_map(static fn (BankCategory $category): string => $category->getName(), static::getContainer()->get(CourseBankFallback::class)->choices($this->user)));

        $this->post('/monthly-payment/' . $month->getPublicId() . '/installments', 'payment_installment_' . $month->getPublicId(), ['amount' => '1', 'paid_on' => '2026-11-07', 'mode' => 'transfer', 'report_to_bank' => '1', 'bank_account' => $this->account->getPublicId(), 'bank_category' => $salary->getPublicId()]);
        self::assertStringContainsString('« Salaire » de la Banque n\'est pas une catégorie de dépense', $this->flash());
        self::assertSame([0, 0], [$this->manager->getRepository(MonthlyPaymentInstallment::class)->count([]), $this->manager->getRepository(BankTransaction::class)->count([])]);
    }

    /** Un ticket paye hors Banque n'est pas annonce comme anterieur aux operations. */
    public function testAReceiptOutsideTheBankSaysWhy(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $receipt = $this->pending([['PAIN', 5.0, 'Alimentation', $bread]]);
        static::getContainer()->get(CourseReceiptReviewService::class)->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-11-07'), [$this->row('PAIN', 5.0, 'Alimentation', $bread)], [
            ['kind' => 'card', 'amount' => '5', 'account' => CourseReceiptReviewService::ACCOUNT_OUTSIDE, 'operation' => ''],
        ], 5.0);
        $this->manager->flush();
        $lost = $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread]]);
        $this->operation($lost)->archive();
        $receipt->setAutoConfirmedAt(new \DateTime('2026-11-08'));
        $lost->setAutoConfirmedAt(new \DateTime('2026-11-08'));
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $text = fn (CourseReceipt $of): string => $this->client->request('GET', '/courses/receipts/' . $of->getPublicId())->filter('main')->text();
        self::assertStringContainsString('son paiement est enregistré « Hors Banque »', $text($receipt));
        self::assertStringContainsString('l\'opération de la Banque de son paiement n\'est plus en service', $text($lost));
        self::assertStringNotContainsString('avant vos opérations', $text($receipt) . $text($lost));
    }

    /** Une operation ne passe pas sous le montant des tickets qu'elle paie; elle peut augmenter. */
    public function testAnOperationNeverGoesUnderTheReceiptsItPays(): void
    {
        $receipt = $this->confirmed([['BROSSE', 18.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $operation = $this->operation($receipt);
        $this->client->loginUser($this->user);
        $url = '/bank/transactions/' . $operation->getPublicId() . '/edit';
        $save = function (string $amount) use ($url) {
            $form = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]')->form();
            $form['bank_transaction[amount]'] = $amount;

            return $this->client->submit($form);
        };

        $refused = $save('12');
        self::assertStringContainsString('Le montant de l\'opération du 07/11/2026 ne peut pas passer de 18,00 € à 12,00 € : elle paie le ticket du 07/11/2026 (18,00 € payés par cette opération). Corrigez ou détachez d\'abord ce ticket (Courses, « Tickets », « Corriger ce ticket »).', $refused->filter('main')->text());
        self::assertSame('12', rtrim(rtrim((string) $refused->filter('[name="bank_transaction[amount]"]')->attr('value'), '0'), '.,'));
        self::assertSame(-18.0, $this->reload($operation)->getAmount());

        $save('25');
        self::assertResponseRedirects();
        self::assertSame(-25.0, $this->reload($operation)->getAmount());
        $page = $this->client->request('GET', $url);
        self::assertStringContainsString('Montant de l\'opération : 25,00 €, dont 18,00 € payés pour des tickets de courses.', $page->filter('[data-receipts-part]')->text());
        self::assertCount(0, $page->filter('[data-receipts-over]'));

        // Baisser reste permis tant que les tickets sont couverts.
        $save('18');
        self::assertResponseRedirects();
        self::assertSame(-18.0, $this->reload($operation)->getAmount());

        // Une operation verifiee garde son propre refus.
        $this->reload($operation)->markVerified();
        $this->manager->flush();
        $locked = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]');
        self::assertTrue($locked->count() === 0 || $locked->filter('[name="bank_transaction[amount]"][disabled]')->count() === 1 || !str_contains($save('12')->filter('main')->text(), 'elle paie le ticket'));
        self::assertSame(-18.0, $this->reload($operation)->getAmount());
    }

    /** Une operation deja plus petite que ses tickets: les deux pages le disent, avec les deux montants. */
    public function testAnOperationSmallerThanItsReceiptsIsSaidOnBothPages(): void
    {
        $receipt = $this->confirmed([['BROSSE', 18.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $operation = $this->operation($receipt);
        $operation->setSignedAmount(12, BankTransaction::TYPE_EXPENSE);
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
        self::assertStringContainsString('Montant de l\'opération dans la Banque : 12,00 €. Paiement de ce ticket rattaché à cette opération : 18,00 €, soit 6,00 € de plus que l\'opération.', $page->filter('[data-bank-short]')->text());
        $page = $this->client->request('GET', '/bank/transactions/' . $operation->getPublicId() . '/edit');
        self::assertStringContainsString('Montant de l\'opération : 12,00 €. Paiements des tickets de courses rattachés : 18,00 €, soit 6,00 € de plus que l\'opération.', $page->filter('[data-receipts-over]')->text());

        $this->reload($operation)->setSignedAmount(18, BankTransaction::TYPE_EXPENSE);
        $this->manager->flush();
        self::assertCount(0, $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId())->filter('[data-bank-short]'));
        self::assertCount(0, $this->client->request('GET', '/bank/transactions/' . $operation->getPublicId() . '/edit')->filter('[data-receipts-over], [data-receipts-part]'));
    }

    /** Une ventilation, une regle ou un bien refuses gardent ce qui a ete saisi. */
    public function testARefusedBankFormKeepsWhatWasTyped(): void
    {
        $operation = $this->expense(18);
        $this->client->loginUser($this->user);
        $post = function (string $url, array $body) {
            $token = $this->client->request('GET', $url)->filter('main form[method="post"] input[name="_token"]')->last()->attr('value');

            return $this->client->request('POST', $url, ['_token' => $token] + $body);
        };
        $house = $this->bank['Maison']->getPublicId();
        $page = $post('/bank/transactions/' . $operation->getPublicId() . '/split', ['lines' => [['label' => 'Brosse', 'category' => $house, 'amount' => '10'], ['label' => 'Pain', 'category' => '', 'amount' => '5']]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Brosse', 'Pain'], $page->filter('input[name^="lines["][name$="[label]"]')->each(static fn ($input): string => (string) $input->attr('value')));
        self::assertSame(['10', '5'], $page->filter('input[name^="lines["][name$="[amount]"]')->each(static fn ($input): string => (string) $input->attr('value')));
        self::assertSame($house, $page->filter('select[name="lines[0][category]"] option[selected]')->attr('value'));
        self::assertSame([], $this->splits($this->reload($operation)));

        $page = $post('/bank/category-rules', ['match_type' => 'contains', 'pattern' => 'MARCHE', 'category' => 'inconnue', 'account' => '', 'minimum_amount' => '4', 'maximum_amount' => '9', 'priority' => '7']);
        self::assertResponseIsSuccessful();
        self::assertSame(['MARCHE', '4', '9', '7'], array_map(static fn (string $name): ?string => $page->filter('input[name="' . $name . '"]')->attr('value'), ['pattern', 'minimum_amount', 'maximum_amount', 'priority']));
    }

    /** Une repartition modifiee dans la Banque pendant l'attente du verrou est vue: elle est gardee. */
    public function testAFamilyChangeReadsTheOperationsAgainOnceItsTurnComes(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $receipt = $this->confirmed([['BROSSE', 11.0, 'Maison', $brush]]);
        $operation = $this->operation($receipt);
        // Chargee ici, puis verifiee par une autre connexion: l'objet en memoire ne le sait pas.
        self::assertFalse($operation->isVerified());
        $table = $this->manager->getClassMetadata(BankTransaction::class);
        $state = clone $operation;
        $state->markVerified();
        $changes = [];
        foreach ($table->getFieldNames() as $field) {
            if ($table->getFieldValue($state, $field) != $table->getFieldValue($operation, $field)) {
                $changes[$table->getColumnName($field)] = $this->manager->getConnection()->convertToDatabaseValue($table->getFieldValue($state, $field), $table->getTypeOfField($field));
            }
        }
        self::assertNotSame([], $changes);
        $this->manager->getConnection()->update($table->getTableName(), $changes, ['id' => $operation->getId()]);

        $from = $brush->getCategory();
        $brush->setCategory($this->families['Loisirs']);
        $followed = static::getContainer()->get(\App\Service\Course\CourseProductCategoryFollower::class)->followProductCategories($this->user, [['product' => $brush, 'from' => $from]]);
        $this->manager->flush();
        self::assertSame(1, $followed['verified']);
        self::assertSame('Maison', $this->reload($operation)->getCategory()?->getName());
    }

    /** Une famille changee sans reseau: ce qui n'a pas suivi dans la Banque est dit sur l'ecran « Conflits ». */
    public function testTheOfflineReportSaysWhatTheBankKept(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $receipt = $this->confirmed([['BROSSE', 11.0, 'Maison', $brush]]);
        $this->operation($receipt)->markVerified();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $token = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        $action = ['id' => 'famille-1', 'at' => gmdate('Y-m-d\TH:i:s', time() - 60) . '.000Z', 'op' => 'product.edit', 'target' => $brush->getPublicId(),
            'fields' => ['category' => $this->families['Loisirs']->getPublicId(), 'subcategory' => ''], 'base' => ['category' => $this->families['Maison']->getPublicId(), 'subcategory' => '']];
        $send = function () use ($action, $token): array {
            $this->client->request('POST', '/courses/shop/replay', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], (string) json_encode(['actions' => [$action]]));

            return json_decode((string) $this->client->getResponse()->getContent(), true);
        };
        $result = $send();
        self::assertSame([['famille-1'], 1], [$result['applied'], $result['conflicts']]);
        self::assertSame('Famille Loisirs', $this->reload($brush)->getCategory()?->getName());
        self::assertSame(1, $send()['conflicts'], 'Le même envoi refait ne le redit pas.');

        $page = $this->client->request('GET', '/courses/conflicts');
        $card = $page->filter('[data-conflict="notice"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('1 opération vérifiée garde sa répartition par catégorie dans la Banque. La page du ticket montre la différence', $card->filter('[data-conflict-message]')->text());
        self::assertStringContainsString('a été enregistrée', $card->text());
        self::assertStringNotContainsString('refusée', $card->text());
        self::assertCount(0, $card->filter('[data-conflict-choose="mine"]'));
        $this->client->submit($card->selectButton('J\'ai compris')->form());
        self::assertCount(1, $this->client->request('GET', '/courses/conflicts')->filter('[data-conflicts-none]'));
    }

    /**
     * Operation creee par un ticket, puis remplacee a la correction: supprimee si rien n'y a ete ajoute dans la Banque,
     * archivee sinon, et le message nomme l'ajout.
     *
     * @dataProvider additions
     */
    public function testAnOperationCompletedInTheBankIsArchivedNotDeleted(string $addition, ?string $named): void
    {
        $receipt = $this->confirmed([['BROSSE', 10.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $operation = $this->operation($receipt);
        $id = (int) $operation->getId();
        match ($addition) {
            'piece jointe' => $this->attach($operation, 'garantie.pdf'),
            'piece jointe archivee' => $this->attach($operation, 'garantie.pdf')->archive(),
            'personne' => $operation->setMember($this->member()),
            'charge anticipee' => $operation->linkAnticipated($this->charge(), '2026-11'),
            'exceptionnelle' => $operation->setIsExceptional(true),
            'repartition' => $operation->setCategory($this->bank['Loisirs']),
            'page' => $this->rename($operation),
            default => null,
        };
        $this->manager->flush();
        $other = $this->expense(10);
        $this->confirm($receipt, [$this->row('BROSSE', 10.0, 'Maison', $receipt->getLines()->first()->getProduct())], 10.0, $other);
        $notices = implode(' ', static::getContainer()->get(CourseReceiptReviewService::class)->notices());
        self::assertSame($other->getId(), $this->operation($receipt)->getId());
        $this->manager->clear();
        $left = $this->manager->find(BankTransaction::class, $id);
        if ($named === null) {
            self::assertNull($left);
            self::assertStringContainsString('L\'opération du 07/11/2026 (10,00 €), créée par le ticket, est retirée de la Banque.', $notices);
        } else {
            self::assertTrue($left?->isArchived());
            self::assertStringContainsString('(10,00 €), créée par le ticket, est archivée dans la Banque et non supprimée, car elle porte des ajouts faits dans la Banque : ' . $named . '. Elle ne compte plus dans le solde et reste consultable dans les Archives.', $notices);
        }
        self::assertSame(0, $this->orphanAttachments());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function additions(): iterable
    {
        yield 'rien' => ['rien', null];
        yield 'piece jointe' => ['piece jointe', '1 pièce jointe'];
        yield 'piece jointe archivee' => ['piece jointe archivee', '1 pièce jointe'];
        yield 'personne' => ['personne', 'la personne concernée'];
        yield 'charge anticipee' => ['charge anticipee', 'son rattachement à une charge anticipée'];
        yield 'exceptionnelle' => ['exceptionnelle', 'la marque « Opération exceptionnelle »'];
        yield 'repartition' => ['repartition', 'sa répartition par catégorie'];
        yield 'page' => ['page', 'une modification faite sur sa page'];
    }

    /** Correction qui quitte une operation creee par le ticket, sa repartition etant gardee: le message dit qu'elle est archivee. */
    public function testAKeptSplitOfAReplacedOperationIsSaidArchived(): void
    {
        $receipt = $this->confirmed([['BROSSE', 10.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $operation = $this->operation($receipt)->setCategory($this->bank['Loisirs']);
        $this->manager->flush();
        $this->confirm($receipt, [$this->row('BROSSE', 10.0, 'Maison', $receipt->getLines()->first()->getProduct())], 10.0, $this->expense(10), [$operation->getPublicId() => 'keep']);
        $notices = implode(' ', static::getContainer()->get(CourseReceiptReviewService::class)->notices());
        self::assertTrue($operation->isArchived());
        self::assertStringContainsString('est archivée dans la Banque et non supprimée', $notices);
        self::assertStringNotContainsString('est détachée du ticket', $notices);
    }

    /** La piece jointe d'une operation archivee se telecharge depuis les Archives. */
    public function testTheAttachmentOfAnArchivedOperationIsReachedFromTheArchives(): void
    {
        $operation = $this->expense(10);
        $this->attach($operation, 'garantie.pdf');
        $this->attach($operation, 'ecartee.pdf')->archive();
        $operation->archive();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $files = $this->client->request('GET', '/archives')->filter('a[data-archived-file]');
        self::assertSame(['Pièce jointe : garantie.pdf'], $files->each(static fn ($link): string => trim($link->text())));
        $this->client->click($files->link());
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getInternalResponse()->getContent());
    }

    /** Suppression d'un pret, retrait d'une operation prevue: aucune piece jointe ne designe une operation disparue. */
    public function testNoOtherDeletionLeavesAnAttachmentBehind(): void
    {
        $loan = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Prêt'))->setType(BankAccount::TYPE_LOAN);
        $this->manager->persist($loan);
        $installment = $this->expense(50)->setLoanAccount($loan);
        $planned = $this->expense(20)->setStatus(BankTransaction::STATUS_PLANNED);
        $this->attach($installment, 'pret.pdf');
        $this->attach($planned, 'devis.pdf');
        $this->manager->flush();
        static::getContainer()->get(BankTransactionManager::class)->discardPlanned($planned);
        static::getContainer()->get(BankLoanManager::class)->delete($this->user, $loan);
        $this->manager->flush();
        self::assertTrue($planned->isArchived());
        self::assertSame(1, (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_attachment'));
        self::assertSame(0, $this->orphanAttachments());
    }

    /**
     * Correction d'un ticket dont l'operation a ete modifiee sur sa page: le libelle et la date saisis sont gardes, le
     * montant et le compte suivent le ticket, et le message le dit.
     *
     * @dataProvider typedValues
     *
     * @param array<string, mixed> $typed
     * @param array{string, string} $expected libelle et date apres la correction
     * @param list<string>          $said
     */
    public function testWhatIsTypedInTheBankIsKeptWhenTheReceiptIsCorrected(array $typed, array $expected, array $said): void
    {
        $receipt = $this->confirmed([['BROSSE', 10.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $operation = $this->operation($receipt);
        if (isset($typed['account'])) {
            $typed['account'] = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Compte joint'))->setType(BankAccount::TYPE_CURRENT);
            $this->manager->persist($typed['account']);
        }
        if ($typed !== []) {
            $this->rename($operation, $typed);
        }
        $this->manager->flush();
        // Magasin renomme, date et montant du ticket corriges.
        $other = (new CourseStore())->setUser($this->user)->setEncryptedName($this->secret('Halle Exemple'))->setCountry('FR');
        $this->manager->persist($other);
        $this->manager->flush();
        $product = $receipt->getLines()->first()->getProduct();
        $review = static::getContainer()->get(CourseReceiptReviewService::class);
        $review->confirm($this->user, $receipt, $other->getPublicId(), '', new \DateTimeImmutable('2026-11-09'), [$this->row('BROSSE', 9.0, 'Maison', $product)], [
            ['kind' => 'card', 'amount' => '9', 'account' => $this->account->getPublicId(), 'operation' => $operation->getPublicId()],
        ], 9.0);
        $this->manager->flush();
        self::assertSame($operation, $this->operation($receipt));
        self::assertSame([...$expected, 9.0, $this->account], [$this->label($operation), $operation->getDate()->format('Y-m-d'), $operation->getAbsoluteAmount(), $operation->getAccount()]);
        $notices = implode(' ', $review->notices());
        foreach ($said as $text) {
            self::assertStringContainsString('L\'opération de ce ticket (9,00 €) a été modifiée dans la Banque : ' . $text, $notices);
        }
        self::assertSame(count($said), substr_count($notices, 'a été modifiée dans la Banque'));

        // Une seconde correction garde encore ce qui a ete saisi.
        $review->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-11-10'), [$this->row('BROSSE', 8.0, 'Maison', $product)], [
            ['kind' => 'card', 'amount' => '8', 'account' => $this->account->getPublicId(), 'operation' => $operation->getPublicId()],
        ], 8.0);
        self::assertSame([
            isset($typed['label']) ? $expected[0] : 'Courses - Marché Exemple',
            isset($typed['date']) ? $expected[1] : '2026-11-10',
            8.0,
        ], [$this->label($operation), $operation->getDate()->format('Y-m-d'), $operation->getAbsoluteAmount()]);
    }

    /** @return iterable<string, array{array<string, mixed>, array{string, string}, list<string>}> */
    public static function typedValues(): iterable
    {
        yield 'rien de saisi' => [[], ['Courses - Halle Exemple', '2026-11-09'], []];
        yield 'libelle' => [['label' => 'Brosse offerte'], ['Brosse offerte', '2026-11-09'], ['son libellé « Brosse offerte » y est gardé tel quel.']];
        yield 'date' => [['date' => new \DateTime('2026-11-12')], ['Courses - Halle Exemple', '2026-11-12'], ['sa date (12/11/2026) y est gardée telle quelle.']];
        yield 'date eloignee' => [['date' => new \DateTime('2026-03-01')], ['Courses - Halle Exemple', '2026-03-01'], ['sa date (01/03/2026) y est gardée telle quelle.']];
        yield 'les deux' => [['label' => 'Brosse offerte', 'date' => new \DateTime('2026-11-12')], ['Brosse offerte', '2026-11-12'], ['son libellé « Brosse offerte » et sa date (12/11/2026) y sont gardés tels quels.']];
        yield 'montant' => [['amount' => 15.0], ['Courses - Halle Exemple', '2026-11-09'], ['son montant, qui y était de 15,00 €, est remis à celui du paiement du ticket.']];
        yield 'compte' => [['account' => true], ['Courses - Halle Exemple', '2026-11-09'], ['son compte, qui y était « Compte joint », est remis à celui choisi sur le ticket, « Compte courant ».']];
        yield 'note seule' => [['comment' => 'offerte'], ['Courses - Halle Exemple', '2026-11-09'], []];
    }

    /**
     * Ligne de releve du meme montant qu'une operation du 07/11: jusqu'a 10 jours d'ecart quand un ticket l'a creee, 4
     * quand elle a ete saisie dans la Banque. Au-dela, la ligne serait creee en double.
     *
     * @dataProvider statementGaps
     */
    public function testAStatementLineFindsTheOperationOfAReceiptUpToTenDaysLater(bool $byReceipt, string $day, string $action): void
    {
        $this->account->setInitialBalanceDate(new \DateTime('2026-01-01'));
        $operation = $byReceipt ? $this->operation($this->confirmed([['BROSSE', 10.0, 'Maison', $this->article('BROSSE', 'Maison')]])) : $this->expense(10);
        $this->manager->flush();
        $incoming = static::getContainer()->get(BankIncomingService::class);
        $lines = [new BankIncomingLine(new \DateTimeImmutable($day), -10.0, 'CB MARCHE')];
        $plan = $incoming->plan($this->user, $this->account, $lines);
        self::assertSame([$action, $action === 'match' ? $operation : null], [$plan[0]['action'], $plan[0]['candidate']]);
        $incoming->apply($this->user, $this->account, $lines, [], 'releve.csv');
        $this->manager->flush();
        self::assertSame($action === 'match' ? 1 : 2, (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_transaction'));
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function statementGaps(): iterable
    {
        yield 'ticket, 4 jours' => [true, '2026-11-11', 'match'];
        yield 'ticket, 5 jours' => [true, '2026-11-12', 'match'];
        yield 'ticket, 10 jours' => [true, '2026-11-17', 'match'];
        yield 'ticket, 11 jours' => [true, '2026-11-18', 'create'];
        yield 'saisie, 4 jours' => [false, '2026-11-11', 'match'];
        yield 'saisie, 5 jours' => [false, '2026-11-12', 'create'];
    }

    /** La reservation d'une charge anticipee n'est jamais portee par un ticket, ni proposee, ni prise d'office. */
    public function testAReservationNeverCarriesAReceipt(): void
    {
        $this->expense(3.0)->setDate(new \DateTime('2026-10-01'));
        $charge = $this->charge();
        $reservation = $this->expense(10.0)->setSource(BankTransaction::SOURCE_ANTICIPATED)->setStatus(BankTransaction::STATUS_PLANNED)->linkAnticipated($charge, '2026-11');
        $this->manager->flush();
        self::assertTrue($reservation->isAnticipatedReservation());
        $receipt = $this->pending([['BROSSE', 10.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $matcher = static::getContainer()->get(CourseBankMatcher::class);
        $date = new \DateTimeImmutable('2026-11-07');
        self::assertSame([], $matcher->candidates($this->user, null, 10.0, $date, $receipt));
        self::assertSame([], $matcher->nearMisses($this->user, 9.5, $date, $receipt));
        self::assertSame([], $matcher->sharedCandidates($this->user, 4.0, $date, $receipt, [['receipt' => $receipt, 'amount' => 6.0]]));
        // Une fois passee en « réelle », elle resterait prise pour l'achat: la confirmation d'office la laisse aussi.
        $outcome = static::getContainer()->get(CourseReceiptAutoConfirmer::class)->attempt($this->user, $receipt);
        self::assertFalse($outcome['confirmed']);
        self::assertSame(0, $receipt->getPayments()->count());
        try {
            $this->confirm($receipt, [$this->row('BROSSE', 10.0, 'Maison', $receipt->getLines()->first()->getProduct())], 10.0, $reservation);
            self::fail('Une réservation ne porte pas un ticket.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('réservation d\'une charge anticipée', $exception->getMessage());
        }
    }

    /** Une depense creee est proposee au rattachement, y remplace la reservation, puis change de periode avec le ticket. */
    public function testACreatedExpenseIsLinkedToItsChargeAndFollowsTheReceipt(): void
    {
        $charge = $this->charge();
        $this->manager->flush();
        $savings = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Livret'))->setType(BankAccount::TYPE_SAVINGS);
        $this->manager->persist($savings);
        $reservation = $this->expense(10.0)->setSource(BankTransaction::SOURCE_ANTICIPATED)->setStatus(BankTransaction::STATUS_PLANNED)->linkAnticipated($charge, '2026-11');
        $brush = $this->article('BROSSE', 'Maison');
        $receipt = $this->pending([['BROSSE', 10.0, 'Maison', $brush]]);
        $this->client->loginUser($this->user);
        $ask = function (BankAccount $account, string $newStore = '', string $store = '') use ($receipt): ?array {
            $this->client->xmlHttpRequest('GET', '/courses/receipts/' . $receipt->getPublicId() . '/bank-candidates?' . http_build_query([
                'amount' => '10', 'date' => '2026-11-07', 'payingAccount' => $account->getPublicId(), 'families' => $this->families['Maison']->getPublicId() . ':1000', 'store' => $store, 'newStore' => $newStore,
            ]));

            return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['charge'];
        };
        self::assertSame(['Entretien', '10,00', false], array_values(array_intersect_key((array) $ask($this->account), ['label' => 1, 'amount' => 1, 'checked' => 1])));
        self::assertTrue($ask($this->account, 'Entretien du jardin')['checked'] ?? null);
        self::assertNull($ask($savings));

        $this->manager->clear();
        $this->refreshFixture();
        [$charge, $receipt, $brush, $savings] = array_map(fn (object $entity): object => $this->manager->find($entity::class, $entity->getId()), [$charge, $receipt, $brush, $savings]);
        $review = static::getContainer()->get(CourseReceiptReviewService::class);
        $rows = [$this->row('BROSSE', 10.0, 'Maison', $brush)];
        $pay = fn (BankAccount $account, string $operation, array $more = []): array => [['kind' => 'card', 'amount' => '10', 'account' => $account->getPublicId(), 'operation' => $operation] + $more];
        $id = $reservation->getId();
        $review->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-11-07'), $rows, $pay($this->account, 'new', ['charge' => $charge->getPublicId()]), 10.0);
        $this->manager->flush();
        $operation = $this->operation($receipt);
        self::assertSame([$charge, false], [$operation->getAnticipatedCharge(), $operation->isAnticipatedReservation()]);
        $first = $operation->getAnticipatedPeriod();
        self::assertNull($this->manager->find(BankTransaction::class, $id), 'La réservation de la période est remplacée.');
        self::assertStringContainsString('rattachée à la charge anticipée « Entretien »', implode(' ', $review->notices()));

        // Date d'un autre mois: la periode suit.
        $review->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-12-08'), $rows, $pay($this->account, $operation->getPublicId()), 10.0);
        $this->manager->flush();
        self::assertSame($charge, $operation->getAnticipatedCharge());
        self::assertNotSame($first, $operation->getAnticipatedPeriod());
        self::assertGreaterThan((string) $first, (string) $operation->getAnticipatedPeriod());

        // Compte qui ne peut pas porter de charge: refuse, rien ne change.
        try {
            $review->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-12-08'), $rows, $pay($savings, $operation->getPublicId()), 10.0);
            self::fail('Un livret ne porte pas de charge anticipée.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('compte courant', $exception->getMessage());
            self::assertStringContainsString('détachez-la d\'abord', $exception->getMessage());
        }
        self::assertSame($this->account, $operation->getAccount());
    }

    /** Magasin renomme ou fusionne: le libelle ecrit par le ticket n'est pas pris pour une saisie faite dans la Banque. */
    public function testALabelWrittenByTheReceiptIsRecognisedAfterTheShopIsRenamed(): void
    {
        $brush = $this->article('BROSSE', 'Maison');
        $rows = [$this->row('BROSSE', 10.0, 'Maison', $brush)];
        $shops = static::getContainer()->get(CourseStoreManager::class);
        $review = static::getContainer()->get(CourseReceiptReviewService::class);
        foreach ([false, true] as $typed) {
            $this->store->setEncryptedName($this->secret('Marché Exemple'));
            $receipt = $this->confirmed([['BROSSE', 10.0, 'Maison', $brush]]);
            $operation = $this->operation($receipt);
            // Operation creee avant que le libelle du ticket soit garde a part.
            $operation->setEncryptedReceiptLabel(null);
            $this->rename($operation, $typed ? ['label' => 'Brosse offerte'] : ['label' => 'Courses - Marché Exemple', 'date' => new \DateTime('2026-11-08')]);
            $this->manager->flush();
            self::assertTrue($operation->isManuallyEdited());
            $shops->save($this->user, $this->store, ['name' => 'Halle Exemple', 'chain' => 'Exemple']);
            $this->manager->flush();
            $review->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-11-07'), $rows, [
                ['kind' => 'card', 'amount' => '10', 'account' => $this->account->getPublicId(), 'operation' => $operation->getPublicId()],
            ], 10.0);
            $this->manager->flush();
            self::assertSame($typed ? 'Brosse offerte' : 'Courses - Halle Exemple', $this->label($operation));
            self::assertSame($typed, str_contains(implode(' ', $review->notices()), 'son libellé'));
        }
    }

    /** La personne par defaut du compte est posee a la creation, suit le compte, et ne compte pas comme un ajout. */
    public function testACreatedExpenseTakesTheDefaultPersonOfItsAccount(): void
    {
        $member = $this->member();
        $second = (new BankHouseholdMember())->setUser($this->user)->setName('Anselme');
        $other = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Compte joint'))->setType(BankAccount::TYPE_CURRENT)->setDefaultMember($second);
        $this->account->setDefaultMember($member);
        $this->manager->persist($second);
        $this->manager->persist($other);
        $this->manager->flush();
        $brush = $this->article('BROSSE', 'Maison');
        $receipt = $this->confirmed([['BROSSE', 10.0, 'Maison', $brush]]);
        $operation = $this->operation($receipt);
        $bridge = static::getContainer()->get(CourseBankBridge::class);
        self::assertSame($member, $operation->getMember());
        self::assertSame([], $bridge->additions($operation));
        $move = function (BankAccount $account) use ($receipt, $brush, $operation): void {
            static::getContainer()->get(CourseReceiptReviewService::class)->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-11-07'), [$this->row('BROSSE', 10.0, 'Maison', $brush)], [
                ['kind' => 'card', 'amount' => '10', 'account' => $account->getPublicId(), 'operation' => $operation->getPublicId()],
            ], 10.0);
            $this->manager->flush();
        };
        $move($other);
        self::assertSame([$other, $second], [$operation->getAccount(), $operation->getMember()]);
        // Une autre personne choisie dans la Banque reste, et compte comme un ajout.
        $operation->setMember($member);
        self::assertSame(['la personne concernée'], $bridge->additions($operation));
        $this->account->setDefaultMember(null);
        $move($this->account);
        self::assertSame([$this->account, $member], [$operation->getAccount(), $operation->getMember()]);
    }

    /** Deux comptes de meme nom sont proposes tous les deux, et l'operation creee par le ticket est dite modifiable. */
    public function testAccountsOfTheSameNameAreAllOffered(): void
    {
        $twin = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Compte courant'))->setType(BankAccount::TYPE_CURRENT);
        $this->manager->persist($twin);
        $receipt = $this->confirmed([['BROSSE', 10.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $candidates = static::getContainer()->get(CourseBankMatcher::class)->candidates($this->user, null, 10.0, new \DateTimeImmutable('2026-11-07'), $receipt, $this->operation($receipt)->getPublicId());
        self::assertSame([true], array_column($candidates, 'editable'));
        $this->client->loginUser($this->user);
        foreach (['/courses/upload' => 'select[name$="[account]"]', '/courses/receipts/' . $receipt->getPublicId() . '/edit' => '[data-payment-row] select[data-payment-account]'] as $url => $select) {
            $options = $this->client->request('GET', $url)->filter($select)->first()->filter('option');
            $found = [];
            foreach ($options->extract(['value', '_text']) as [$value, $text]) {
                $found[$value] = trim($text);
            }
            self::assertArrayHasKey((string) $this->account->getPublicId(), $found, $url);
            self::assertArrayHasKey((string) $twin->getPublicId(), $found, $url);
            self::assertNotSame($found[$this->account->getPublicId()], $found[$twin->getPublicId()], $url);
        }
    }

    /**
     * Le ticket parti ne peut pas rendre la ventilation faite a la main avant lui: le message la donne en entier, et dit
     * pourquoi. L'operation garde sa categorie principale.
     *
     * @dataProvider lostSplits
     */
    public function testASplitThatCannotBeGivenBackIsWrittenInTheNotice(string $change, string $why): void
    {
        $operation = $this->expense(50.0);
        static::getContainer()->get(\App\Service\BankTransactionSplitManager::class)->replace($this->user, $operation, [
            ['label' => 'Cadeau', 'amount' => '33.33', 'category' => $this->bank['Maison']->getPublicId()],
            ['label' => 'Savon', 'amount' => '16.67', 'category' => $this->bank['Loisirs']->getPublicId()],
        ]);
        $this->manager->flush();
        $receipt = $this->pending([['Pain', 30.0, 'Alimentation', null], ['Brosse', 20.0, 'Maison', null]]);
        $this->confirm($receipt, [$this->row('Pain', 30.0, 'Alimentation', null), $this->row('Brosse', 20.0, 'Maison', null)], 50.0, $operation, [$operation->getPublicId() => 'redo']);
        match ($change) {
            'archivee' => $this->bank['Loisirs']->archive(),
            default => $operation->setSignedAmount(55.0, BankTransaction::TYPE_EXPENSE),
        };
        $this->manager->flush();
        $review = static::getContainer()->get(CourseReceiptReviewService::class);
        $review->archive($this->user, $receipt, [$operation->getPublicId() => 'redo']);
        $this->manager->flush();

        self::assertSame([], $this->splits($operation));
        $notice = str_replace(["\u{A0}", "\u{202F}"], ' ', implode(' ', $review->notices()));
        self::assertStringContainsString('Sa répartition d\'avant n\'a pas été rétablie, car ' . $why, $notice);
        self::assertStringContainsString('« Cadeau » 33,33 € (Maison), « Savon » 16,67 € (Loisirs)', $notice);
    }

    /** @return iterable<string, array{string, string}> */
    public static function lostSplits(): iterable
    {
        yield 'categorie archivee' => ['archivee', 'la catégorie « Loisirs » est archivée'];
        yield 'montant change' => ['montant', 'le montant de l\'opération a changé (55,00 € aujourd\'hui, 50,00 € répartis)'];
    }

    /**
     * Sans personne pour repondre, une operation verifiee garde la ventilation faite a la main ou deja ecrite par un
     * ticket: celui-ci reste a relire, avec la raison.
     *
     * @dataProvider verifiedSplits
     */
    public function testACommandNeverRewritesTheSplitOfAVerifiedOperation(string $case, bool $confirmed, string $reason): void
    {
        [$bread, $brush] = [$this->article('Pain', 'Alimentation'), $this->article('Brosse', 'Maison')];
        $lines = [['Pain', 30.0, 'Alimentation', $bread], ['Brosse', 20.0, 'Maison', $brush]];
        $rows = array_map(fn (array $line): array => $this->row(...$line), $lines);
        $old = $this->pending($lines);
        // Le second ticket d'une operation partagee est deja a relire quand le premier la prend.
        $again = str_starts_with($case, 'partage') ? $this->pending([['Savon', 10.0, 'Maison', $this->article('Savon', 'Maison')]]) : null;
        if ($case === 'partage' || $case === 'partage, famille changee') {
            $operation = $this->expense(60.0)->setCategory($this->bank['Loisirs']);
            $this->confirm($old, $rows, 50.0, $operation);
        } else {
            $this->confirm($old, $rows, 50.0);
            $operation = $this->operation($old);
        }
        $operation->markVerified();
        $this->manager->flush();
        if (!str_starts_with($case, 'partage')) {
            static::getContainer()->get(CourseReceiptReviewService::class)->archive($this->user, $old);
        }
        if ($case === 'faite a la main') {
            static::getContainer()->get(\App\Service\BankTransactionSplitManager::class)->replace($this->user, $operation, [
                ['label' => 'Cadeau', 'amount' => '33.33', 'category' => $this->bank['Maison']->getPublicId()], ['label' => 'Pain', 'amount' => '16.67', 'category' => $this->bank['Loisirs']->getPublicId()],
            ]);
        }
        if (str_contains($case, 'famille changee')) {
            $bread->setCategory($this->families['Loisirs']);
            if (str_starts_with($case, 'partage')) {
                foreach ($old->getLines() as $line) {
                    $line->setCategory($line->getProduct()?->getCategory());
                }
            }
        }
        $this->manager->flush();
        $before = $this->splits($operation);

        $again ??= $this->pending($lines);
        $total = $again->getTotalAmount();
        foreach ($again->getLines() as $line) {
            static::getContainer()->get(\App\Service\Course\CourseProductMatcher::class)->learn($this->user, $this->secretText($line->getEncryptedRawLabel()), $line->getProduct(), $this->store);
        }
        $again->setEncryptedStoreNameGuess($this->secret('Marché Exemple'))->setDetectedPayments([['label' => 'CB', 'kind' => 'card', 'amount' => $total]]);
        $this->manager->flush();
        $tester = new CommandTester((new Application(static::$kernel))->find('app:courses:confirm-sure'));
        self::assertSame(0, $tester->execute([]));

        $again = $this->reload($again);
        $said = $tester->getDisplay() . implode(' ', $again->getReadingNotes());
        self::assertSame($confirmed, $again->isConfirmed(), $said);
        if (!$confirmed) {
            self::assertStringContainsString($reason, $said);
            self::assertSame($before, $this->splits($this->manager->find(BankTransaction::class, $operation->getId())));
        }
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function verifiedSplits(): iterable
    {
        yield 'ecrite par un ticket archive, toujours la meme' => ['meme', true, ''];
        yield 'ecrite par un ticket archive, famille d\'un article changee' => ['famille changee', false, 'est vérifiée, et ce ticket en changerait la répartition par catégorie'];
        yield 'faite a la main' => ['faite a la main', false, 'a été faite ou modifiée dans la Banque'];
        yield 'second ticket de l\'operation' => ['partage', true, ''];
        yield 'second ticket, famille d\'un article du premier changee' => ['partage, famille changee', false, 'est vérifiée, et ce ticket en changerait la répartition par catégorie'];
    }

    private function secretText(?string $text): string
    {
        return static::getContainer()->get(BankEncryptionService::class)->decrypt((string) $text);
    }

    private function orphanAttachments(): int
    {
        return (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM bank_attachment WHERE transaction_id NOT IN (SELECT id FROM bank_transaction)');
    }

    private function attach(BankTransaction $operation, string $name): BankAttachment
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pj');
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");
        $attachment = static::getContainer()->get(BankAttachmentManager::class)->attach($this->user, $operation, new UploadedFile($path, $name, 'application/pdf', null, true));
        unlink($path);

        return $attachment;
    }

    private function member(): BankHouseholdMember
    {
        $member = (new BankHouseholdMember())->setUser($this->user)->setName('Prudence');
        $this->manager->persist($member);

        return $member;
    }

    private function charge(): BankAnticipatedCharge
    {
        $charge = (new BankAnticipatedCharge())->setUser($this->user)->setAccount($this->account)->setCategory($this->bank['Maison'])->setEncryptedLabel($this->secret('Entretien'))
            ->setAmount(10)->setFrequency(BankAnticipatedCharge::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2026-11-01'));
        $this->manager->persist($charge);

        return $charge;
    }

    /**
     * L'operation est modifiee sur sa page, dans la Banque.
     *
     * @param array<string, mixed> $changes
     */
    private function rename(BankTransaction $operation, array $changes = ['label' => 'Brosse offerte']): void
    {
        static::getContainer()->get(BankTransactionManager::class)->save($this->user, $operation, $changes + [
            'account' => $operation->getAccount(), 'type' => $operation->getType(), 'date' => $operation->getDate(), 'status' => $operation->getStatus(), 'amount' => $operation->getAbsoluteAmount(),
            'label' => $this->label($operation), 'category' => $operation->getCategory(),
        ]);
    }

    private function label(BankTransaction $operation): string
    {
        return static::getContainer()->get(BankEncryptionService::class)->decrypt($operation->getEncryptedLabel());
    }

    private function expense(float $amount): BankTransaction
    {
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE);
        $this->manager->persist($operation);
        $this->manager->flush();

        return $operation;
    }

    /** @return array<string, mixed>|null */
    private function difference(BankTransaction $operation, CourseReceipt $receipt): ?array
    {
        return static::getContainer()->get(CourseBankDistribution::class)->difference($this->user, $operation, $receipt);
    }

    /** Reprend les objets de setUp() apres un vidage du gestionnaire d'entites. */
    private function refreshFixture(): void
    {
        $again = fn (object $entity): object => $this->manager->find($entity::class, $entity->getId());
        $this->user = $again($this->user);
        $this->account = $again($this->account);
        $this->store = $again($this->store);
        $this->bank = array_map($again, $this->bank);
        $this->families = array_map($again, $this->families);
    }

    private function secret(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }

    private function article(string $name, string $family): CourseProduct
    {
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret($name))->setCategory($this->families[$family])->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->manager->persist($product);
        $this->manager->flush();

        return $product;
    }

    /** @param list<array{0: string, 1: float, 2: string, 3: ?CourseProduct}> $lines */
    private function pending(array $lines): CourseReceipt
    {
        $total = array_sum(array_column($lines, 1));
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-11-07'))->setTotalAmount($total)->setDetectedTotal($total);
        foreach ($lines as [$label, $price, $family, $product]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret($label))->setProduct($product)->setCategory($this->families[$family])
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $this->manager->persist($receipt);
        $this->manager->flush();

        return $receipt;
    }

    /**
     * Un ticket confirme par l'ecran de relecture: son operation est creee, ou rattachee a $operation.
     *
     * @param list<array{0: string, 1: float, 2: string, 3: ?CourseProduct}> $lines
     */
    private function confirmed(array $lines, ?BankTransaction $operation = null): CourseReceipt
    {
        $receipt = $this->pending($lines);
        $this->confirm($receipt, array_map(fn (array $line): array => $this->row(...$line), $lines), array_sum(array_column($lines, 1)), $operation);
        $this->manager->flush();

        return $receipt;
    }

    /** @return array<string, string> */
    private function row(string $label, float $price, string $family, ?CourseProduct $product): array
    {
        return ['rawLabel' => $label, 'kind' => 'product', 'product' => (string) $product?->getPublicId(), 'newProductName' => $product === null ? $label : '', 'category' => $this->families[$family]->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => (string) $price, 'discount' => ''];
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, string>|null  $splitChoices
     */
    private function confirm(CourseReceipt $receipt, array $rows, float $total, ?BankTransaction $operation = null, ?array $splitChoices = [], ?string $bankCategory = null): void
    {
        static::getContainer()->get(CourseReceiptReviewService::class)->confirm($this->user, $receipt, $this->store->getPublicId(), '', new \DateTimeImmutable('2026-11-07'), $rows, [
            ['kind' => 'card', 'amount' => (string) $total, 'account' => $this->account->getPublicId(), 'operation' => $operation?->getPublicId() ?? CourseReceiptReviewService::OPERATION_NEW],
        ], $total, $splitChoices, $bankCategory !== null ? $this->bank[$bankCategory]->getPublicId() : null);
        $this->manager->flush();
    }

    private function operation(CourseReceipt $receipt): BankTransaction
    {
        $payment = $receipt->getPayments()->first();
        self::assertInstanceOf(CourseReceiptPayment::class, $payment);
        self::assertNotNull($payment->getBankTransaction());

        return $payment->getBankTransaction();
    }

    /** @return array<string, float> montant de chaque ligne de ventilation, par categorie de la Banque */
    private function splits(BankTransaction $operation): array
    {
        $amounts = [];
        foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($operation) as $split) {
            $name = (string) $split->getCategory()?->getName();
            $amounts[$name] = ($amounts[$name] ?? 0.0) + abs($split->getAmount());
        }
        ksort($amounts);

        return $amounts;
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function reload(object $entity): object
    {
        $this->manager->clear();
        $found = $this->manager->getRepository($entity::class)->find($entity->getId());
        self::assertNotNull($found);

        return $found;
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, string $tokenId, array $body = []): void
    {
        $this->client->request('GET', '/courses/receipts');
        $session = $this->client->getRequest()->getSession();
        $session->set('_csrf/' . $tokenId, 'jeton');
        $session->save();
        $this->client->request('POST', $url, ['_token' => 'jeton'] + $body);
    }

    private function flash(): string
    {
        $page = $this->client->getResponse()->isRedirect() ? $this->client->followRedirect() : $this->client->getCrawler();
        $flashes = json_decode((string) $page->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }
}
