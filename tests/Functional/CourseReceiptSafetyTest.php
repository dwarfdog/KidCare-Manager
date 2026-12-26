<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseAttachment;
use App\Entity\CourseCategory;
use App\Entity\CourseLineHint;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\BankTransactionSplitManager;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseBankCategoryMissing;
use App\Service\Course\CourseBankDistribution;
use App\Service\Course\CourseBankFallback;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptAutoConfirmer;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\FrenchNumber;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ce qui protege les tickets et la Banque: fichier absent, ticket archive, saisie illisible, code-barres deja pris,
 * contenu lu dans un libelle, operation partagee ou archivee, repartition retouchee dans la Banque, demande a Claude
 * envoyee deux fois.
 *
 * Tout est invente, rien ne sort.
 */
final class CourseReceiptSafetyTest extends WebTestCase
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
        FakeReceiptAiClient::$response = null;
        FakeReceiptAiClient::$calls = [];
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$asked = [];
        FakeProductAiClient::$calls = [];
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
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->manager->flush();
    }

    public function testAMissingFileIsSaidEverywhereAndNeverAnError500(): void
    {
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', null]]);
        $receipt->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setEncryptedOcrRawText($this->secret("MARCHE EXEMPLE\nPAIN 2,00\nTOTAL 2,00"));
        $attachment = $this->attachmentWithoutFile($receipt);
        FakeReceiptAiClient::$response = ['store_name' => 'X', 'chain' => null, 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 1, 'lines' => [], 'payments' => [], 'notes' => ''];
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        // Les fichiers temporaires vides: ceux d'un autre essai lance en meme temps ne le restent pas.
        $empty = static fn (): array => array_filter(glob(sys_get_temp_dir() . '/cou*.jpg') ?: [], static fn (string $file): bool => @filesize($file) === 0);
        $before = $empty();

        // La relecture: ni visionneuse, ni « Relire avec Claude ».
        $page = $this->client->request('GET', $url . '/review');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('form[action="' . $url . '/ai-read"]'));
        self::assertStringContainsString('Claude ne peut pas relire ce ticket : son fichier original est introuvable', $page->filter('[data-review-misread]')->text());
        self::assertSame('0', $page->filter('[data-course-receipt-viewer-pages-value]')->attr('data-course-receipt-viewer-pages-value'));

        // Demande quand meme (page ouverte avant): rien n'est envoye a Claude.
        $this->post($url . '/ai-read', 'courses_receipt_ai_' . $receipt->getPublicId());
        self::assertResponseRedirects($url . '/review');
        self::assertStringContainsString('est introuvable ou illisible sur le serveur : rien n\'a été envoyé à Claude', $this->flash());
        self::assertSame([], FakeReceiptAiClient::$calls);

        // L'image: introuvable. Le telechargement: dit sur la page du ticket.
        $this->client->request('GET', $url . '/image/1');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $url . '/attachments/' . $attachment->getPublicId() . '/download');
        self::assertResponseRedirects($url);
        self::assertStringContainsString('il ne peut pas être téléchargé', $this->flash());
        $page = $this->client->request('GET', $url);
        self::assertStringContainsString('introuvable sur le serveur', $page->filter('[data-file-lost="missing"]')->text());
        self::assertCount(0, $page->filter('a[href*="/download"]'));

        // Lire maintenant: le ticket ne reste pas « en cours de lecture ».
        $receipt = $this->reload($receipt);
        $receipt->setStatus(CourseReceipt::STATUS_PROCESSING);
        $this->manager->flush();
        $this->post($url . '/read-now', 'courses_receipt_read_' . $receipt->getPublicId());
        self::assertResponseRedirects($url . '/review');
        $receipt = $this->reload($receipt);
        self::assertSame([CourseReceipt::STATUS_FAILED, ['Le fichier de ce ticket est introuvable.']], [$receipt->getStatus(), $receipt->getProcessingErrors()]);
        $left = array_diff($empty(), $before);
        usleep($left !== [] ? 500000 : 0);
        clearstatcache();
        self::assertSame([], array_values(array_intersect($left, $empty())), 'Aucun fichier temporaire vide ne reste.');
    }

    public function testAnArchivedReceiptIsReadOnly(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $cake = $this->article('GATEAU', 'Alimentation');
        $receipt = $this->confirmed([['PAIN', 2.0, 'Alimentation', $bread]]);
        $line = $receipt->getLines()->first();
        $pending = $this->pending([['PAIN', 2.0, 'Alimentation', null]]);
        $pending->archive();
        $receipt->archive();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $page = $this->client->request('GET', $url);
        self::assertStringNotContainsString('Corriger ce ticket', $page->filter('main')->text());
        foreach ([['product' => $cake->getPublicId()], ['product' => '', 'newCreate' => '1', 'newBrand' => 'Test']] as $body) {
            $this->post($url . '/lines/' . $line->getPublicId() . '/product', 'courses_line_product_' . $line->getPublicId(), $body);
            self::assertStringContainsString('ticket non confirmé ou archivé', $this->flash());
        }
        self::assertSame($bread->getPublicId(), $this->reload($receipt)->getLines()->first()->getProduct()?->getPublicId());

        // Un ticket archive avant d'etre confirme ne propose pas de le relire.
        $page = $this->client->request('GET', '/courses/receipts/' . $pending->getPublicId());
        self::assertStringNotContainsString('Relire ce ticket', $page->filter('main')->text());
    }

    public function testTheArticleLinkOfAReceiptOpensItsCard(): void
    {
        $type = (new CourseProductGroup())->setUser($this->user)->setEncryptedName($this->secret('Pain de mie'));
        $this->manager->persist($type);
        $typed = $this->article('PAIN', 'Alimentation')->setGroup($type);
        $alone = $this->article('SEL', 'Alimentation');
        $receipt = $this->confirmed([['PAIN', 2.0, 'Alimentation', $typed], ['SEL', 1.0, 'Alimentation', $alone]]);
        $this->client->loginUser($this->user);
        $links = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId())->filter('tbody a[data-card-url]');
        self::assertCount(2, $links);
        foreach ($links->each(static fn ($link): array => [(string) $link->attr('href'), (string) $link->attr('data-card-url')]) as [$href, $card]) {
            foreach ([$href, $card] as $address) {
                $this->client->request('GET', $address);
                self::assertResponseIsSuccessful($address);
            }
        }
    }

    public function testATypedTextThatIsNotANumberRefusesTheLine(): void
    {
        $service = static::getContainer()->get(CourseReceiptReviewService::class);
        $bread = $this->article('PAIN', 'Alimentation');
        foreach (['quantity' => 'la quantité', 'discount' => 'la remise', 'lineTotal' => 'le montant', 'unitPrice' => 'le prix normal à l\'unité'] as $field => $what) {
            $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $bread]]);
            try {
                $this->confirm($receipt, [[$field => 'abc'] + $this->row('PAIN', 2.0, 'Alimentation', $bread)], 2.0);
                self::fail($field . ' aurait dû être refusé.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('La ligne « PAIN », ' . $what . ' : ' . FrenchNumber::refusal('abc'), $exception->getMessage());
            }
        }
        // Une quantite vide reste 1.
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $bread]]);
        $this->confirm($receipt, [['quantity' => ''] + $this->row('PAIN', 2.0, 'Alimentation', $bread)], 2.0);
        self::assertSame(1.0, $receipt->getLines()->first()->getQuantity());
        self::assertSame([], $service->notices());
    }

    public function testABarcodeAlreadyOnAnotherArticleIsAskedAndNeverDoubled(): void
    {
        $code = '3017620422003';
        $holder = $this->article('PATE A TARTINER', 'Alimentation')->setBarcode($code)->setBarcodeSource('user');
        $other = $this->article('PATE NOISETTE', 'Alimentation');
        $this->manager->flush();
        $row = fn (string $choice, ?CourseProduct $product): array => ['barcode' => $code, 'barcodeChoice' => $choice] + $this->row('NOISETTE 400', 3.0, 'Alimentation', $product);

        // Sans reponse, ou « le laisser »: le code ne bouge pas.
        foreach (['', 'keep', 'autre'] as $choice) {
            $this->confirm($this->pending([['NOISETTE 400', 3.0, 'Alimentation', $other]]), [$row($choice, $other)], 3.0);
            self::assertSame([$code, null], [$holder->getBarcode(), $other->getBarcode()], 'Réponse : ' . $choice);
        }
        // Un nouvel article non plus, meme deux fois dans le ticket.
        $receipt = $this->pending([['NOISETTE 400', 3.0, 'Alimentation', null]]);
        $this->confirm($receipt, [$row('', null)], 3.0);
        self::assertNull($receipt->getLines()->first()->getProduct()?->getBarcode());

        // « Le déplacer »: il passe a l'article choisi, et l'autre ne l'a plus.
        $this->confirm($this->pending([['NOISETTE 400', 3.0, 'Alimentation', $other]]), [$row('move', $other)], 3.0);
        self::assertSame([null, null, $code, 'user'], [$holder->getBarcode(), $holder->getBarcodeSource(), $other->getBarcode(), $other->getBarcodeSource()]);

        // Deux nouveaux articles du meme ticket avec un meme code que personne n'a: un seul le recoit.
        $free = '4006381333931';
        $receipt = $this->pending([['A', 1.0, 'Alimentation', null], ['B', 1.0, 'Alimentation', null]]);
        $this->confirm($receipt, [['barcode' => $free, 'newCreate' => '1'] + $this->row('ARTICLE A', 1.0, 'Alimentation', null), ['barcode' => $free, 'newCreate' => '1'] + $this->row('ARTICLE B', 1.0, 'Alimentation', null)], 2.0);
        self::assertSame([$free, null], array_map(static fn (CourseReceiptLine $line): ?string => $line->getProduct()?->getBarcode(), array_values($receipt->getLines()->toArray())));

        // L'ecran pose la question avec les deux reponses; aucune n'est cochee d'avance.
        $asked = $this->pending([['NOISETTE 400', 3.0, 'Alimentation', $holder], ['PATE', 3.0, 'Alimentation', $other]]);
        foreach ($asked->getLines() as $line) {
            $line->setBarcode($code);
        }
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $rows = $this->client->request('GET', '/courses/receipts/' . $asked->getPublicId() . '/review')->filter('[data-course-receipt-review-target="rows"] [data-review-row]');
        $question = $rows->eq(0)->filter('[data-review-barcode]');
        self::assertStringContainsString('Ce code-barres (' . $code . ') est déjà sur l\'article « PATE NOISETTE ».', $question->text());
        self::assertSame(['move', 'keep'], $question->filter('input[type="radio"]')->each(static fn ($radio): string => (string) $radio->attr('value')));
        self::assertCount(0, $question->filter('input[checked]'));
        self::assertNull($question->attr('disabled'));
        self::assertStringContainsString('code-barres déjà sur un autre article', $rows->eq(0)->filter('[data-review-todo-reasons]')->text());
        self::assertNotNull($rows->eq(1)->filter('[data-review-barcode]')->attr('disabled'), 'La ligne de l\'article qui porte le code ne demande rien.');
    }

    public function testAContentReadOnTheLabelIsOnlyProposed(): void
    {
        $flour = $this->article('FARINE', 'Alimentation');
        $known = $this->article('SUCRE', 'Alimentation')->setPackageQuantity(1000)->setContentUnit('g')->setContentSource('user');
        $guessed = $this->article('RIZ', 'Alimentation')->proposeContent(900, 'g');
        $receipt = $this->pending([['FARINE 500G', 1.0, 'Alimentation', $flour]]);
        $this->confirm($receipt, [
            $this->row('FARINE 500G', 1.0, 'Alimentation', $flour), $this->row('SUCRE 750G', 1.0, 'Alimentation', $known), $this->row('RIZ 1KG', 1.0, 'Alimentation', $guessed),
            $this->row('LESSIVE 6X1,15L', 1.0, 'Maison', null), $this->row('OEUFS X12', 1.0, 'Alimentation', null),
            ['newCreate' => '1', 'newEach' => '330', 'newContentUnit' => 'g'] + $this->row('MIEL 500G', 1.0, 'Alimentation', null),
        ], 6.0);
        $this->manager->flush();
        $this->manager->clear();
        $articles = static::getContainer()->get(CourseArticles::class);
        $state = [];
        foreach ($this->manager->getRepository(CourseProduct::class)->findBy([], ['id' => 'ASC']) as $product) {
            $proposal = $articles->proposal($product);
            $state[$articles->name($product)] = [$product->getPackageQuantity(), $product->getUnitCount(), $product->getContentSource(), $proposal['text'] ?? null, $proposal['source'] ?? null];
        }
        self::assertSame([
            'FARINE' => [null, null, null, '500 g', 'le libellé d\'un ticket'],
            'SUCRE' => [1000.0, null, 'user', null, null],
            'RIZ' => [null, null, null, '900 g', 'Claude'],
            'LESSIVE 6X1,15L' => [null, null, null, '6 × 1,15 l', 'le libellé d\'un ticket'],
            'OEUFS X12' => [null, null, null, '12 pièces', 'le libellé d\'un ticket'],
            'MIEL 500G' => [330.0, null, 'user', null, null],
        ], $state);

        // Sur la fiche: a cote des cases vides, avec « Reprendre ».
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/courses/products/' . $this->reload($flour)->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        $fields = $page->filter('[data-controller~="course-content"]');
        self::assertStringContainsString('Lu dans le libellé d\'un ticket : 500 g', $fields->text());
        self::assertSame(['', '500'], [(string) $fields->filter('[data-course-content-target="each"]')->attr('value'), $fields->filter('button[data-action="course-content#take"]')->attr('data-each')]);

        // Une proposition de Claude remplace en entier celle du ticket; effacer l'une laisse l'origine de l'autre.
        $box = (new CourseProduct())->proposeCount(6, CourseProduct::PROPOSED_BY_TICKET);
        $box->dropKnownProposals();
        self::assertSame([6.0, 'ticket'], [$box->getProposedCount(), $box->getProposedSource()]);
        $box->proposeContent(300, 'g');
        self::assertSame([null, null], [$box->getProposedCount(), $box->getProposedSource()]);
    }

    public function testASharedOperationSurvivesTheReceiptThatCreatedIt(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $first = $this->confirmed([['PAIN', 30.0, 'Alimentation', $bread]]);
        $operation = $this->operation($first);
        $operation->setSignedAmount(50, BankTransaction::TYPE_EXPENSE);
        $second = $this->confirmed([['BROSSE', 20.0, 'Maison', $brush]], $operation);
        self::assertSame(['Alimentation' => 30.0, 'Maison' => 20.0], $this->splits($operation));

        // Corriger le premier ticket ne change pas le montant d'une operation que l'autre porte aussi.
        $this->confirm($first, [$this->row('PAIN', 30.0, 'Alimentation', $bread)], 30.0, $operation);
        $this->manager->flush();
        self::assertSame(50.0, $operation->getAbsoluteAmount());

        $service = static::getContainer()->get(CourseReceiptReviewService::class);
        $service->archive($this->user, $first);
        $this->manager->flush();
        self::assertFalse($operation->isArchived(), 'L\'autre ticket la porte encore.');
        self::assertSame($operation, $this->operation($second));
        self::assertSame(['Alimentation' => 30.0, 'Maison' => 20.0], $this->splits($operation), 'Ce que plus aucun ticket ne porte garde la catégorie de l\'opération.');
        self::assertStringContainsString('elle reste portée par 1 autre ticket', implode(' ', $service->notices()));

        // Le dernier ticket parti, elle s'en va avec lui, comme toute operation creee par un ticket.
        $service->archive($this->user, $second);
        $this->manager->flush();
        self::assertTrue($operation->isArchived());
    }

    public function testAnArchivedOperationIsNotWrittenInTheBankAnyMore(): void
    {
        $receipt = $this->confirmed([['PAIN', 12.0, 'Alimentation', $this->article('PAIN', 'Alimentation')]]);
        $payments = static::getContainer()->get(CourseReceiptPaymentRepository::class);
        self::assertSame([12.0, 0.0, false], [$receipt->getBankedAmount(), $payments->sumOutsideBank($this->user, [$receipt]), $receipt->hasLostBankOperation()]);
        $this->operation($receipt)->archive();
        $this->manager->flush();
        self::assertSame([0.0, 12.0, true], [$receipt->getBankedAmount(), $payments->sumOutsideBank($this->user, [$receipt]), $receipt->hasLostBankOperation()]);

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
        self::assertMatchesRegularExpression('/Dont écrit dans la Banque\s+0,00 €/u', $page->filter('main')->text());
        self::assertStringContainsString('Plus d\'opération dans la Banque pour ce paiement', $page->filter('main')->text());
        self::assertStringContainsString('plus d\'opération dans la Banque', $this->client->request('GET', '/courses/receipts')->filter('tr[data-row-key]')->text());
    }

    public function testASplitRetouchedInTheBankIsKeptWhenAFamilyChanges(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $free = $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]]);
        $touched = $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]]);
        $single = $this->confirmed([['BROSSE', 4.0, 'Maison', $brush]]);
        // Deux tickets regles en une fois: l'article change dans les deux.
        $one = $this->confirmed([['BROSSE', 4.0, 'Maison', $brush]]);
        $shared = $this->operation($one);
        $shared->setSignedAmount(10, BankTransaction::TYPE_EXPENSE);
        $this->confirmed([['PAIN', 2.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]], $shared);
        $split = [['label' => 'Fait main', 'amount' => 9, 'category' => $this->bank['Alimentation']->getPublicId()], ['label' => 'Reste', 'amount' => 1, 'category' => $this->bank['Maison']->getPublicId()]];
        static::getContainer()->get(BankTransactionSplitManager::class)->replace($this->user, $this->operation($touched), $split);
        $this->operation($single)->setCategory($this->bank['Alimentation']);
        $this->manager->flush();
        self::assertNull(static::getContainer()->get(CourseBankDistribution::class)->difference($this->user, $this->operation($free), $free));

        $brush->setCategory($this->families['Loisirs']);
        $followed = static::getContainer()->get(CourseProductCategoryFollower::class)->followProductCategories($this->user, [['product' => $brush, 'from' => $this->families['Maison']]]);
        $this->manager->flush();
        self::assertSame(['lines' => 5, 'receipts' => 3, 'kept' => 2, 'verified' => 0, 'failed' => 0, 'reason' => null], $followed);
        self::assertSame(['Alimentation' => 6.0, 'Loisirs' => 4.0], $this->splits($this->operation($free)), 'Jamais retouchée : elle suit le ticket.');
        self::assertSame(['Alimentation' => 9.0, 'Maison' => 1.0], $this->splits($this->operation($touched)), 'Retouchée : elle est gardée.');
        self::assertSame('Alimentation', $this->operation($single)->getCategory()?->getName(), 'Une catégorie changée à la main aussi.');
        self::assertSame(['Alimentation' => 2.0, 'Loisirs' => 8.0], $this->splits($shared), 'Partagée par deux tickets : écrite une seule fois.');

        // La page du ticket dit la difference, avec les deux repartitions; celle d'un ticket qui suit ne dit rien.
        $this->client->loginUser($this->user);
        $note = $this->client->request('GET', '/courses/receipts/' . $touched->getPublicId())->filter('[data-bank-difference]')->text();
        self::assertStringContainsString('n\'est pas celle du ticket. Elle a été faite ou modifiée dans la Banque : elle y est gardée', $note);
        self::assertStringContainsString('Dans la Banque : Alimentation 9,00 € · Maison 1,00 €', $note);
        self::assertStringContainsString('D\'après ce ticket : Alimentation 6,00 € · Loisirs 4,00 €', $note);
        self::assertCount(0, $this->client->request('GET', '/courses/receipts/' . $free->getPublicId())->filter('[data-bank-difference]'));

        // Le rattachement des familles change: meme regle, et le ticket garde est nomme.
        $follower = static::getContainer()->get(CourseProductCategoryFollower::class);
        $user = $this->manager->getRepository(User::class)->findOneBy(['username' => 'prudence']);
        $family = $this->manager->getRepository(CourseCategory::class)->find($this->families['Loisirs']->getId());
        self::assertInstanceOf(CourseCategory::class, $family);
        self::assertSame(3, $follower->reapplyFamilies($user, [['family' => $family, 'previous' => $family->getParentCategory()]]));
        self::assertCount(2, $follower->notices());
        self::assertStringContainsString('a été modifiée dans la Banque, elle est gardée telle quelle', $follower->notices()[0]);
    }

    public function testCorrectingAReceiptAsksBeforeRedoingASplitRetouchedInTheBank(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $rows = [$this->row('PAIN', 6.0, 'Alimentation', $bread), $this->row('BROSSE', 4.0, 'Maison', $brush)];
        $receipt = $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]]);
        $operation = $this->operation($receipt);
        $id = $operation->getPublicId();
        $distribution = static::getContainer()->get(CourseBankDistribution::class);
        $service = static::getContainer()->get(CourseReceiptReviewService::class);

        // Jamais retouchee: rien a demander, elle suit le ticket corrige.
        self::assertSame([], $distribution->retouchedSplits($this->user, $receipt));
        $corrected = [$this->row('PAIN', 7.0, 'Alimentation', $bread), $this->row('BROSSE', 3.0, 'Maison', $brush)];
        $this->confirm($receipt, $corrected, 10.0, $operation);
        self::assertSame(['Alimentation' => 7.0, 'Maison' => 3.0], $this->splits($operation));

        static::getContainer()->get(BankTransactionSplitManager::class)->replace($this->user, $operation, [
            ['label' => 'Fait main', 'amount' => 9, 'category' => $this->bank['Alimentation']->getPublicId()], ['label' => 'Maison', 'amount' => 1, 'category' => $this->bank['Maison']->getPublicId()],
        ]);
        $this->manager->flush();

        // Sans reponse, avec une reponse inconnue, ou « garder »: les lignes sont corrigees, la repartition reste, et
        // la question reviendra.
        foreach ([[], [$id => 'autre'], [$id => 'keep']] as $choices) {
            $this->confirm($receipt, $rows, 10.0, $operation, $choices);
            self::assertSame(['Alimentation' => 9.0, 'Maison' => 1.0], $this->splits($operation));
            self::assertStringContainsString('modifiée dans la Banque, y est gardée telle quelle', implode(' ', $service->notices()));
            self::assertSame(['Alimentation' => 6.0, 'Maison' => 4.0], $distribution->difference($this->user, $operation, $receipt)['receipt'] ?? null);
            self::assertCount(1, $distribution->retouchedSplits($this->user, $receipt));
        }

        // Le montant de l'operation changerait: une ventilation gardee ne tomberait plus juste, rien n'est enregistre.
        try {
            $this->confirm($receipt, [$this->row('PAIN', 8.0, 'Alimentation', $bread), $rows[1]], 12.0, $operation);
            self::fail('La correction aurait dû être refusée.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('passerait de 10,00 € à 12,00 € : elle ne peut pas être gardée telle quelle', $exception->getMessage());
        }
        $this->manager->flush();
        self::assertSame([10.0, 10.0, 9.0], [$operation->getAbsoluteAmount(), $receipt->getTotalAmount(), $this->splits($operation)['Alimentation']]);

        // La page pose la question, avec la repartition de la Banque; aucune reponse n'est cochee d'avance.
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $page = $this->client->request('GET', $url . '/edit');
        $question = $page->filter('dialog [data-review-split="' . $id . '"]');
        self::assertStringContainsString('Dans la Banque : Alimentation (« Fait main ») 9,00 € · Maison 1,00 €', $question->text());
        self::assertSame(['keep', 'redo'], $question->filter('input[name="bankSplit[' . $id . ']"]')->each(static fn ($radio): string => (string) $radio->attr('value')));
        self::assertCount(0, $question->filter('input[checked]'));

        // « La refaire »: envoyee par le formulaire, elle suit le ticket, et il n'y a plus rien a demander.
        $body = [
            'store' => $this->store->getPublicId(), 'newStoreName' => '', 'purchaseDate' => '2026-11-07', 'totalToPay' => '12', 'bankSplit' => [$id => 'redo'],
            'lines' => [$this->row('PAIN', 8.0, 'Alimentation', $bread), $rows[1]],
            'payments' => [['kind' => 'card', 'amount' => '12', 'account' => $this->account->getPublicId(), 'operation' => $id]],
        ];
        $this->post($url . '/edit', 'courses_receipt_confirm_' . $receipt->getPublicId(), $body);
        self::assertResponseRedirects($url);
        self::assertStringNotContainsString('gardée telle quelle', $this->flash());
        $operation = $this->reload($operation);
        self::assertSame([12.0, ['Alimentation' => 8.0, 'Maison' => 4.0]], [$operation->getAbsoluteAmount(), $this->splits($operation)]);
        self::assertCount(0, $this->client->request('GET', $url . '/edit')->filter('[data-review-split]'));
    }

    public function testJoiningOrLeavingASharedOperationAsksBeforeRedoingItsRetouchedSplit(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $service = static::getContainer()->get(CourseReceiptReviewService::class);
        $distribution = static::getContainer()->get(CourseBankDistribution::class);
        $byHand = ['Alimentation' => 5.0, 'Loisirs' => 45.0];
        // Une operation de 50 € dont un premier ticket porte 30 €, puis retouchee dans la Banque.
        $start = function () use ($bread, $byHand): array {
            $first = $this->confirmed([['PAIN', 30.0, 'Alimentation', $bread]]);
            $operation = $this->operation($first);
            $operation->setSignedAmount(50, BankTransaction::TYPE_EXPENSE);
            $this->manager->flush();
            $retouch = function () use ($operation, $byHand): void {
                static::getContainer()->get(BankTransactionSplitManager::class)->replace($this->user, $operation, array_map(fn (string $name): array => ['label' => $name, 'amount' => $byHand[$name], 'category' => $this->bank[$name]->getPublicId()], array_keys($byHand)));
                $this->manager->flush();
            };
            $retouch();

            return [$first, $operation, $retouch];
        };
        $join = function (BankTransaction $operation, ?array $choices) use ($brush): CourseReceipt {
            $second = $this->pending([['BROSSE', 20.0, 'Maison', $brush]]);
            $this->confirm($second, [$this->row('BROSSE', 20.0, 'Maison', $brush)], 20.0, $operation, $choices);

            return $second;
        };

        // Un ticket rejoint l'operation. Personne pour repondre (confirmation sans relecture): refuse, le ticket reste
        // a relire.
        [$first, $operation] = $start();
        try {
            $join($operation, null);
            self::fail('Sans personne pour répondre, la confirmation aurait dû être refusée.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('a été faite ou modifiée dans la Banque : à vous de dire si elle est gardée ou refaite', $exception->getMessage());
        }
        // Sans reponse: gardee, et la page des deux tickets dit la difference. « La refaire »: d'apres tous les
        // tickets.
        $second = $join($operation, []);
        self::assertSame($byHand, $this->splits($operation));
        self::assertStringContainsString('y est gardée telle quelle', implode(' ', $service->notices()));
        foreach ([$first, $second] as $receipt) {
            self::assertTrue($distribution->difference($this->user, $operation, $receipt)['retouched'] ?? false);
        }

        // Le ticket rattache quitte l'operation (archive): gardee sans reponse, elle reste aussi « retouchee » pour
        // l'autre ticket.
        $service->archive($this->user, $second);
        $this->manager->flush();
        self::assertSame($byHand, $this->splits($operation));
        self::assertStringContainsString('elle reste portée par 1 autre ticket, et sa répartition, faite ou modifiée dans la Banque, y est gardée telle quelle', implode(' ', $service->notices()));
        self::assertTrue($distribution->retouchedSplit($this->user, $operation, $first)['own'] ?? false);
        $second = $join($operation, [$operation->getPublicId() => 'redo']);
        self::assertSame(['Alimentation' => 30.0, 'Maison' => 20.0], $this->splits($operation));

        // Le ticket qui l'avait creee la quitte par une correction (paiement hors de cette operation): meme question.
        [$first, $operation, $retouch] = $start();
        $second = $join($operation, []);
        $this->confirm($first, [$this->row('PAIN', 30.0, 'Alimentation', $bread)], 30.0);
        self::assertNotSame($operation, $this->operation($first));
        self::assertSame([$byHand, false], [$this->splits($operation), $operation->isArchived()]);
        self::assertSame($operation, $this->operation($second));

        [$first, $operation, $retouch] = $start();
        $second = $join($operation, [$operation->getPublicId() => 'redo']);
        $retouch();
        $this->confirm($second, [$this->row('BROSSE', 20.0, 'Maison', $brush)], 20.0, null, [$operation->getPublicId() => 'redo']);
        self::assertSame([[], 'Alimentation'], [$this->splits($operation), $operation->getCategory()?->getName()], 'Refaite avec le ticket qui reste, d\'une seule catégorie : plus de ventilation.');
        self::assertNull($distribution->retouchedSplit($this->user, $operation, $first));

        $retouch();
        $third = $join($operation, []);
        $id = $operation->getPublicId();

        // Les pages: la liste des operations dit la repartition retouchee, et la page du ticket la demande avec
        // l'archivage.
        $waiting = $this->pending([['BROSSE', 50.0, 'Maison', $brush]]);
        $this->client->loginUser($this->user);
        $this->client->xmlHttpRequest('GET', '/courses/receipts/' . $third->getPublicId() . '/bank-candidates', ['amount' => '20', 'date' => '2026-11-07', 'current' => $id]);
        $found = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['candidates'], 'split', 'id');
        self::assertSame([true, true], [$found[$id]['own'], $found[$id]['shared']]);
        self::assertEqualsCanonicalizing([['name' => 'Alimentation', 'amount' => '5,00'], ['name' => 'Loisirs', 'amount' => '45,00']], $found[$id]['parts']);
        $url = '/courses/receipts/' . $third->getPublicId();
        $question = $this->client->request('GET', $url)->filter('dialog#archive-split [data-review-split="' . $id . '"]');
        self::assertStringContainsString('La refaire d\'après les autres tickets de cette opération', $question->text());
        self::assertCount(0, $question->filter('input[checked]'));
        self::assertCount(0, $this->client->request('GET', '/courses/receipts/' . $waiting->getPublicId())->filter('dialog#archive-split'), 'Un ticket sans opération partagée ne demande rien.');
        $this->post($url . '/archive', 'courses_receipt_archive_' . $third->getPublicId(), ['bankSplit' => [$id => 'redo']]);
        self::assertResponseRedirects('/courses/receipts');
        self::assertStringContainsString('sa répartition a été refaite', $this->flash());
        $operation = $this->reload($operation);
        self::assertSame([[], 'Alimentation'], [$this->splits($operation), $operation->getCategory()?->getName()]);
    }

    public function testAnOperationSplitBeforeItsReceiptsIsNotSplitTwice(): void
    {
        // Ventilee a la main avant tout ticket, puis partagee par deux tickets: l'un parti, une seule ventilation
        // reste.
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(50, BankTransaction::TYPE_EXPENSE)->setCategory($this->bank['Loisirs']);
        $this->manager->persist($operation);
        $this->manager->flush();
        static::getContainer()->get(BankTransactionSplitManager::class)->replace($this->user, $operation, [
            ['label' => 'Loisirs', 'amount' => 25, 'category' => $this->bank['Loisirs']->getPublicId()], ['label' => 'Maison', 'amount' => 25, 'category' => $this->bank['Maison']->getPublicId()],
        ]);
        $this->manager->flush();
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        // Les deux tickets de la meme enseigne attendent ensemble: le premier peut n'en prendre qu'une part.
        $second = $this->pending([['BROSSE', 20.0, 'Maison', $brush]]);
        $redo = [$operation->getPublicId() => 'redo'];
        $first = $this->pending([['PAIN', 30.0, 'Alimentation', $bread]]);
        $this->confirm($first, [$this->row('PAIN', 30.0, 'Alimentation', $bread)], 30.0, $operation, $redo);
        $this->confirm($second, [$this->row('BROSSE', 20.0, 'Maison', $brush)], 20.0, $operation);
        self::assertSame(['Alimentation' => 30.0, 'Maison' => 20.0], $this->splits($operation));
        static::getContainer()->get(CourseReceiptReviewService::class)->archive($this->user, $second);
        $this->manager->flush();
        self::assertSame(['Alimentation' => 30.0, 'Loisirs' => 20.0], $this->splits($operation), 'La part que plus aucun ticket ne porte retrouve la catégorie d\'avant.');
    }

    public function testAReceiptAloneOnAnOperationNeverLosesItsRetouchedSplitWithoutAsking(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $rows = [$this->row('PAIN', 50.0, 'Alimentation', $bread)];
        $service = static::getContainer()->get(CourseReceiptReviewService::class);
        $distribution = static::getContainer()->get(CourseBankDistribution::class);
        $existing = function (): BankTransaction {
            $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(50, BankTransaction::TYPE_EXPENSE)->setCategory($this->bank['Loisirs']);
            $this->manager->persist($operation);
            $this->manager->flush();

            return $operation;
        };
        $byHand = ['Loisirs' => 10.0, 'Maison' => 40.0];
        $split = function (BankTransaction $operation) use ($byHand): void {
            static::getContainer()->get(BankTransactionSplitManager::class)->replace($this->user, $operation, array_map(fn (string $name): array => ['label' => $name, 'amount' => $byHand[$name], 'category' => $this->bank[$name]->getPublicId()], array_keys($byHand)));
            $this->manager->flush();
        };

        // Ventilee a la main avant le ticket: personne pour repondre, il reste a relire; sans reponse, elle est gardee
        // et reste reconnue.
        $operation = $existing();
        $split($operation);
        $receipt = $this->pending([['PAIN', 50.0, 'Alimentation', $bread]]);
        self::assertTrue($distribution->retouchedSplit($this->user, $operation, $receipt)['made'] ?? false);
        try {
            $this->confirm($receipt, $rows, 50.0, $operation, null);
            self::fail('Sans personne pour répondre, la confirmation aurait dû être refusée.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('à vous de dire si elle est gardée ou refaite', $exception->getMessage());
        }
        $this->confirm($receipt, $rows, 50.0, $operation);
        self::assertSame($byHand, $this->splits($operation));
        self::assertTrue($distribution->difference($this->user, $operation, $receipt)['retouched'] ?? false);
        // Quittee telle qu'elle etait avant le ticket: rien ne serait perdu, rien n'est demande.
        self::assertFalse($distribution->retouchedSplit($this->user, $operation, $receipt)['leaving'] ?? true);

        // Retouchee apres le ticket, puis ticket archive ou operation quittee: gardee sans reponse, remise comme avant
        // a la demande.
        foreach (['archive', 'correction'] as $path) {
            foreach (['keep' => $byHand, '' => $byHand, 'redo' => []] as $choice => $expected) {
                $operation = $existing();
                $receipt = $this->confirmed([['PAIN', 50.0, 'Alimentation', $bread]], $operation);
                self::assertSame('Alimentation', $operation->getCategory()?->getName());
                $split($operation);
                self::assertTrue($distribution->retouchedSplit($this->user, $operation, $receipt)['leaving'] ?? false);
                $choices = $choice === '' ? [] : [$operation->getPublicId() => $choice];
                if ($path === 'archive') {
                    $service->archive($this->user, $receipt, $choices);
                    $this->manager->flush();
                } else {
                    $this->confirm($receipt, $rows, 50.0, null, $choices);
                }
                self::assertSame($expected, $this->splits($operation), $path . ' ' . $choice);
                self::assertFalse($operation->isArchived());
                self::assertStringContainsString($choice === 'redo' ? 'a retrouvé sa catégorie d\'avant' : 'est détachée du ticket ; sa répartition, faite ou modifiée dans la Banque, y est gardée telle quelle', implode(' ', $service->notices()));
                if ($choice === 'redo') {
                    self::assertSame('Loisirs', $operation->getCategory()?->getName());
                }
            }
        }

        // Une simple categorie changee dans la Banque est gardee de meme, et le ticket suivant la demandera encore.
        $operation = $existing();
        $receipt = $this->confirmed([['PAIN', 50.0, 'Alimentation', $bread]], $operation);
        $operation->setCategory($this->bank['Maison']);
        $this->manager->flush();
        $service->archive($this->user, $receipt);
        $this->manager->flush();
        self::assertSame('Maison', $operation->getCategory()?->getName());
        self::assertNotNull($distribution->retouchedSplit($this->user, $operation, $this->pending([['PAIN', 50.0, 'Alimentation', $bread]])));

        // Creee par le ticket, retouchee, puis remplacee par une correction: archivee avec sa repartition, pas
        // supprimee.
        $receipt = $this->confirmed([['PAIN', 50.0, 'Alimentation', $bread]]);
        $created = $this->operation($receipt);
        $split($created);
        $this->confirm($receipt, $rows, 50.0);
        self::assertNotSame($created, $this->operation($receipt));
        self::assertSame([true, $byHand], [$created->isArchived(), $this->splits($created)]);

        // La commande n'a personne a qui demander: elle garde, et le dit.
        $operation = $existing();
        $receipt = $this->confirmed([['PAIN', 50.0, 'Alimentation', $bread]], $operation);
        $split($operation);
        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:confirm-sure'));
        $tester->execute(['--archive' => [$receipt->getPublicId()]]);
        self::assertStringContainsString('y est gardée telle quelle', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame($byHand, $this->splits($operation));

        // La page: la question avec l'archivage, puis « La refaire » sur la difference d'un ticket dont la repartition
        // a ete gardee.
        $operation = $existing();
        $receipt = $this->confirmed([['PAIN', 50.0, 'Alimentation', $bread]], $operation);
        $split($operation);
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $page = $this->client->request('GET', $url);
        self::assertStringContainsString('La remettre comme avant le ticket', $page->filter('dialog#archive-split [data-review-split]')->text());
        $button = $page->filter('[data-bank-difference] form[action="' . $url . '/redo-split"]');
        self::assertStringContainsString('La refaire d\'après ce ticket', $button->text());
        $this->client->request('POST', $url . '/redo-split', ['_token' => 'faux', 'operation' => $operation->getPublicId()]);
        self::assertResponseStatusCodeSame(403);
        $this->post($url . '/redo-split', 'courses_receipt_redo_split_' . $receipt->getPublicId(), ['operation' => 'inconnue']);
        self::assertStringContainsString('rien n\'a été changé dans la Banque', $this->flash());
        $this->post($url . '/redo-split', 'courses_receipt_redo_split_' . $receipt->getPublicId(), ['operation' => $operation->getPublicId()]);
        self::assertResponseRedirects($url);
        self::assertStringContainsString('a été refaite dans la Banque', $this->flash());
        $operation = $this->reload($operation);
        self::assertSame([[], 'Alimentation'], [$this->splits($operation), $operation->getCategory()?->getName()]);
        self::assertCount(0, $this->client->request('GET', $url)->filter('[data-bank-difference], dialog#archive-split'));
    }

    public function testASplitWrittenBeforeTheTraceExistedIsRecognisedToo(): void
    {
        $receipt = $this->confirmed([['PAIN', 6.0, 'Alimentation', $this->article('PAIN', 'Alimentation')], ['BROSSE', 4.0, 'Maison', $this->article('BROSSE', 'Maison')]]);
        $operation = $this->operation($receipt);
        // L'empreinte que pose la migration: sans les libelles.
        $parts = [$this->bank['Alimentation']->getId() . ':600', $this->bank['Maison']->getId() . ':400'];
        sort($parts);
        $operation->setReceiptSplit(sha1($this->bank['Alimentation']->getId() . '|' . implode(',', $parts)));
        $distribution = static::getContainer()->get(CourseBankDistribution::class);
        self::assertSame([], $distribution->retouched([$receipt]));
        // Un libelle de ligne retouche compte aussi.
        static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($operation)[0]->setEncryptedLabel($this->secret('Goûter'));
        $this->manager->flush();
        self::assertSame([$operation->getId() => true], $distribution->retouched([$receipt]));
    }

    public function testASecondRequestToClaudeIsNotSentWhileTheFirstRuns(): void
    {
        FakeReceiptAiClient::$response = ['store_name' => 'X', 'chain' => null, 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 1, 'lines' => [], 'payments' => [], 'notes' => ''];
        $receipt = $this->pending([['INCONNU', 2.0, 'Alimentation', null]]);
        $receipt->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setEncryptedOcrRawText($this->secret("MARCHE EXEMPLE\nINCONNU 2,00\nTOTAL 2,00"));
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $lock = static::getContainer()->get(CourseQueue::class)->receiptLock($receipt->getPublicId());
        self::assertTrue($lock->acquire());
        foreach (['ai-read' => 'courses_receipt_ai_', 'recognize-lines' => 'courses_receipt_recognize_', 'recognize-line' => 'courses_receipt_reask_'] as $route => $token) {
            $this->post($url . '/' . $route, $token . $receipt->getPublicId(), ['label' => 'INCONNU']);
            self::assertResponseRedirects($url . '/review');
            self::assertStringContainsString('rien n\'a été envoyé en double', $this->flash(), $route);
        }
        self::assertSame([[], []], [FakeReceiptAiClient::$calls, FakeProductAiClient::$asked]);
        $lock->release();
        $this->post($url . '/recognize-line', 'courses_receipt_reask_' . $receipt->getPublicId(), ['label' => 'INCONNU']);
        self::assertStringNotContainsString('en double', $this->flash());
        self::assertTrue($lock->acquire(), 'Le verrou est rendu après la demande.');
        $lock->release();
    }

    public function testTheListSaysWhichPaymentsAreNotABankOperation(): void
    {
        $why = CourseReceiptAutoConfirmer::NOTE_PREFIX . ' : aucune opération de 43,16 € dans la Banque.';
        $receipt = $this->pending([['PAIN', 83.16, 'Alimentation', $this->article('PAIN', 'Alimentation')]]);
        $receipt->setReadingNotes([$why])->setDetectedPayments([
            ['label' => 'BON', 'amount' => 20.0, 'kind' => CourseParsedPayment::KIND_VOUCHER], ['label' => 'CB', 'amount' => 43.16, 'kind' => CourseParsedPayment::KIND_CARD], ['label' => 'BON', 'amount' => 20.0, 'kind' => CourseParsedPayment::KIND_VOUCHER],
        ]);
        $plain = $this->pending([['SEL', 2.0, 'Alimentation', null]]);
        $plain->setDetectedPayments([['label' => 'CB', 'amount' => 2.0, 'kind' => CourseParsedPayment::KIND_CARD]]);
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/courses/receipts');
        self::assertStringContainsString('Total du ticket : 83,16 €', $page->filter('main')->text());
        $notes = $page->filter('[data-detected-payments]');
        self::assertCount(1, $notes, 'Rien à expliquer quand tout est payé par le compte.');
        self::assertSame('Paiements lus sur le ticket : Carte bancaire 43,16 € · Bon d\'achat ou de réduction 40,00 € (hors Banque : pas une opération de votre compte).', preg_replace('/[ \t\r\n]+/', ' ', $notes->text()));

        // La raison se lit a la relecture, plus a la correction du ticket une fois confirme.
        $url = '/courses/receipts/' . $receipt->getPublicId();
        self::assertStringContainsString($why, $this->client->request('GET', $url . '/review')->filter('main')->text());
        $receipt = $this->reload($receipt);
        $receipt->markConfirmed();
        $this->manager->flush();
        self::assertStringNotContainsString($why, $this->client->request('GET', $url . '/edit')->filter('main')->text());
    }

    /**
     * Les empreintes a montants seuls sont completees par la migration: renommer une categorie reste ensuite sans
     * effet.
     */
    public function testRenamingABankCategoryDoesNotTurnAReceiptSplitIntoAHandMadeOne(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $receipts = [];
        foreach (['juste', 'libelle change'] as $case) {
            $receipts[$case] = $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]]);
        }
        $receipts['simple'] = $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread]]);
        $splits = static::getContainer()->get(BankTransactionSplitRepository::class);
        $splits->findForTransaction($this->operation($receipts['libelle change']))[0]->setEncryptedLabel($this->secret('Goûter'));
        $connection = $this->manager->getConnection();
        $written = [];
        foreach ($receipts as $case => $receipt) {
            $operation = $this->operation($receipt);
            $written[$case] = (string) $operation->getReceiptSplit();
            $operation->setReceiptSplit(substr($written[$case], 0, 40));
        }
        $kept = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('A LA MAIN'))->setSignedAmount(5, BankTransaction::TYPE_EXPENSE)->setReceiptSplit('main');
        $this->manager->persist($kept);
        $this->manager->flush();
        $bank = static fn (): array => [
            array_map(static fn (array $row): array => array_diff_key($row, ['receipt_split' => true]), $connection->fetchAllAssociative('SELECT * FROM bank_transaction ORDER BY id')),
            $connection->fetchAllAssociative('SELECT * FROM bank_transaction_split ORDER BY id'),
            $connection->fetchAllAssociative('SELECT * FROM bank_category ORDER BY id'),
        ];
        $before = $bank();

        require_once dirname(__DIR__, 2) . '/migrations/Version20261224030000.php';
        foreach ([3, 0] as $changed) {
            /** @var \Doctrine\Migrations\AbstractMigration $migration hors de l'autoload: son type ne se deduit pas */
            $migration = (new \ReflectionClass('DoctrineMigrations\\Version20261224030000'))->newInstance($connection, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            self::assertCount($changed, $migration->getSql(), 'Rejouée, la migration ne fait plus rien.');
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters());
            }
        }
        self::assertSame($before, $bank(), 'Seule la colonne technique change.');
        foreach ($receipts as $case => $receipt) {
            $this->manager->refresh($this->operation($receipt));
            self::assertSame($written[$case], $this->operation($receipt)->getReceiptSplit(), 'La même empreinte que celle que pose l\'application.');
        }
        $this->manager->refresh($kept);
        self::assertSame('main', $kept->getReceiptSplit());

        $this->bank['Alimentation']->setName('Alimentation et boissons');
        $this->bank['Maison']->setName('Logement');
        $this->manager->flush();
        self::assertSame([$this->operation($receipts['libelle change'])->getId() => true], static::getContainer()->get(CourseBankDistribution::class)->retouched(array_values($receipts)));
    }

    public function testASplitWrittenByAReceiptThatLeftIsNotTakenForAHandMadeOne(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $lines = [['PAIN', 6.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]];
        $rows = array_map(fn (array $line): array => $this->row(...$line), $lines);
        $own = ['Alimentation' => 6.0, 'Maison' => 4.0];
        $service = static::getContainer()->get(CourseReceiptReviewService::class);
        $distribution = static::getContainer()->get(CourseBankDistribution::class);

        // Operation creee par le ticket, verifiee dans la Banque, ticket archive: elle reste, ventilee par lui.
        $first = $this->confirmed($lines);
        $operation = $this->operation($first)->markVerified();
        $this->manager->flush();
        $service->archive($this->user, $first);
        $this->manager->flush();
        self::assertSame([false, $own], [$operation->isArchived(), $this->splits($operation)]);
        self::assertNull($distribution->retouchedSplit($this->user, $operation, $this->pending($lines)));

        // Un nouveau ticket la reprend sans qu'il y ait rien a demander (null: personne pour repondre), puis la quitte.
        $second = $this->pending($lines);
        $this->confirm($second, $rows, 10.0, $operation, null);
        $service->archive($this->user, $second);
        $this->manager->flush();
        self::assertSame($own, $this->splits($operation));
        self::assertNull($distribution->retouchedSplit($this->user, $operation, $this->pending($lines)), 'Rendue comme avant, elle reste celle du premier ticket.');

        // Changee ensuite dans la Banque: reconnue, et dite « modifiee depuis », pas « faite avant tout ticket ».
        static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($operation)[0]->setEncryptedLabel($this->secret('Goûter'));
        $this->manager->flush();
        $found = $distribution->retouchedSplit($this->user, $operation, $this->pending($lines));
        self::assertSame(false, $found['made'] ?? null);

        // Archivee avec le ticket, puis retablie dans la Banque: toujours la ventilation du ticket.
        $third = $this->confirmed($lines);
        $created = $this->operation($third);
        $service->archive($this->user, $third);
        self::assertTrue($created->isArchived());
        $created->unarchive();
        $this->manager->flush();
        self::assertNull($distribution->retouchedSplit($this->user, $created, $this->pending($lines)));
    }

    /** Le rattachement des familles ne depend pas du nom « Alimentation », et ce qui reste a choisir est nomme. */
    public function testFamiliesAreAttachedAgainEvenWhenTheFoodCategoryWasRenamed(): void
    {
        $this->families['Loisirs']->setName('Animalerie');
        $this->bank['Alimentation']->setName('Alimentation et boissons');
        $this->bank['Loisirs']->archive();
        $this->bank['Maison']->archive();
        $this->manager->flush();
        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:remap-categories'));
        self::assertSame(0, $tester->execute([]));
        $said = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('« Animalerie » (compte n° ' . $this->user->getId() . ') : aucune catégorie en service ne porte le nom « Animaux » dans la Banque', $said);
        self::assertStringContainsString('« Papeterie »', $said);
        self::assertStringContainsString('ne sait pas rattacher : « Famille Maison »', $said);
        self::assertStringNotContainsString('« Famille Alimentation »', $said);
        self::assertSame(3, $this->manager->getRepository(BankCategory::class)->count(['user' => $this->user]), 'Aucune categorie creee.');
        self::assertSame('Loisirs', $this->reload($this->families['Loisirs'])->getParentCategory()?->getName());
        $daily = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:bank:generate'));
        self::assertSame(0, $daily->execute([]));
        self::assertStringContainsString('« Animalerie » (compte n° ' . $this->user->getId() . ')', $daily->getDisplay());

        // La categorie attendue existe: la commande la rattache.
        $this->manager->persist((new BankCategory())->setUser($this->manager->find(User::class, $this->user->getId()))->setName('Animaux')->setType(BankCategory::TYPE_EXPENSE));
        $this->manager->flush();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Animalerie : « Loisirs » -> « Animaux »', $tester->getDisplay());
        self::assertSame('Animaux', $this->reload($this->families['Loisirs'])->getParentCategory()?->getName());
    }

    /**
     * Compte initialise: une categorie de la Banque renommee n'est pas recreee; la page demande celle de chaque famille
     * concernee.
     */
    public function testARenamedBankCategoryIsNeverCreatedAgainAndTheFamiliesPageAsks(): void
    {
        $seeder = static::getContainer()->get(CourseCategorySeeder::class);
        $this->manager->remove($this->families['Alimentation']);
        $this->manager->remove($this->families['Loisirs']);
        $this->manager->remove($this->families['Maison']);
        $this->manager->flush();
        $seeder->ensureForUser($this->user);
        $names = fn (): array => array_map(static fn (BankCategory $category): string => $category->getName(), $this->manager->getRepository(BankCategory::class)->findBy(['user' => $this->user], ['id' => 'ASC']));
        foreach (['Animaux', 'Papeterie', 'Sport', 'À classer', 'Enfants'] as $name) {
            self::assertContains($name, $names(), 'Premiere initialisation: tout est cree.');
        }
        $bank = $this->manager->getRepository(BankCategory::class);
        $bank->findOneBy(['name' => 'Animaux'])->setName('Compagnons');
        $bank->findOneBy(['name' => 'Papeterie'])->setName('Fournitures');
        $this->manager->remove(\App\Tests\Support\Readable::one($this->manager->getRepository(CourseCategory::class), 'name', 'Papeterie', ['user' => $this->user]));
        $this->manager->flush();
        $before = $names();

        $seeder->ensureForUser($this->user);
        self::assertSame([], $seeder->remap($this->user));
        self::assertSame($before, $names(), 'Aucune categorie creee sous l\'ancien nom.');
        self::assertSame('Compagnons', \App\Tests\Support\Readable::one($this->manager->getRepository(CourseCategory::class), 'name', 'Animalerie', ['user' => $this->user])->getParentCategory()->getName());

        $this->client->loginUser($this->user);
        $question = $this->client->request('GET', '/courses/categories')->filter('#familles-a-rattacher');
        self::assertCount(1, $question->filter('form'));
        self::assertStringContainsString('« Papeterie »', $question->text());
        self::assertCount(0, $question->filter('option[selected]'));
        $form = $question->filter('form')->form();
        $this->client->submit($form);
        self::assertStringContainsString('Rien n\'a été changé', $this->flash());
        $chosen = $this->manager->getRepository(BankCategory::class)->findOneBy(['name' => 'Fournitures'])->getPublicId();
        $form = $this->client->request('GET', '/courses/categories')->filter('#familles-a-rattacher form')->form(['bankCategory' => $chosen]);
        $this->client->submit($form);
        self::assertStringContainsString('« Papeterie » est maintenant rattachée à « Fournitures »', $this->flash());
        self::assertCount(0, $this->client->request('GET', '/courses/categories')->filter('#familles-a-rattacher'));
        self::assertSame($before, $names());
    }

    /**
     * Retrait d'un versement de garde dont l'operation regle deux tickets: confirmation, detachement, puis nouveau
     * rattachement possible.
     */
    public function testRemovingANannyPaymentDetachesTheReceiptsItsOperationPays(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $month = (new \App\Entity\MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde')->setNannyDisplayName('Garde')->setMonth('2026-11');
        $adjustment = (new \App\Entity\MonthlyPaymentAdjustment())->setUser($this->user)->setNannySnapshotKey('garde')->setKind(\App\Entity\MonthlyPaymentAdjustment::KIND_MANUAL)->setLabel('Depart')->setAmount(100)->setTargetPayment($month);
        $installment = (new \App\Entity\MonthlyPaymentInstallment())->setUser($this->user)->setPayment($month)->setAmount(30)->setPaidOn(new \DateTime('2026-11-07'));
        foreach ([$month, $adjustment, $installment] as $entity) {
            $this->manager->persist($entity);
        }
        $operation = static::getContainer()->get(\App\Service\KidCareBankBridge::class)->createExpenseForInstallment($this->user, $installment, $this->account, $this->bank['Loisirs']);
        $this->manager->flush();
        $first = $this->pending([['PAIN', 12.0, 'Alimentation', $bread]]);
        $second = $this->confirmed([['PAIN', 18.0, 'Alimentation', $bread]], $operation);
        $this->confirm($first, [$this->row('PAIN', 12.0, 'Alimentation', $bread)], 12.0, $operation);
        self::assertSame([12.0, 18.0], [$first->getBankedAmount(), $second->getBankedAmount()]);
        $this->client->loginUser($this->user);
        $payments = fn (): array => array_map(intval(...), $this->manager->getConnection()->fetchFirstColumn('SELECT COUNT(*) FROM course_receipt_payment WHERE bank_transaction_id IS NOT NULL UNION ALL SELECT COUNT(*) FROM course_receipt_payment p JOIN bank_transaction t ON t.id = p.bank_transaction_id UNION ALL SELECT COUNT(*) FROM monthly_payment_installment'));

        // Sans confirmation: rien n'est supprime.
        $url = '/monthly-payment/installments/' . $installment->getPublicId() . '/delete';
        $this->post($url, 'payment_installment_delete_' . $installment->getPublicId());
        self::assertSame([2, 2, 1], $payments());
        self::assertResponseRedirects('/monthly-payment/installments/' . $installment->getPublicId() . '/remove');
        $page = $this->client->followRedirect();
        $text = (string) preg_replace('/[ \t\r\n]+/', ' ', $page->filter('main')->text());
        self::assertStringContainsString('Ticket du 07/11/2026, Marché Exemple, 12,00 €', $text);
        self::assertStringContainsString('Ticket du 07/11/2026, Marché Exemple, 18,00 €', $text);
        self::assertStringContainsString('ne peut pas être annulée', $text);

        $this->client->submit($page->filter('form[action="' . $url . '"]')->form());
        self::assertSame([0, 0, 0], $payments(), 'Aucun lien vers une operation supprimee.');
        $this->manager->clear();
        foreach ([$first, $second] as $receipt) {
            $kept = $this->reload($receipt);
            self::assertTrue($kept->isConfirmed());
            self::assertSame([0.0, true], [$kept->getBankedAmount(), $kept->hasLostBankOperation()]);
            $shown = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
            self::assertStringContainsString('Plus d\'opération dans la Banque pour ce paiement', $shown->filter('main')->text());
            self::assertCount(1, $shown->filter('a[href="/courses/receipts/' . $receipt->getPublicId() . '/edit"]'));
        }

        // « Corriger ce ticket » permet de le rattacher a une autre operation.
        $this->user = $this->reload($this->user);
        $this->account = $this->manager->find(BankAccount::class, $this->account->getId());
        $other = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(12, BankTransaction::TYPE_EXPENSE);
        $this->manager->persist($other);
        $this->manager->flush();
        $receipt = $this->manager->find(CourseReceipt::class, $first->getId());
        $this->confirm($receipt, [$this->row('PAIN', 12.0, 'Alimentation', $bread)], 12.0, $other);
        self::assertSame($other, $this->operation($receipt));
        self::assertSame([12.0, false], [$receipt->getBankedAmount(), $receipt->hasLostBankOperation()]);
    }

    /** Virement interne dont l'operation miroir regle un ticket: le ticket est nomme, conserve et detache. */
    public function testRemovingANannyPaymentDetachesTheReceiptOfTheMirrorOperation(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $month = (new \App\Entity\MonthlyPayment())->setUser($this->user)->setNannySnapshotKey('garde')->setNannyDisplayName('Garde')->setMonth('2026-11');
        $adjustment = (new \App\Entity\MonthlyPaymentAdjustment())->setUser($this->user)->setNannySnapshotKey('garde')->setKind(\App\Entity\MonthlyPaymentAdjustment::KIND_MANUAL)->setLabel('Depart')->setAmount(100)->setTargetPayment($month);
        $installment = (new \App\Entity\MonthlyPaymentInstallment())->setUser($this->user)->setPayment($month)->setAmount(18)->setPaidOn(new \DateTime('2026-11-07'));
        $savings = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Livret'))->setType(BankAccount::TYPE_SAVINGS)->setInitialBalance(0)->setInitialBalanceDate(new \DateTime('2026-01-01'));
        foreach ([$month, $adjustment, $installment, $savings] as $entity) {
            $this->manager->persist($entity);
        }
        $operation = static::getContainer()->get(\App\Service\KidCareBankBridge::class)->createExpenseForInstallment($this->user, $installment, $this->account, $this->bank['Loisirs']);
        $this->manager->flush();
        $receipt = $this->confirmed([['PAIN', 18.0, 'Alimentation', $bread]], $operation);
        // La conversion est refusee tant que le ticket est rattache: il est detache avant, puis rattache a l'operation
        // miroir.
        $payment = $this->manager->getRepository(\App\Entity\CourseReceiptPayment::class)->findOneBy(['receipt' => $receipt])->setBankTransaction(null);
        $this->manager->flush();
        $payment->setBankTransaction(static::getContainer()->get(\App\Service\BankTransferManager::class)->convertToTransfer($this->user, $operation, $savings));
        $this->manager->flush();

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/monthly-payment/installments/' . $installment->getPublicId() . '/remove');
        self::assertStringContainsString('Ticket du 07/11/2026, Marché Exemple, 18,00 €', (string) preg_replace('/[ \t\r\n]+/', ' ', $page->filter('main')->text()));
        $this->client->submit($page->filter('form[action$="/delete"]')->form());
        self::assertSame([0, 0, 1], array_map(intval(...), $this->manager->getConnection()->fetchFirstColumn('SELECT COUNT(*) FROM bank_transaction UNION ALL SELECT COUNT(*) FROM course_receipt_payment WHERE bank_transaction_id IS NOT NULL UNION ALL SELECT COUNT(*) FROM course_receipt_payment')));
        $this->manager->clear();
        self::assertTrue($this->reload($receipt)->isConfirmed());
    }

    /** Une famille archivee suffit a dire que le compte est deja initialise. */
    public function testAnAccountWhoseOnlyFamilyIsArchivedIsNotSetUpAgain(): void
    {
        $this->manager->remove($this->families['Loisirs']);
        $this->manager->remove($this->families['Maison']);
        $this->families['Alimentation']->archive();
        $this->manager->flush();
        $seeder = static::getContainer()->get(CourseCategorySeeder::class);
        $seeder->ensureForUser($this->user);
        self::assertSame(3, $this->manager->getRepository(BankCategory::class)->count(['user' => $this->user]));
        self::assertContains('Papeterie', array_column($seeder->pending($this->user), 'family'));
    }

    /** L'annulation d'un import conserve une operation non modifiee qui paie un ticket. */
    public function testUndoingABankImportKeepsTheOperationsThatPayAReceipt(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $brush = $this->article('BROSSE', 'Maison');
        $batch = (new \App\Entity\BankImportBatch())->setUser($this->user)->setAccount($this->account)->setOriginalFilename('releve.csv')->setImportedCount(5);
        $this->manager->persist($batch);
        $undo = static::getContainer()->get(\App\Service\BankImportUndoService::class);
        $operations = [];
        foreach (['une famille' => 10, 'ventilee' => 10, 'partagee' => 25, 'ticket archive' => 10, 'sans ticket' => 10] as $case => $amount) {
            $operations[$case] = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE)->setCategory($this->bank['Alimentation'])->setImportBatch($batch);
            $operations[$case]->setImportedStateHash($undo->fingerprint($operations[$case]));
            $this->manager->persist($operations[$case]);
        }
        $this->manager->flush();
        $this->confirmed([['PAIN', 10.0, 'Alimentation', $bread]], $operations['une famille']);
        $this->confirmed([['PAIN', 6.0, 'Alimentation', $bread], ['BROSSE', 4.0, 'Maison', $brush]], $operations['ventilee']);
        $other = $this->pending([['PAIN', 10.0, 'Alimentation', $bread]]);
        $this->confirmed([['PAIN', 15.0, 'Alimentation', $bread]], $operations['partagee']);
        $this->confirm($other, [$this->row('PAIN', 10.0, 'Alimentation', $bread)], 10.0, $operations['partagee']);
        $this->confirmed([['PAIN', 10.0, 'Alimentation', $bread]], $operations['ticket archive'])->archive();
        $this->manager->flush();
        foreach (['une famille', 'partagee'] as $case) {
            self::assertSame($operations[$case]->getImportedStateHash(), $undo->fingerprint($operations[$case]), 'Rien d\'autre que le ticket ne protège cette opération.');
        }
        $before = $this->splits($operations['ventilee']);

        $this->client->loginUser($this->user);
        $this->post('/bank/imports/' . $batch->getPublicId() . '/undo', 'bank_import_undo_' . $batch->getPublicId());
        self::assertStringContainsString('2 opérations créées par cet import archivées ; 3 opérations conservées, car modifiées, ventilées, attribuées à une personne ou converties en virement interne depuis, vérifiées à la main après l\'import, avec une pièce jointe, ou rattachées à un ticket de courses ou à une charge anticipée.', $this->flash());
        $archived = array_map(fn (BankTransaction $operation): bool => $this->reload($operation)->isArchived(), $operations);
        self::assertSame(['une famille' => false, 'ventilee' => false, 'partagee' => false, 'ticket archive' => true, 'sans ticket' => true], $archived);
        self::assertSame($before, $this->splits($this->reload($operations['ventilee'])));
    }

    /** La categorie par defaut est referencee par son identifiant: un renommage est sans effet. */
    public function testRenamingTheDefaultBankCategoryChangesNothing(): void
    {
        $this->defaultCategory('Alimentation');
        $this->bank['Alimentation']->setName('Nourriture');
        $this->manager->flush();
        $receipt = $this->pending([]);
        $this->confirm($receipt, [$this->adjustment(12.0)], 12.0);
        self::assertSame($this->bank['Alimentation'], $this->operation($receipt)->getCategory());
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($this->user);
        $parents = [];
        foreach ($this->manager->getRepository(CourseCategory::class)->findBy(['user' => $this->user]) as $family) {
            $parents[$family->getName()] = $family->getParentCategory()?->getName();
        }
        self::assertArrayNotHasKey('Vêtements', $parents, 'Compte deja initialise: aucune famille ajoutee sans categorie de la Banque.');
        self::assertSame('Loisirs', $parents['Jouets & Loisirs'] ?? null, 'Une famille fournie dont la categorie existe s\'ajoute.');
        self::assertSame(0, $this->manager->getRepository(BankCategory::class)->count(['user' => $this->user, 'name' => 'Alimentation']));
        $this->client->loginUser($this->user);
        foreach (['/courses/categories', '/courses/receipts'] as $url) {
            $page = $this->client->request('GET', $url);
            self::assertCount(0, $page->filter('#categorie-par-defaut, [data-bank-fallback-notice]'), $url);
        }
    }

    /**
     * Sans reference enregistree, l'unique categorie active nommee « Alimentation » est enregistree comme categorie par
     * defaut.
     */
    public function testAHandMadeFoodCategoryIsKeptByItsIdentifierWithoutAnyQuestion(): void
    {
        self::assertFalse($this->bank['Alimentation']->isDefault());
        $fallback = static::getContainer()->get(CourseBankFallback::class);
        self::assertNull($fallback->question($this->user));
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($this->user);
        self::assertGreaterThan(3, $this->manager->getRepository(CourseCategory::class)->count(['user' => $this->user]), 'Les familles fournies sont créées.');
        // La reference est enregistree en base meme sans famille a ajouter.
        $stored = fn (): mixed => $this->manager->getConnection()->fetchOne('SELECT fallback_bank_category_id FROM course_settings WHERE user_id = ?', [$this->user->getId()]);
        $this->manager->getConnection()->executeStatement('UPDATE course_settings SET fallback_bank_category_id = NULL');
        $this->manager->refresh(static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user));
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($this->user);
        self::assertEquals($this->bank['Alimentation']->getId(), $stored());
        $this->bank['Alimentation']->setName('Nourriture');
        $this->manager->flush();
        self::assertSame($this->bank['Alimentation'], $fallback->get($this->user));

        // Deux categories de ce nom: aucune n'est retenue.
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setFallbackBankCategory(null);
        $this->bank['Alimentation']->setName('Alimentation');
        $this->bank['Maison']->setName('ALIMENTATION');
        $this->manager->flush();
        self::assertNotNull($fallback->question($this->user));
    }

    /**
     * Sans categorie par defaut active, un montant sans famille bloque la confirmation; la page affiche ce montant et
     * un champ de choix.
     */
    public function testAnUnfiledAmountAsksItsBankCategoryWhenTheDefaultOneIsArchived(): void
    {
        $this->defaultCategory('Alimentation');
        $this->bank['Alimentation']->archive();
        $receipt = $this->pending([]);
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId() . '/review';
        $body = ['store' => $this->store->getPublicId(), 'purchaseDate' => '2026-11-07', 'totalToPay' => '12', 'lines' => [$this->adjustment(12.0)], 'payments' => [['kind' => 'card', 'amount' => '12', 'account' => $this->account->getPublicId(), 'operation' => CourseReceiptReviewService::OPERATION_NEW]]];
        $this->post($url, 'courses_receipt_confirm_' . $receipt->getPublicId(), $body);
        self::assertResponseIsSuccessful();
        $page = $this->client->getCrawler();
        $question = $page->filter('[data-review-unfiled]');
        self::assertStringContainsString('les 12,00 € de ce ticket qu\'aucune famille ne range', (string) preg_replace('/[ \t\r\n]+/', ' ', $question->text()));
        self::assertSame(['À choisir', 'Loisirs', 'Maison'], $question->filter('option')->each(static fn ($option): string => $option->text()));
        self::assertCount(0, $question->filter('option[selected]'), 'Rien n\'est choisi d\'avance.');
        self::assertStringContainsString('« Alimentation » de la Banque, prise par défaut par les Courses, est archivée', $page->filter('[data-bank-fallback-notice]')->text());
        self::assertSame('ARRONDI', $page->filter('[data-course-receipt-review-target="rows"] input[name="lines[0][rawLabel]"]')->attr('value'), 'La saisie est gardée.');
        $receipt = $this->reload($receipt);
        self::assertTrue($receipt->isPendingReview());
        self::assertSame(0, $this->manager->getRepository(BankTransaction::class)->count([]));

        $this->post($url, 'courses_receipt_confirm_' . $receipt->getPublicId(), $body + ['bankCategory' => $this->bank['Alimentation']->getPublicId()]);
        self::assertCount(1, $this->client->getCrawler()->filter('[data-review-unfiled]'), 'Une catégorie archivée n\'est pas une réponse.');
        $this->post($url, 'courses_receipt_confirm_' . $receipt->getPublicId(), $body + ['bankCategory' => $this->bank['Loisirs']->getPublicId()]);
        self::assertResponseRedirects('/courses/receipts/' . $receipt->getPublicId());
        $receipt = $this->reload($receipt);
        self::assertSame(['Loisirs', 12.0], [$this->operation($receipt)->getCategory()?->getName(), $this->operation($receipt)->getAbsoluteAmount()]);
        // La categorie du ticket est preselectionnee a la correction et reprise par reapplyCategories().
        $edit = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/edit');
        self::assertSame('Loisirs', $edit->filter('[data-review-unfiled] option[selected]')->text());
        $user = $receipt->getUser();
        self::assertNotNull($user);
        self::assertSame(['done' => 1, 'kept' => 0], static::getContainer()->get(CourseBankDistribution::class)->reapplyCategories($user, $receipt));
        self::assertSame('Loisirs', $this->operation($receipt)->getCategory()?->getName());
    }

    /**
     * Operation sans categorie superieure a son ticket: le reste exige une categorie, et la ventilation egale le
     * montant de l'operation.
     */
    public function testTheUncoveredRestOfAnOperationIsAskedAndTheSplitAlwaysEqualsTheOperation(): void
    {
        $bread = $this->article('PAIN', 'Maison');
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(50, BankTransaction::TYPE_EXPENSE);
        $this->manager->persist($operation);
        $this->manager->flush();
        $this->bank['Alimentation']->archive();
        $other = $this->pending([['PAIN', 20.0, 'Maison', $bread]]);
        $receipt = $this->pending([['PAIN', 30.0, 'Maison', $bread]]);
        try {
            $this->confirm($receipt, [$this->row('PAIN', 30.0, 'Maison', $bread)], 30.0, $operation);
            self::fail('Le reste de l\'opération n\'a pas de catégorie.');
        } catch (CourseBankCategoryMissing $exception) {
            self::assertSame(20.0, $exception->amount);
        }
        self::assertCount(0, $receipt->getPayments());
        $this->confirm($receipt, [$this->row('PAIN', 30.0, 'Maison', $bread)], 30.0, $operation, [], 'Loisirs');
        self::assertSame(['Loisirs' => 20.0, 'Maison' => 30.0], $this->splits($operation));

        // Second ticket sans famille: sa part suit la categorie du ticket, puis bloque le detachement une fois celle-ci
        // archivee.
        $this->confirm($other, [$this->adjustment(20.0)], 20.0, $operation, [], 'Loisirs');
        self::assertSame(['Loisirs' => 20.0, 'Maison' => 30.0], $this->splits($operation));
        $this->bank['Loisirs']->archive();
        $this->manager->flush();
        try {
            static::getContainer()->get(CourseReceiptReviewService::class)->archive($this->user, $receipt);
            self::fail('La part de l\'autre ticket n\'a plus de catégorie.');
        } catch (CourseBankCategoryMissing $exception) {
            self::assertStringContainsString('Rien n\'a été changé', $exception->getMessage());
        }
        self::assertFalse($receipt->isArchived());
        self::assertCount(1, $receipt->getPayments());
        self::assertSame(['Loisirs' => 20.0, 'Maison' => 30.0], $this->splits($operation));
    }

    /** La confirmation automatique laisse a relire un ticket dont un montant n'a pas de categorie, et note le motif. */
    public function testAnUnfiledAmountIsNeverConfirmedWithoutSomeoneToAnswer(): void
    {
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(12, BankTransaction::TYPE_EXPENSE);
        $this->manager->persist($operation);
        $this->bank['Alimentation']->archive();
        $receipt = $this->pending([]);
        $receipt->setEncryptedStoreNameGuess($this->secret('Marché Exemple'))->setDetectedTotal(12.0)->addLine((new CourseReceiptLine())->setUser($this->user)->setKind(CourseReceiptLine::KIND_ADJUSTMENT)->setEncryptedRawLabel($this->secret('ARRONDI'))->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setLineTotal(12.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $this->manager->flush();
        $confirmer = static::getContainer()->get(CourseReceiptAutoConfirmer::class);
        $outcome = $confirmer->attemptAndNote($this->user, $receipt);
        $this->manager->flush();
        self::assertFalse($outcome['confirmed']);
        self::assertStringContainsString('12,00 € de ce ticket n\'ont pas de catégorie de la Banque', implode(' ', $receipt->getReadingNotes()));
        self::assertTrue($receipt->isPendingReview());
        self::assertNull($operation->getCategory());

        // Avec une categorie par defaut active, le ticket est confirme.
        $this->defaultCategory('Maison');
        self::assertTrue($confirmer->attemptAndNote($this->user, $receipt)['confirmed']);
        self::assertSame($this->bank['Maison'], $operation->getCategory());
    }

    /**
     * Famille rattachee a une categorie archivee de la Banque: la page de relecture l'indique et exige une categorie
     * pour ce ticket.
     */
    public function testAFamilyOnAnArchivedBankCategoryAsksWhichOneToTake(): void
    {
        $this->defaultCategory('Alimentation');
        $this->bank['Loisirs']->archive();
        $bread = $this->article('PAIN', 'Alimentation');
        $game = $this->article('JEU', 'Loisirs');
        $receipt = $this->pending([['JEU', 12.0, 'Loisirs', $game]]);
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId() . '/review';
        $body = ['store' => $this->store->getPublicId(), 'purchaseDate' => '2026-11-07', 'totalToPay' => '12', 'lines' => [$this->row('JEU', 12.0, 'Loisirs', $game)], 'payments' => [['kind' => 'card', 'amount' => '12', 'account' => $this->account->getPublicId(), 'operation' => CourseReceiptReviewService::OPERATION_NEW]]];
        $this->post($url, 'courses_receipt_confirm_' . $receipt->getPublicId(), $body);
        self::assertResponseIsSuccessful();
        $question = $this->client->getCrawler()->filter('[data-review-unfiled]');
        $text = (string) preg_replace('/[ \t\r\n]+/', ' ', $question->text());
        self::assertStringContainsString('les 12,00 € de ce ticket sans catégorie active', $text);
        self::assertStringContainsString('La catégorie « Loisirs » de la Banque est archivée', $text);
        self::assertSame(['À choisir', 'Alimentation', 'Maison'], $question->filter('option')->each(static fn ($option): string => $option->text()));
        self::assertCount(0, $question->filter('option[selected]'));
        self::assertTrue($this->reload($receipt)->isPendingReview());
        self::assertSame(0, $this->manager->getRepository(BankTransaction::class)->count([]));

        $this->post($url, 'courses_receipt_confirm_' . $receipt->getPublicId(), $body + ['bankCategory' => $this->bank['Maison']->getPublicId()]);
        self::assertResponseRedirects('/courses/receipts/' . $receipt->getPublicId());
        $receipt = $this->reload($receipt);
        self::assertSame(['Maison', 12.0], [$this->operation($receipt)->getCategory()?->getName(), $this->operation($receipt)->getAbsoluteAmount()]);
        $user = $receipt->getUser();
        self::assertNotNull($user);
        static::getContainer()->get(CourseBankDistribution::class)->reapplyCategories($user, $receipt);
        self::assertSame('Maison', $this->operation($receipt)->getCategory()?->getName());
    }

    /** Ticket de plusieurs familles dont une sur une categorie archivee: seule sa part est demandee. */
    public function testOnlyThePartOnAnArchivedBankCategoryIsAsked(): void
    {
        $this->defaultCategory('Alimentation');
        $bread = $this->article('PAIN', 'Alimentation');
        $game = $this->article('JEU', 'Loisirs');
        $this->bank['Loisirs']->archive();
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $bread], ['JEU', 3.0, 'Loisirs', $game]]);
        $rows = [$this->row('PAIN', 2.0, 'Alimentation', $bread), $this->row('JEU', 3.0, 'Loisirs', $game)];
        try {
            $this->confirm($receipt, $rows, 5.0);
            self::fail('La part de la catégorie archivée exige un choix.');
        } catch (\InvalidArgumentException|\DomainException $exception) {
            self::assertInstanceOf(CourseBankCategoryMissing::class, $exception);
            self::assertSame([3.0, ['Loisirs']], [$exception->amount, $exception->archived]);
        }
        self::assertCount(0, $receipt->getPayments());
        $this->confirm($receipt, $rows, 5.0, null, [], 'Maison');
        self::assertSame(['Alimentation' => 2.0, 'Maison' => 3.0], $this->splits($this->operation($receipt)));
    }

    /** Traitements automatiques: aucune ecriture dans une categorie archivee de la Banque, et le motif est rendu. */
    public function testNoAutomaticPassWritesIntoAnArchivedBankCategory(): void
    {
        $this->defaultCategory('Alimentation');
        $bread = $this->article('PAIN', 'Alimentation');
        $game = $this->article('JEU', 'Loisirs');
        $confirmed = $this->confirmed([['PAIN', 2.0, 'Alimentation', $bread]]);
        $this->bank['Loisirs']->archive();
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(12, BankTransaction::TYPE_EXPENSE);
        $this->manager->persist($operation);
        $receipt = $this->pending([['JEU', 12.0, 'Loisirs', $game]]);
        $receipt->setEncryptedStoreNameGuess($this->secret('Marché Exemple'));
        $this->manager->flush();
        $outcome = static::getContainer()->get(CourseReceiptAutoConfirmer::class)->attemptAndNote($this->user, $receipt);
        self::assertFalse($outcome['confirmed']);
        self::assertStringContainsString('la catégorie « Loisirs » de la Banque est archivée', implode(' ', $receipt->getReadingNotes()));
        self::assertTrue($receipt->isPendingReview());
        self::assertNull($operation->getCategory());

        // Article reclasse dans la famille concernee: le ticket confirme garde sa famille et sa categorie.
        $previous = $bread->getCategory();
        $bread->setCategory($this->families['Loisirs']);
        $followed = static::getContainer()->get(\App\Service\Course\CourseProductCategoryFollower::class)->followProductCategories($this->user, [['product' => $bread, 'from' => $previous]]);
        self::assertSame(1, $followed['failed']);
        self::assertStringContainsString('la catégorie « Loisirs » de la Banque est archivée', (string) $followed['reason']);
        self::assertSame($this->bank['Alimentation'], $this->operation($confirmed)->getCategory());
    }

    /**
     * Page des familles: motif, formulaire de choix de la categorie par defaut et rattachement optionnel des familles.
     */
    public function testTheFamiliesPageAsksWhichBankCategoryReplacesTheArchivedOne(): void
    {
        $this->defaultCategory('Alimentation');
        $this->bank['Alimentation']->archive();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $seeder = static::getContainer()->get(CourseCategorySeeder::class);
        $seeder->ensureForUser($this->user);
        self::assertSame([3, 3], [$this->manager->getRepository(CourseCategory::class)->count([]), $this->manager->getRepository(BankCategory::class)->count([])], 'Rien n\'est créé sans choix.');
        $question = $this->client->request('GET', '/courses/categories')->filter('#categorie-par-defaut');
        self::assertStringContainsString('La catégorie « Alimentation » de la Banque, prise par défaut par les Courses, est archivée', $question->text());
        self::assertStringContainsString('Famille Alimentation', $question->text());
        self::assertCount(0, $question->filter('option[selected]'));
        $this->post('/courses/bank-default', 'courses_bank_default', ['bankCategory' => $this->bank['Alimentation']->getPublicId(), 'families' => '1']);
        self::assertStringContainsString('Rien n\'a été changé', $this->flash());

        $this->client->submit($this->client->request('GET', '/courses/categories')->filter('#categorie-par-defaut form')->selectButton('La prendre par défaut et y rattacher cette famille')->form(['bankCategory' => $this->bank['Maison']->getPublicId()]));
        self::assertStringContainsString('« Maison » de la Banque est maintenant prise par défaut ; 1 famille y est rattachée', $this->flash());
        self::assertSame('Maison', $this->reload($this->families['Alimentation'])->getParentCategory()?->getName());
        self::assertCount(0, $this->client->request('GET', '/courses/categories')->filter('#categorie-par-defaut'));
    }

    /** La mention « partagée avec d'autres tickets » n'apparait que si un autre ticket porte l'operation. */
    public function testAnOperationLargerThanItsOnlyReceiptIsNotSaidShared(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(50, BankTransaction::TYPE_EXPENSE)->setCategory($this->bank['Loisirs']);
        $this->manager->persist($operation);
        $this->manager->flush();
        $other = $this->pending([['PAIN', 20.0, 'Alimentation', $bread]]);
        $receipt = $this->confirmed([['PAIN', 30.0, 'Alimentation', $bread]], $operation);
        $operation->setCategory($this->bank['Maison']);
        foreach (static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($operation) as $split) {
            $this->manager->remove($split);
        }
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
        $text = (string) preg_replace('/[ \t\r\n]+/', ' ', $page->filter('main')->text());
        self::assertStringContainsString('opération de 50,00 €, dont 30,00 € payés pour ce ticket', $text);
        self::assertStringContainsString('La refaire d\'après ce ticket', $text);
        self::assertStringNotContainsString('partagée avec d\'autres tickets', $text);
        self::assertStringNotContainsString('les tickets de cette opération', $text);

        $this->confirm($other, [$this->row('PAIN', 20.0, 'Alimentation', $bread)], 20.0, $operation);
        $page = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
        self::assertStringContainsString('opération de 50,00 € partagée avec d\'autres tickets', (string) preg_replace('/[ \t\r\n]+/', ' ', $page->filter('main')->text()));
    }

    /** Un echec de lecture se dit en francais, sans chemin, nom de reglage ni erreur d'un programme. */
    public function testAReadingFailureNeverShowsATechnicalMessage(): void
    {
        $path = sys_get_temp_dir() . '/ticket-casse-' . bin2hex(random_bytes(4)) . '.xlsx';
        file_put_contents($path, "PK\x03\x04 ceci n'est pas un classeur");
        try {
            $receipt = static::getContainer()->get(\App\Service\Course\CourseReceiptImportService::class)->import($this->user, new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'casse.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true), null);
        } catch (\App\Service\Course\CourseReadingException $exception) {
            self::fail('Le format devait être accepté : ' . $exception->getMessage());
        } finally {
            @unlink($path);
        }
        self::assertSame([CourseReceipt::STATUS_FAILED, ['La lecture de ce fichier s\'est arrêtée sur une erreur inattendue du serveur.']], [$receipt->getStatus(), $receipt->getProcessingErrors()]);

        // Un programme absent: la raison reste dans l'exception d'origine, pour le journal.
        try {
            (new \App\Service\Course\ImageTextExtractor('/chemin/prive/tesseract', 'fra'))->extract(__FILE__);
            self::fail('Un programme absent ne lit rien.');
        } catch (\App\Service\Course\CourseReadingException $exception) {
            self::assertStringNotContainsString('chemin', $exception->getMessage());
            self::assertStringNotContainsString('TESSERACT_BINARY_PATH', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        }
        self::assertSame('phrase', \App\Service\Course\CourseReadingException::shown(new \RuntimeException('C:\\prive'), 'phrase'));
    }

    public function testAFileTheServerCannotStoreLeavesNoReceiptAndNoTechnicalMessage(): void
    {
        $preparer = static::getContainer()->get(\App\Service\Course\CourseReceiptImportService::class);
        $path = sys_get_temp_dir() . '/ticket-binaire-' . bin2hex(random_bytes(4)) . '.bin';
        file_put_contents($path, random_bytes(64));
        try {
            $preparer->import($this->user, new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'x.bin', null, null, true), null);
            self::fail('Ce format est refusé.');
        } catch (\App\Service\Course\CourseReadingException $exception) {
            self::assertStringContainsString('Format non pris en charge', $exception->getMessage());
        } finally {
            @unlink($path);
        }
        $this->manager->flush();
        self::assertSame([], $this->manager->getRepository(CourseReceipt::class)->findAll(), 'Aucun ticket « en cours de lecture » sans fichier.');
    }

    /** Les lignes personnelles d'un TIFF ne peuvent pas etre masquees: il est refuse a l'envoi, avec les formats acceptes. */
    public function testATiffIsRefusedWhenItIsSent(): void
    {
        $path = sys_get_temp_dir() . '/ticket-tiff-' . bin2hex(random_bytes(4)) . '.tif';
        file_put_contents($path, "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 256, 4, 1, 10) . pack('V', 0));
        try {
            $file = new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'ticket.tif', null, null, true);
            self::assertSame('image/tiff', $file->getMimeType());
            $form = static::getContainer()->get('form.factory')->create(\App\Form\CourseReceiptUploadType::class, null, ['csrf_protection' => false]);
            $form->submit(['file' => $file]);
            self::assertStringContainsString('Format non pris en charge. Formats acceptés', (string) $form->getErrors(true));
            $message = '';
            try {
                static::getContainer()->get(\App\Service\Course\CourseReceiptImportService::class)->import($this->user, $file, null, null, true);
            } catch (\App\Service\Course\CourseReadingException $exception) {
                $message = $exception->getMessage();
            }
            self::assertStringContainsString('Format non pris en charge. Formats acceptés', $message);
        } finally {
            @unlink($path);
        }
        $this->manager->flush();
        self::assertSame([], $this->manager->getRepository(CourseReceipt::class)->findAll());
    }

    /** Le chargement d'un dossier lit les tableurs comme l'envoi, et nomme les fichiers qu'il ne sait pas lire. */
    public function testTheFolderImportReadsSpreadsheetsAndNamesTheIgnoredFiles(): void
    {
        $folder = sys_get_temp_dir() . '/tickets-' . bin2hex(random_bytes(4));
        mkdir($folder);
        try {
            foreach (['Csv' => 2.5, 'Xls' => 3.5, 'Xlsx' => 4.5] as $format => $price) {
                $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
                $book->getActiveSheet()->fromArray([['SUPERMARCHE EXEMPLE'], ['Article', 'Quantité', 'Prix'], ['POMMES', 1, $price], ['TOTAL', '', $price]]);
                \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, $format)->save($folder . '/tableur-' . $format . '.' . strtolower($format));
            }
            file_put_contents($folder . '/video.mp4', 'x');
            file_put_contents($folder . '/vide.txt', '');
            $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(static::$kernel))->find('app:courses:import-folder'));
            self::assertSame(0, $tester->execute(['folder' => $folder]));
            $said = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        } finally {
            array_map('unlink', glob($folder . '/*') ?: []);
            rmdir($folder);
        }
        self::assertStringContainsString('video.mp4 IGNORE format non pris en charge', $said);
        self::assertStringContainsString('vide.txt REFUSE Ce fichier est vide (0 octet) : il n\'y a rien à lire.', $said);
        self::assertStringContainsString('5 fichier(s) :', $said);
        self::assertStringContainsString('1 ignoré(s) car leur format n\'est pas pris en charge', $said);
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $texts = array_map(static fn (CourseReceipt $receipt): string => $encryption->decrypt((string) $receipt->getEncryptedOcrRawText()), $this->manager->getRepository(CourseReceipt::class)->findBy([], ['id' => 'ASC']));
        self::assertCount(3, $texts, $said);
        foreach (['2.5', '3.5', '4.5'] as $rank => $price) {
            self::assertStringContainsString('POMMES', $texts[$rank]);
            self::assertStringContainsString($price, str_replace(',', '.', $texts[$rank]));
        }
    }

    /** Un ticket archive ne se relit par aucun chemin: lire maintenant, format, commande. */
    public function testAnArchivedReceiptIsNeverReadAgain(): void
    {
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', null]]);
        $receipt->setEncryptedOcrRawText($this->secret("MARCHE EXEMPLE\nPAIN 9,00\nTOTAL 9,00"));
        $this->attachmentWithoutFile($receipt);
        $receipt->setStatus(CourseReceipt::STATUS_PROCESSING)->archive();
        $this->manager->flush();
        $service = static::getContainer()->get(\App\Service\Course\CourseReceiptImportService::class);
        $service->readPending($receipt);
        self::assertFalse($service->reread($this->user, $receipt));
        try {
            $service->rereadWithAi($this->user, $receipt, null, '', '');
            self::fail('Un ticket archivé ne part pas à Claude.');
        } catch (\App\Service\Course\Ai\CourseAiException $exception) {
            self::assertStringContainsString('est archivé', $exception->getMessage());
        }
        $this->client->loginUser($this->user);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $this->post($url . '/read-now', 'courses_receipt_read_' . $receipt->getPublicId());
        self::assertResponseRedirects('/courses/receipts');
        self::assertStringContainsString('est archivé', $this->flash());
        $this->client->request('GET', $url . '/format');
        self::assertResponseRedirects('/courses/receipts');
        $this->post($url . '/format', 'courses_format_' . $receipt->getPublicId(), ['format' => ['name' => 'Exemple', 'detectText' => 'MARCHE EXEMPLE']]);
        self::assertResponseRedirects('/courses/receipts');
        self::assertSame([], $this->manager->getRepository(\App\Entity\CourseReceiptFormat::class)->findAll());
        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:read'));
        $tester->execute(['receipt' => $receipt->getPublicId()]);
        self::assertStringContainsString('archivé, il n\'est plus modifiable', $tester->getDisplay());
        $receipt = $this->reload($receipt);
        self::assertSame([CourseReceipt::STATUS_PROCESSING, 1, 2.0], [$receipt->getStatus(), $receipt->getLines()->count(), $receipt->getTotalAmount()]);
    }

    /**
     * Une page longue demande plus de temps, sans jamais poser une limite a un processus qui n'en a pas (il
     * s'arreterait plus tard, n'importe ou).
     */
    public function testALongPageNeverArmsATimeLimitOnAProcessThatHasNone(): void
    {
        if ((int) ini_get('max_execution_time') !== 0) {
            self::markTestSkipped('Ce PHP a déjà une limite de temps.');
        }
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', null]]);
        $receipt->setStatus(CourseReceipt::STATUS_PROCESSING);
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $this->post('/courses/receipts/' . $receipt->getPublicId() . '/read-now', 'courses_receipt_read_' . $receipt->getPublicId());
        self::assertSame('0', ini_get('max_execution_time'));
    }

    // Outils.

    /**
     * Chaque refus de la relecture nomme le champ a corriger: la page y revient (course_receipt_review_controller.js).
     */
    public function testARefusedConfirmationNamesTheFieldToCorrect(): void
    {
        $bread = $this->article('PAIN', 'Alimentation');
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $bread]]);
        $this->client->loginUser($this->user);
        $row = $this->row('PAIN', 2.0, 'Alimentation', $bread);
        $payment = ['kind' => 'card', 'amount' => '2', 'account' => $this->account->getPublicId(), 'operation' => CourseReceiptReviewService::OPERATION_NEW];
        $body = ['store' => $this->store->getPublicId(), 'purchaseDate' => '2026-11-07', 'totalToPay' => '2', 'lines' => [$row], 'payments' => [$payment]];
        $cases = [
            'purchaseDate' => ['purchaseDate' => ''],
            'store' => ['store' => ''],
            'totalToPay' => ['totalToPay' => ''],
            'lines[0][category]' => ['lines' => [['category' => ''] + $row]],
            'lines[0][quantity]' => ['lines' => [['quantity' => 'abc'] + $row]],
            'lines[4][lineTotal]' => ['lines' => [0 => $row, 4 => ['lineTotal' => 'abc'] + $row]],
            'payments[0][account]' => ['payments' => [['account' => ''] + $payment]],
        ];
        foreach ($cases as $field => $fault) {
            $this->post('/courses/receipts/' . $receipt->getPublicId() . '/review', 'courses_receipt_confirm_' . $receipt->getPublicId(), $fault + $body);
            self::assertResponseIsSuccessful($field);
            $refusal = $this->client->getCrawler()->filter('#review-refusal li');
            self::assertCount(1, $refusal, $field);
            self::assertNotSame('', trim($refusal->text()), $field);
            $named = (string) $refusal->attr('data-field');
            self::assertCount(1, $this->client->getCrawler()->filter('form [name="' . $named . '"]'), $field . ' : le champ nommé existe dans la page (' . $named . ').');
            // Les lignes sont renumerotees a l'affichage: la cinquieme cle envoyee est la deuxieme ligne montree.
            self::assertSame($field === 'lines[4][lineTotal]' ? 'lines[1][lineTotal]' : $field, $named);
        }

        // Plusieurs saisies refusees: toutes en une fois. Un montant illisible ne fait pas refuser aussi leur somme.
        $this->post('/courses/receipts/' . $receipt->getPublicId() . '/review', 'courses_receipt_confirm_' . $receipt->getPublicId(), [
            'purchaseDate' => '2026-02-31',
            'store' => '',
            'lines' => [['category' => '', 'quantity' => 'abc'] + $row, ['lineTotal' => 'abc', 'discount' => 'x'] + $row],
            'payments' => [['account' => ''] + $payment],
        ] + $body);
        $refusals = $this->client->getCrawler()->filter('#review-refusal li');
        self::assertSame(['purchaseDate', 'store', 'lines[0][category]', 'lines[0][quantity]', 'lines[1][lineTotal]', 'lines[1][discount]', 'payments[0][account]'], $refusals->extract(['data-field']));
        self::assertStringContainsString('7 points empêchent la confirmation de ce ticket', $this->client->getCrawler()->filter('#review-refusal[role="alert"]')->text());

        // Total different des lignes et des paiements, eux d'accord: seul le total est refuse. Trois sommes
        // differentes: les deux ecarts.
        $this->post('/courses/receipts/' . $receipt->getPublicId() . '/review', 'courses_receipt_confirm_' . $receipt->getPublicId(), ['totalToPay' => '3', 'store' => ''] + $body);
        self::assertSame(['store', 'totalToPay'], $this->client->getCrawler()->filter('#review-refusal li')->extract(['data-field']));
        $this->post('/courses/receipts/' . $receipt->getPublicId() . '/review', 'courses_receipt_confirm_' . $receipt->getPublicId(), ['totalToPay' => '3', 'payments' => [['amount' => '5'] + $payment]] + $body);
        self::assertSame(['totalToPay', 'payments[0][amount]'], $this->client->getCrawler()->filter('#review-refusal li')->extract(['data-field']));
        self::assertCount(0, $this->manager->getRepository(\App\Entity\BankTransaction::class)->findBy(['user' => $this->user->getId()]));
        self::assertTrue($this->reload($receipt)->isPendingReview());
    }

    public function testAnAmountPaidWithLoyaltyMoneyIsNamedAmongThePaymentsOutsideTheBank(): void
    {
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $this->article('PAIN', 'Alimentation')]]);
        $receipt->setPurchaseDate(new \DateTime('today'))->addPayment((new CourseReceiptPayment())->setUser($this->user)->setKind(CourseParsedPayment::KIND_LOYALTY)->setAmount(2.0));
        $receipt->markConfirmed();
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/courses/dashboard');
        self::assertStringContainsString('dont 2,00 € hors Banque', $page->filter('main')->text());
        self::assertCount(1, $page->filter('[data-tippy-content*="cagnotte de fidélité"]'));
        self::assertStringContainsString('dont 2,00 € hors Banque (espèces, titres-restaurant, bons d\'achat, cagnotte de fidélité)', $this->client->request('GET', '/')->filter('main')->text());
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

    /** @return array<string, string> une ligne d'ajustement sans famille */
    private function adjustment(float $amount): array
    {
        return ['rawLabel' => 'ARRONDI', 'kind' => CourseReceiptLine::KIND_ADJUSTMENT, 'product' => '', 'newProductName' => '', 'category' => '', 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => (string) $amount, 'discount' => ''];
    }

    private function defaultCategory(string $name): void
    {
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setFallbackBankCategory($this->bank[$name]);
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

    private function attachmentWithoutFile(CourseReceipt $receipt): CourseAttachment
    {
        $attachment = (new CourseAttachment())->setUser($this->user)->setReceipt($receipt)->setEncryptedOriginalName($this->secret('ticket.jpg'))->setMimeType('image/jpeg')->setMeasures(10, str_repeat('a', 64))->setEncrypted(true);
        $this->manager->persist($attachment);
        $this->manager->flush();

        return $attachment;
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
        $flashes = json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }
}
