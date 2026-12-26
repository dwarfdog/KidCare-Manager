<?php

namespace App\Tests\Functional;

use App\Entity\CourseAiUsage;
use App\Entity\CourseLineHint;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseLineHintRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\CourseTextKey;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductMatcher;
use App\Service\Course\Recognition\CourseLineHinter;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Les lignes d'un ticket qu'aucun article ne reconnait (un ticket allemand): Claude dit ce qu'elles sont, ses reponses
 * sont gardees chiffrees et montrees a cote de la ligne, jamais appliquees d'office.
 *
 * Aucune demande ne sort: App\Tests\Support\FakeProductAiClient repond a la place de Claude.
 */
final class CourseLineHintTest extends WebTestCase
{
    private const LIDL = <<<'TXT'
        Lidl
        FR-99000 EXEMPLEVILLE
        Article P.U.EUR Qté EUR
        Lait demi ecreme 0,98 3 2,94 A
        Bananes vrac 1,68 A
        0,845 kg x 1,99 EUR/kg
        Savon liquide 1,49 1 1,49 B
        Réduction Lidl Plus -0,10
        A payer 6,01
        Carte 6,01
        4195 127750/01/33/02 05.09.26 19:08:13
        lidl.fr
        TXT;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;
    private ReceiptReviewFixture $fixture;
    private User $user;
    private string $directory;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        FakeProductAiClient::$calls = [];
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('relecture')->setPassword('test-password')->setEmail('relecture@example.test')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->entityManager->flush();
        $this->fixture = new ReceiptReviewFixture($this->entityManager, $this->encryption, static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        // Le ticket a relire: 8 lignes, dont deux sans article (« Bio Dinkel Vollkornbrot » et « COQUILLETTE 500G »).
        $this->fixture->fill(40, 8);
        // Un type de produit en service que Claude peut reprendre.
        $this->fixture->article('Pain de mie complet', $this->fixture->category('Épicerie salée'), $this->fixture->type('Pain', 'kg'), 'Harrys');
        $this->entityManager->flush();
        $this->fixture->matchLikeImport(static::getContainer()->get(CourseProductMatcher::class));
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
        $this->directory = sys_get_temp_dir() . '/course-hint-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        parent::tearDown();
    }

    /**
     * A la demande, depuis la relecture: une seule demande pour les lignes sans article; la reponse est gardee
     * chiffree, montree a cote de la ligne avec « Reprendre », jamais posee dans les champs; un type en service est
     * repris; une ligne non identifiee n'est pas redemandee; rien de personnel ne part.
     */
    public function testClaudeSaysWhatTheUnknownLinesAreAndTheReviewShowsItBesideTheLineWithoutApplyingIt(): void
    {
        $url = '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review';
        // Claude n'est pas configure sur ce serveur: aucun bouton.
        self::assertCount(0, $this->client->request('GET', $url)->filter('form[data-review-ask-claude]'));
        // Claude reconnait le pain (un type en service, ecrit autrement) et ne sait pas dire ce que sont les
        // coquillettes.
        FakeProductAiClient::$asker = fn (string $tool, string $instruction): array => ['lines' => array_map(static fn (array $line): array => match ($line['label']) {
            'Bio Dinkel Vollkornbrot' => ['id' => $line['id'], 'type' => 'pain', 'brand' => 'K-Bio', 'precision' => 'complet à l\'épeautre', 'content_quantity' => 500, 'content_unit' => 'g', 'unit_count' => 1, 'family' => 'Boissons', 'confidence' => 'high'],
            default => ['id' => $line['id'], 'type' => null, 'brand' => null, 'precision' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'family' => null, 'confidence' => 'low'],
        }, $this->sentLines($instruction))];
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        // Rien n'est demande a l'affichage. Le bouton dit combien de lignes partiraient.
        self::assertSame([], FakeProductAiClient::$asked);
        $form = $crawler->filter('form[data-review-ask-claude]');
        self::assertCount(1, $form);
        self::assertSame('Demander à Claude pour les 2 lignes non reconnues', trim($form->filter('button')->text()));
        // Le bouton est range, replie, avec ce qui relance une lecture: une ligne dit ce qu'il y a dedans.
        self::assertCount(1, $crawler->filter('details[data-review-misread]:not([open]) form[data-review-ask-claude]'));
        self::assertStringContainsString('emander à Claude ce que sont les 2 lignes non reconnues.', $crawler->filter('details[data-review-misread] summary')->text());
        self::assertStringContainsString('partent chez Anthropic', (string) $form->attr('data-confirm-text-value'));
        self::assertStringContainsString('vos corrections non enregistrées sur cette page seront perdues', (string) $form->attr('data-confirm-text-value'));
        self::assertCount(0, $crawler->filter('[data-article-hint]'));

        $this->client->submit($form->form());
        self::assertResponseRedirects($url);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Claude propose un type de produit pour 1 des 2 lignes non reconnues', $this->flashes($crawler));

        // Une seule demande, sans recherche sur le web. Ce qui est parti: libelles, prix, enseigne, pays, types et
        // familles.
        self::assertCount(1, FakeProductAiClient::$asked);
        self::assertSame(['record_lines', 0], [FakeProductAiClient::$asked[0]['tool'], FakeProductAiClient::$asked[0]['webSearches']]);
        $instruction = FakeProductAiClient::$asked[0]['instruction'];
        // D'abord ce que les tickets ont en commun, puis ce ticket.
        self::assertStringStartsWith('Families:', $instruction);
        self::assertStringContainsString("\n\nShop chain: Kaufland. Country: DE.\n\nLines of the receipt", $instruction);
        self::assertSame([['id' => '1', 'label' => 'Bio Dinkel Vollkornbrot', 'unit_price' => 2.49], ['id' => '2', 'label' => 'COQUILLETTE 500G', 'unit_price' => 0.95]], $this->sentLines($instruction));
        self::assertStringContainsString('"Pain"', $instruction);
        self::assertStringContainsString('"Boissons"', $instruction);
        // Rien de personnel: ni le compte, ni le nom du magasin (sa ville), ni le compte bancaire, ni une date, ni les
        // lignes deja reconnues, ni les noms et marques des articles du catalogue.
        foreach (['relecture', 'example.test', 'Kehl', 'Rastatt', 'Compte', 'KLC.Tomaten', 'Harrys', 'Pain de mie', (new \DateTime())->format('Y')] as $private) {
            self::assertStringNotContainsString($private, $instruction, $private);
        }

        // Gardees chiffrees, par enseigne et libelle: le libelle et la reponse ne se lisent pas dans la table.
        $this->entityManager->clear();
        $hints = static::getContainer()->get(CourseLineHintRepository::class)->findAll();
        self::assertCount(2, $hints);
        foreach ($hints as $hint) {
            self::assertStringNotContainsStringIgnoringCase('pain', $hint->getEncryptedHint());
            self::assertStringNotContainsStringIgnoringCase('dinkel', $hint->getHintKey() . $hint->getEncryptedHint());
        }
        $stored = json_decode((string) $this->encryption->decrypt($hints[0]->getEncryptedHint()), true);
        self::assertSame($this->hintKey('  bio dinkel  VOLLKORNBROT '), $hints[0]->getHintKey());
        self::assertSame(['Pain', 'K-Bio', 'complet à l\'épeautre', 'high'], [$stored['type'], $stored['brand'], $stored['precision'], $stored['confidence']]);
        self::assertSame(['unknown', 'model', 'date'], array_keys(json_decode((string) $this->encryption->decrypt($hints[1]->getEncryptedHint()), true)));
        // La demande est comptee sur le budget, a part des recherches de produits.
        $usages = static::getContainer()->get(CourseAiUsageRepository::class)->findAll();
        self::assertCount(1, $usages);
        self::assertSame([CourseAiUsage::PURPOSE_LINES, CourseAiUsage::TRIGGER_MANUAL, 2], [$usages[0]->getPurpose(), $usages[0]->getTrigger(), $usages[0]->getProducts()]);
        self::assertGreaterThan(0.0, $usages[0]->getEstimatedCost());

        // A la relecture: la proposition est ecrite sous la ligne, avec sa raison et « Reprendre »; le type en service
        // est repris (« Pain », pas « pain »); la famille n'est dite que pour un nouveau type.
        $rows = $crawler->filter('[data-review-row]');
        $bread = $rows->eq(3);
        self::assertSame('Bio Dinkel Vollkornbrot', $bread->filter('input[name="lines[3][rawLabel]"]')->attr('value'));
        self::assertCount(1, $crawler->filter('[data-article-hint]'));
        self::assertSame('Proposé par Claude d\'après le libellé : Pain — K-Bio · complet à l\'épeautre · 500 g Reprendre', trim(preg_replace('/\s+/u', ' ', $bread->filter('[data-article-hint]')->text())));
        self::assertSame('Reprendre la proposition de Claude pour la ligne « Bio Dinkel Vollkornbrot »', $bread->filter('[data-article-hint] button')->attr('aria-label'));
        // ... et rien n'est pose dans les champs de la ligne: sans « Reprendre », elle reste sans article ni type.
        self::assertSame('', $bread->filter('input[name="lines[3][product]"]')->attr('value'));
        self::assertSame(['Bio Dinkel Vollkornbrot'], array_values(array_filter($bread->filter('input[name^="lines[3][new"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')))), 'seul le nom du nouvel article (le libelle) est pose');
        self::assertStringContainsString('aucun pour l\'instant', $bread->filter('[data-article-type]')->text());
        // Les donnees du choix d'article portent la proposition (fenetre « Nouvel article »: chaque partie a son
        // « Reprendre »).
        $data = json_decode($crawler->filter('[data-course-article-picker-target="lines"]')->text(), true);
        $proposal = array_values(array_filter($data[3]['h'], static fn (array $hint): bool => $hint['source'] === 'claude'))[0];
        self::assertSame('proposé par Claude d\'après le libellé', $proposal['reason']);
        self::assertSame(['id' => $this->fixture->types['Pain']->getPublicId(), 'name' => 'Pain'], $proposal['type']);
        self::assertSame(['K-Bio', 'complet à l\'épeautre', '500 g'], [$proposal['brand'], $proposal['precision'], $proposal['content']['text']]);
        self::assertArrayNotHasKey('family', array_filter($proposal, static fn (mixed $value): bool => $value !== null));
        // Les coquillettes: rien de Claude (non identifiees), leur proposition locale reste.
        self::assertCount(0, $rows->eq(4)->filter('[data-article-hint]'));

        // Plus rien a demander: le bouton a disparu, et une nouvelle demande n'envoie rien (libelle non identifie
        // compris).
        self::assertCount(0, $crawler->filter('form[data-review-ask-claude]'));
        self::assertSame([], static::getContainer()->get(CourseLineHinter::class)->pending($this->user(), $this->fixture->pending));
        $this->client->request('POST', '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/recognize-lines', ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertStringContainsString('Aucune ligne à demander', $this->flashes($this->client->followRedirect()));
        self::assertCount(1, FakeProductAiClient::$asked);
        // Le meme libelle sur un autre ticket de l'enseigne: deja connu, pas redemande.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $again = (new CourseReceipt())->setUser($this->user())->setStore($manager->getRepository(CourseStore::class)->find($this->fixture->stores['rastatt']->getId()))->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setPurchaseDate(new \DateTime('-1 day'))->setTotalAmount(2.59);
        $again->addLine((new CourseReceiptLine())->setUser($this->user())->setEncryptedRawLabel($this->encryption->encrypt('BIO DINKEL VOLLKORNBROT') ?? '')->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(2.59)->setLineTotal(2.59)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $manager->persist($again);
        $manager->flush();
        self::assertSame([], static::getContainer()->get(CourseLineHinter::class)->pending($this->user(), $again));

        // Confirmer sans avoir repris la proposition: le nouvel article porte le libelle, sans type, marque ni
        // precision.
        $token = (string) $crawler->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => $token, 'purchaseDate' => (new \DateTime('-2 days'))->format('Y-m-d'), 'store' => $this->fixture->stores['kehl']->getPublicId(), 'newStoreName' => '',
            'lines' => [['rawLabel' => 'Bio Dinkel Vollkornbrot', 'kind' => 'product', 'category' => $this->fixture->category('Épicerie salée')->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '2.49', 'product' => '', 'newProductName' => '', 'newType' => '', 'newTypeName' => '', 'newBrand' => '', 'newPrecision' => '', 'newCount' => '', 'newEach' => '', 'newContentUnit' => '', 'newCreate' => '']],
            'totalToPay' => '2.49', 'payments' => [['kind' => 'card', 'amount' => '2.49', 'account' => $this->fixture->account->getPublicId(), 'operation' => 'new']]]);
        self::assertResponseRedirects();
        $this->entityManager->clear();
        $created = array_values(array_filter(static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user()), fn ($product): bool => $this->encryption->decrypt($product->getEncryptedName()) === 'Bio Dinkel Vollkornbrot'));
        self::assertCount(1, $created);
        self::assertNull($created[0]->getGroup());
        self::assertNull($created[0]->getEncryptedBrand());
        self::assertNull($created[0]->getEncryptedPrecision());
        self::assertCount(1, FakeProductAiClient::$asked);
    }

    /**
     * La commande: l'essai a blanc dit combien de lignes de quels tickets partiraient et n'envoie rien; sans lui, la
     * demande part.
     *
     * Un type que le catalogue n'a pas est propose comme nouveau type, avec sa famille.
     */
    public function testTheCommandSaysWhatWouldBeSentThenAsksAndANewTypeComesWithItsFamily(): void
    {
        FakeProductAiClient::$asker = fn (string $tool, string $instruction): array => ['lines' => array_map(static fn (array $line): array => match ($line['label']) {
            'COQUILLETTE 500G' => ['id' => $line['id'], 'type' => 'Pâtes', 'brand' => null, 'precision' => 'coquillettes', 'content_quantity' => 1.5, 'content_unit' => 'kg', 'unit_count' => 3, 'family' => 'Épicerie salée', 'confidence' => 'medium'],
            // Une ligne que Claude rend avec une famille inventee et une unite inconnue: seul ce qui est lisible est
            // garde.
            default => ['id' => $line['id'], 'type' => 'Pain', 'brand' => '', 'precision' => '', 'content_quantity' => 500, 'content_unit' => 'sachet', 'unit_count' => null, 'family' => 'Famille inventée', 'confidence' => 'high'],
        }, $this->sentLines($instruction))];
        $tester = new CommandTester((new Application(static::$kernel))->find('app:courses:recognize-lines'));

        $tester->execute(['--dry-run' => true]);
        $tester->assertCommandIsSuccessful();
        $output = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Ticket ' . $this->fixture->pending->getPublicId() . ' (' . $this->fixture->pending->getPurchaseDate()?->format('d/m/Y') . ', Kaufland Kehl) : 2 ligne(s) seraient envoyées.', $output);
        self::assertStringContainsString('2 ligne(s) de 1 ticket(s) seraient envoyées. Rien n\'a été envoyé.', $output);
        self::assertSame([], FakeProductAiClient::$asked);
        self::assertCount(0, static::getContainer()->get(CourseLineHintRepository::class)->findAll());
        self::assertCount(0, static::getContainer()->get(CourseAiUsageRepository::class)->findAll());

        // Un ticket qui n'est pas a relire, un compte ou un modele inconnus: rien ne part.
        $tester->execute(['--receipt' => $this->fixture->confirmed->getPublicId()]);
        self::assertStringContainsString('Ce ticket n\'est pas à relire', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(1, $tester->execute(['--user' => 'personne']));
        self::assertSame(1, $tester->execute(['--model' => 'modele-inconnu']));
        self::assertSame([], FakeProductAiClient::$asked);

        // Le meme ticket demande au meme moment depuis la relecture: la commande le laisse, rien n'est paye deux fois.
        $lock = static::getContainer()->get(\App\Service\Course\CourseQueue::class)->receiptLock($this->fixture->pending->getPublicId());
        self::assertTrue($lock->acquire());
        $tester->execute([]);
        self::assertStringContainsString('déjà en cours', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame([], FakeProductAiClient::$asked);
        $lock->release();

        $tester->execute(['--user' => 'relecture', '--receipt' => $this->fixture->pending->getPublicId()]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 ligne(s) de 1 ticket(s) envoyées, 2 identifiée(s)', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertCount(1, FakeProductAiClient::$asked);
        // Une deuxieme fois: tout est deja connu, rien ne part.
        $tester->execute([]);
        self::assertStringContainsString('0 ligne(s) de 0 ticket(s) envoyées', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertCount(1, FakeProductAiClient::$asked);

        $crawler = $this->client->request('GET', '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-review-row]');
        self::assertSame('Proposé par Claude d\'après le libellé : Pâtes (nouveau type) — coquillettes · 3 × 500 g · famille « Épicerie salée » Reprendre', trim(preg_replace('/\s+/u', ' ', $rows->eq(4)->filter('[data-article-hint]')->text())));
        self::assertSame('Proposé par Claude d\'après le libellé : Pain Reprendre', trim(preg_replace('/\s+/u', ' ', $rows->eq(3)->filter('[data-article-hint]')->text())));
        $data = json_decode($crawler->filter('[data-course-article-picker-target="lines"]')->text(), true);
        $pasta = array_values(array_filter($data[4]['h'], static fn (array $hint): bool => $hint['source'] === 'claude'))[0];
        self::assertSame(['Pâtes', 'Épicerie salée', 3, 0.5, 'kg', '3 × 500 g'], [$pasta['typeName'], $pasta['family']['name'], $pasta['content']['count'], $pasta['content']['each'], $pasta['content']['unit'], $pasta['content']['text']]);
        self::assertSame($this->fixture->category('Épicerie salée')->getPublicId(), $pasta['family']['id']);
    }

    /**
     * Apres la lecture d'un ticket: la demande part seule quand la recherche automatique des produits est active et que
     * le budget est ouvert.
     *
     * Budget ferme, reglage eteint ou echec de Claude: rien ne bloque la lecture.
     */
    public function testAfterAReceiptIsReadTheRequestLeavesOnlyWhenAutomaticResearchIsOnAndTheBudgetIsOpen(): void
    {
        $store = (new CourseStore())->setUser($this->user())->setEncryptedName($this->encryption->encrypt('Lidl Exempleville') ?? '')->setChain('Lidl')->setCountry('FR');
        $this->entityManager->persist($store);
        $this->entityManager->flush();
        $answers = 0;
        FakeProductAiClient::$asker = function (string $tool, string $instruction) use (&$answers): array {
            ++$answers;

            return ['lines' => array_map(static fn (array $line): array => ['id' => $line['id'], 'type' => $line['label'] === 'Lait demi ecreme' ? 'Lait' : null, 'brand' => null, 'precision' => $line['label'] === 'Lait demi ecreme' ? 'demi-écrémé' : null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'family' => 'Crèmerie & Produits laitiers', 'confidence' => $line['label'] === 'Lait demi ecreme' ? 'high' : 'low'], $this->sentLines($instruction))];
        };
        $settings = function (bool $auto, int $paid): void {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            static::getContainer()->get(CourseSettingsRepository::class)->forUser($manager->getRepository(User::class)->find($this->user->getId()))->setProductResearchAuto($auto)->setAutoConfirmSure(false)->setAiPlanPaid($paid);
            $manager->flush();
        };
        $hints = static fn (): int => count(static::getContainer()->get(CourseLineHintRepository::class)->findAll());

        // Reglage eteint: rien ne part, le ticket est a relire.
        $settings(false, 15);
        $crawler = $this->upload('eteint.txt', self::LIDL);
        self::assertStringContainsString('Relecture du ticket', $crawler->filter('main')->text());
        self::assertSame([0, 0], [count(FakeProductAiClient::$asked), $hints()]);
        self::assertSame('Demander à Claude pour les 3 lignes non reconnues', trim($crawler->filter('form[data-review-ask-claude] button')->text()));

        // Budget ferme (aucun palier paye): rien ne part, la lecture se passe comme d'habitude.
        $settings(true, 0);
        $crawler = $this->upload('ferme.txt', str_replace('05.09.26', '06.09.26', self::LIDL));
        self::assertStringContainsString('Relecture du ticket', $crawler->filter('main')->text());
        self::assertCount(3, $crawler->filter('[data-review-row] input[name$="[rawLabel]"]'));
        self::assertSame([0, 0], [count(FakeProductAiClient::$asked), $hints()]);

        // Claude en echec: la lecture n'est pas perdue, rien n'est garde, la ligne pourra etre redemandee.
        $settings(true, 15);
        $working = FakeProductAiClient::$asker;
        FakeProductAiClient::$asker = static fn () => throw new CourseAiException('Claude est indisponible.');
        $crawler = $this->upload('echec.txt', str_replace('05.09.26', '07.09.26', self::LIDL));
        self::assertStringContainsString('Relecture du ticket', $crawler->filter('main')->text());
        self::assertSame([1, 0], [count(FakeProductAiClient::$asked), $hints()]);
        self::assertCount(1, $crawler->filter('form[data-review-ask-claude]'));

        // Reglage actif et budget ouvert: une seule demande pour les 3 lignes; la relecture montre la proposition.
        FakeProductAiClient::$asker = $working;
        $crawler = $this->upload('actif.txt', str_replace('05.09.26', '08.09.26', self::LIDL));
        self::assertStringContainsString('Relecture du ticket', $crawler->filter('main')->text());
        self::assertSame([2, 1, 3], [count(FakeProductAiClient::$asked), $answers, $hints()]);
        self::assertSame('record_lines', FakeProductAiClient::$asked[1]['tool']);
        self::assertStringContainsString('Shop chain: Lidl. Country: FR.', FakeProductAiClient::$asked[1]['instruction']);
        // Deux tickets de suite: le meme debut, relu dans le cache.
        self::assertNotSame('', FakeProductAiClient::$asked[1]['stable']);
        self::assertSame(FakeProductAiClient::$asked[0]['prefix'], FakeProductAiClient::$asked[1]['prefix']);
        self::assertSame(['Lait demi ecreme', 'Bananes vrac', 'Savon liquide'], array_column($this->sentLines(FakeProductAiClient::$asked[1]['instruction']), 'label'));
        self::assertStringNotContainsString('Exempleville', FakeProductAiClient::$asked[1]['instruction']);
        self::assertCount(1, $crawler->filter('[data-article-hint]'));
        self::assertStringContainsString('Lait (nouveau type) — demi-écrémé · famille « Crèmerie & Produits laitiers »', (string) preg_replace('/\s+/u', ' ', $crawler->filter('[data-article-hint]')->text()));
        self::assertCount(0, $crawler->filter('form[data-review-ask-claude]'));
        self::assertSame(CourseAiUsage::TRIGGER_AUTO, static::getContainer()->get(CourseAiUsageRepository::class)->findOneBy(['purpose' => CourseAiUsage::PURPOSE_LINES], ['id' => 'DESC'])?->getTrigger());

        // Le ticket suivant de l'enseigne porte les memes libelles: rien n'est redemande.
        $this->upload('suivant.txt', str_replace('05.09.26', '09.09.26', self::LIDL));
        self::assertSame([2, 3], [count(FakeProductAiClient::$asked), $hints()]);
    }

    /**
     * Un ticket confirme dont des lignes sont restees sans article: sur la page qui le corrige, un bouton demande ces
     * lignes a Claude.
     *
     * Les propositions sont gardees et montrees sous les lignes avec « Reprendre »; ni les lignes, ni les montants du
     * ticket, ni la Banque ne changent. La demande automatique ne le fait jamais, la commande seulement avec
     * --confirmed, et jamais pour un ticket archive ni pour le ticket d'un autre compte.
     */
    public function testOnAConfirmedReceiptAButtonAsksForItsLinesWithoutArticleAndNothingElseChanges(): void
    {
        $confirmed = $this->confirmedReceipt('-5 days', [['KLC.Tomaten passiert', $this->fixture->articles['known'], 0.69], ['Frische Vollmilch 3,5%', null, 1.19], ['Butterkeks 200g', null, 0.99]]);
        $archived = $this->confirmedReceipt('-6 days', [['Haferflocken zart', null, 0.79]]);
        $third = $this->confirmedReceipt('-7 days', [['Apfelschorle 1L', null, 0.89]]);
        $this->entityManager->flush();
        $url = '/courses/receipts/' . $confirmed->getPublicId() . '/edit';
        $hinter = static::getContainer()->get(CourseLineHinter::class);
        $state = function () use ($confirmed): array {
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $manager->clear();
            $receipt = $manager->getRepository(CourseReceipt::class)->find($confirmed->getId());

            return [
                $receipt->getStatus(), $receipt->getTotalAmount(), $receipt->getBankedAmount(), count($receipt->getPayments()),
                array_map(static fn (CourseReceiptLine $line): array => [$line->getProduct()?->getPublicId(), $line->getLineTotal(), $line->getCategory()?->getPublicId()], $receipt->getLines()->toArray()),
                count($manager->getRepository(\App\Entity\BankTransaction::class)->findAll()), count(static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user())),
            ];
        };
        $before = $state();
        $reloaded = static fn (CourseReceipt $receipt): CourseReceipt => static::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseReceipt::class)->find($receipt->getId());

        // Claude n'est pas configure: aucun bouton sur la page qui corrige le ticket.
        self::assertCount(0, $this->client->request('GET', $url)->filter('form[data-review-ask-claude]'));
        $known = ['milch'];
        FakeProductAiClient::$asker = function (string $tool, string $instruction) use (&$known): array {
            return ['lines' => array_map(static fn (array $line): array => array_filter($known, static fn (string $word): bool => str_contains(mb_strtolower($line['label']), $word)) !== []
                ? ['id' => $line['id'], 'type' => str_contains($line['label'], 'milch') ? 'Lait' : 'Biscuits', 'brand' => null, 'precision' => str_contains($line['label'], 'milch') ? 'entier' : 'petit-beurre', 'content_quantity' => 1, 'content_unit' => 'l', 'unit_count' => 1, 'family' => 'Crèmerie & Produits laitiers', 'confidence' => 'high']
                : ['id' => $line['id'], 'type' => null, 'brand' => null, 'precision' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'family' => null, 'confidence' => 'low'], $this->sentLines($instruction))];
        };

        // La demande automatique (apres une lecture) ne concerne jamais un ticket confirme, meme reglage actif et
        // budget ouvert.
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user())->setProductResearchAuto(true);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $hinter->automatic($this->user(), $reloaded($confirmed));
        self::assertSame([], $hinter->pending($this->user(), $reloaded($confirmed)));
        self::assertSame(0, $hinter->ask($this->user(), $reloaded($confirmed))['lines']);
        self::assertCount(2, $hinter->pending($this->user(), $reloaded($confirmed), true));
        self::assertSame([], FakeProductAiClient::$asked);

        // Le bouton dit le nombre de lignes sans article, avec la meme confirmation qu'a la relecture.
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-review-ask-claude]');
        self::assertCount(1, $form);
        self::assertSame('Demander à Claude pour les 2 lignes sans article', trim($form->filter('button')->text()));
        self::assertStringContainsString('partent chez Anthropic', (string) $form->attr('data-confirm-text-value'));
        self::assertStringContainsString('rien n\'est appliqué sans « Reprendre »', (string) $form->attr('data-confirm-text-value'));
        self::assertStringContainsString('vos corrections non enregistrées sur cette page seront perdues', (string) $form->attr('data-confirm-text-value'));
        self::assertCount(0, $crawler->filter('[data-article-hint]'));
        self::assertSame([], FakeProductAiClient::$asked);

        // Un jeton faux: refuse, rien ne part.
        $this->client->request('POST', '/courses/receipts/' . $confirmed->getPublicId() . '/recognize-lines', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], FakeProductAiClient::$asked);

        $this->client->submit($form->form());
        self::assertResponseRedirects($url);
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Claude propose un type de produit pour 1 des 2 lignes sans article', $this->flashes($crawler));
        // Une seule demande, pour les deux lignes sans article seulement (pas celle qui a son article).
        self::assertCount(1, FakeProductAiClient::$asked);
        self::assertSame(['Frische Vollmilch 3,5%', 'Butterkeks 200g'], array_column($this->sentLines(FakeProductAiClient::$asked[0]['instruction']), 'label'));
        self::assertStringContainsString('Shop chain: Kaufland. Country: DE.', FakeProductAiClient::$asked[0]['instruction']);
        $usage = static::getContainer()->get(CourseAiUsageRepository::class)->findAll();
        self::assertCount(1, $usage);
        self::assertSame([CourseAiUsage::PURPOSE_LINES, CourseAiUsage::TRIGGER_MANUAL, 2, $confirmed->getPublicId()], [$usage[0]->getPurpose(), $usage[0]->getTrigger(), $usage[0]->getProducts(), $usage[0]->getReceipt()?->getPublicId()]);
        self::assertCount(2, static::getContainer()->get(CourseLineHintRepository::class)->findAll());

        // La proposition est ecrite sous la ligne, avec « Reprendre », comme a la relecture; rien n'est pose dans la
        // ligne.
        $rows = $crawler->filter('[data-review-row]');
        self::assertCount(1, $crawler->filter('[data-article-hint]'));
        self::assertSame('Proposé par Claude d\'après le libellé : Lait (nouveau type) — entier · 1 l · famille « Crèmerie & Produits laitiers » Reprendre', trim(preg_replace('/\s+/u', ' ', $rows->eq(1)->filter('[data-article-hint]')->text())));
        self::assertSame('Reprendre la proposition de Claude pour la ligne « Frische Vollmilch 3,5% »', $rows->eq(1)->filter('[data-article-hint] button')->attr('aria-label'));
        self::assertSame('', $rows->eq(1)->filter('input[name="lines[1][product]"]')->attr('value'));
        self::assertSame(['Frische Vollmilch 3,5%'], array_values(array_filter($rows->eq(1)->filter('input[name^="lines[1][new"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')))));
        $data = json_decode($crawler->filter('[data-course-article-picker-target="lines"]')->text(), true);
        self::assertSame(['Lait', 'entier', '1 l'], [$data[1]['h'][0]['typeName'], $data[1]['h'][0]['precision'], $data[1]['h'][0]['content']['text']]);
        // Plus rien a demander: le bouton a disparu. La ligne que Claude n'a pas reconnue le dit, et peut etre
        // redemandee.
        self::assertCount(0, $crawler->filter('form[data-review-ask-claude]'));
        self::assertSame('Claude n\'avait pas reconnu ce libellé le ' . (new \DateTime())->format('d/m/Y') . '. Redemander à Claude', trim(preg_replace('/\s+/u', ' ', $rows->eq(2)->filter('[data-article-unknown]')->text())));
        $known[] = 'keks';
        $this->client->request('POST', '/courses/receipts/' . $confirmed->getPublicId() . '/recognize-line', ['_token' => $crawler->filter('#review-reask-claude input[name="_token"]')->attr('value'), 'label' => 'Butterkeks 200g']);
        self::assertResponseRedirects($url);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Claude propose maintenant un type de produit pour « Butterkeks 200g »', $this->flashes($crawler));
        self::assertStringContainsString('Biscuits (nouveau type) — petit-beurre', $crawler->filter('[data-review-row]')->eq(2)->filter('[data-article-hint]')->text());
        self::assertCount(0, $crawler->filter('[data-article-unknown]'));
        self::assertCount(2, FakeProductAiClient::$asked);

        // Ni les lignes, ni les montants du ticket, ni la Banque, ni le catalogue n'ont change.
        self::assertSame($before, $state());

        // La commande: sans --confirmed, les tickets confirmes ne sont ni listes ni demandes; avec, ils le sont.
        $tester = new CommandTester((new Application(static::$kernel))->find('app:courses:recognize-lines'));
        $tester->execute(['--dry-run' => true]);
        $output = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringNotContainsString($third->getPublicId(), $output);
        self::assertStringContainsString('2 ligne(s) de 1 ticket(s) seraient envoyées', $output);
        $tester->execute(['--receipt' => $third->getPublicId()]);
        self::assertStringContainsString('pour un ticket confirmé : --confirmed', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $tester->execute(['--dry-run' => true, '--confirmed' => true]);
        $output = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Ticket confirmé ' . $third->getPublicId() . ' (' . $third->getPurchaseDate()?->format('d/m/Y') . ', Kaufland Kehl) : 1 ligne(s) seraient envoyées.', $output);
        self::assertStringContainsString('Ticket confirmé ' . $archived->getPublicId(), $output);
        self::assertStringNotContainsString($confirmed->getPublicId(), $output);
        self::assertStringContainsString('4 ligne(s) de 3 ticket(s) seraient envoyées. Rien n\'a été envoyé.', $output);
        self::assertCount(2, FakeProductAiClient::$asked);

        // Un ticket archive: ni par la page (jeton valable pris avant l'archivage), ni par la commande.
        $token = (string) $this->client->request('GET', '/courses/receipts/' . $archived->getPublicId() . '/edit')->filter('form[data-review-ask-claude] input[name="_token"]')->attr('value');
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->getRepository(CourseReceipt::class)->find($archived->getId())->archive();
        $manager->flush();
        $this->client->request('POST', '/courses/receipts/' . $archived->getPublicId() . '/recognize-lines', ['_token' => $token]);
        self::assertResponseRedirects('/courses/receipts');
        self::assertStringContainsString('Ce ticket est archivé : rien n\'a été demandé à Claude.', $this->flashes($this->client->followRedirect()));
        self::assertSame([], $hinter->pending($this->user(), $reloaded($archived), true));
        $tester->execute(['--confirmed' => true, '--receipt' => $archived->getPublicId()]);
        self::assertStringContainsString('0 ligne(s) de 0 ticket(s) envoyées', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $tester->execute(['--confirmed' => true, '--dry-run' => true]);
        self::assertStringNotContainsString($archived->getPublicId(), $tester->getDisplay());
        self::assertCount(2, FakeProductAiClient::$asked);

        // Le ticket d'un autre compte: introuvable, rien ne part (bouton, « Redemander », page de correction).
        $token = (string) $this->client->request('GET', '/courses/receipts/' . $third->getPublicId() . '/edit')->filter('form[data-review-ask-claude] input[name="_token"]')->attr('value');
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $stranger = (new User())->setUsername('voisin')->setPassword('test-password')->setEmail('voisin@example.test')->setEmailVerified(true);
        $manager->persist($stranger);
        $manager->flush();
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($stranger)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $manager->flush();
        $this->client->loginUser($stranger);
        foreach (['recognize-lines' => ['_token' => $token], 'recognize-line' => ['_token' => $token, 'label' => 'Apfelschorle 1L']] as $route => $body) {
            $this->client->request('POST', '/courses/receipts/' . $third->getPublicId() . '/' . $route, $body);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('GET', '/courses/receipts/' . $third->getPublicId() . '/edit');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(2, FakeProductAiClient::$asked);

        // Avec --confirmed, la commande demande le ticket confirme restant.
        $tester->execute(['--confirmed' => true, '--receipt' => $third->getPublicId()]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 ligne(s) de 1 ticket(s) envoyées', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertCount(3, FakeProductAiClient::$asked);
        self::assertSame(['Apfelschorle 1L'], array_column($this->sentLines(FakeProductAiClient::$asked[2]['instruction']), 'label'));
    }

    /**
     * Un libelle que Claude n'a pas su identifier: la ligne le dit, avec le jour, et « Redemander à Claude » renvoie ce
     * seul libelle.
     *
     * La nouvelle reponse remplace l'ancienne; rien n'est applique sans « Reprendre ». Ni la demande automatique, ni le
     * bouton du ticket, ni la commande ne redemandent un libelle inconnu.
     */
    public function testALabelClaudeDidNotRecogniseIsAskedAgainOnlyByItsOwnButtonOneLabelAtATime(): void
    {
        $url = '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review';
        $base = '/courses/receipts/' . $this->fixture->pending->getPublicId();
        $known = [];
        FakeProductAiClient::$asker = function (string $tool, string $instruction) use (&$known): array {
            return ['lines' => array_map(static fn (array $line): array => in_array($line['label'], $known, true)
                ? ['id' => $line['id'], 'type' => 'pain', 'brand' => 'K-Bio', 'precision' => 'complet', 'content_quantity' => 500, 'content_unit' => 'g', 'unit_count' => 1, 'family' => null, 'confidence' => 'medium']
                : ['id' => $line['id'], 'type' => null, 'brand' => null, 'precision' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'family' => null, 'confidence' => 'low'], $this->sentLines($instruction))];
        };
        $hinter = static::getContainer()->get(CourseLineHinter::class);
        $pending = fn (): CourseReceipt => static::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseReceipt::class)->find($this->fixture->pending->getId());

        // Premiere demande: Claude ne reconnait aucune des deux lignes.
        $crawler = $this->client->request('GET', $url);
        self::assertCount(0, $crawler->filter('[data-article-unknown], #review-reask-claude'));
        $this->client->submit($crawler->filter('form[data-review-ask-claude]')->form());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Claude n\'a su identifier aucune des 2 lignes non reconnues', $this->flashes($crawler));
        self::assertCount(1, FakeProductAiClient::$asked);

        // Chaque ligne le dit, avec le jour de la reponse, et porte son bouton; le jour est celui de la reponse gardee.
        $today = (new \DateTime())->format('d/m/Y');
        $rows = $crawler->filter('[data-review-row]');
        self::assertCount(2, $crawler->filter('[data-article-unknown]'));
        self::assertSame('Claude n\'avait pas reconnu ce libellé le ' . $today . '. Redemander à Claude', trim(preg_replace('/\s+/u', ' ', $rows->eq(3)->filter('[data-article-unknown]')->text())));
        self::assertSame(['Bio Dinkel Vollkornbrot', 'Redemander à Claude le libellé « Bio Dinkel Vollkornbrot »'], [$rows->eq(3)->filter('[data-article-unknown] button')->attr('data-label'), $rows->eq(3)->filter('[data-article-unknown] button')->attr('aria-label')]);
        $reask = $crawler->filter('form#review-reask-claude');
        self::assertCount(1, $reask);
        self::assertStringContainsString('partent chez Anthropic', (string) $reask->attr('data-confirm-text-value'));
        self::assertStringContainsString('vos corrections non enregistrées sur cette page seront perdues', (string) $reask->attr('data-confirm-text-value'));
        $token = (string) $reask->filter('input[name="_token"]')->attr('value');
        self::assertCount(0, $crawler->filter('form[data-review-ask-claude]'));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $bread = static::getContainer()->get(CourseLineHintRepository::class)->findOneBy(['hintKey' => $this->hintKey('Bio Dinkel Vollkornbrot')]);
        $bread->setEncryptedHint((string) $this->encryption->encrypt((string) json_encode(['unknown' => true, 'model' => 'claude-test', 'date' => '2026-11-02'])));
        $manager->flush();
        self::assertStringContainsString('Claude n\'avait pas reconnu ce libellé le 02/11/2026.', $this->client->request('GET', $url)->filter('[data-review-row]')->eq(3)->filter('[data-article-unknown]')->text());

        // Rien ne redemande un libelle inconnu d'office: ni la demande automatique, ni le bouton du ticket, ni la
        // commande.
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user())->setProductResearchAuto(true);
        $manager->flush();
        $known = ['Bio Dinkel Vollkornbrot', 'COQUILLETTE 500G'];
        $hinter->automatic($this->user(), $pending());
        self::assertSame([], $hinter->pending($this->user(), $pending()));
        self::assertSame(0, $hinter->ask($this->user(), $pending())['lines']);
        $tester = new CommandTester((new Application(static::$kernel))->find('app:courses:recognize-lines'));
        $tester->execute(['--confirmed' => true]);
        self::assertStringContainsString('0 ligne(s) de 0 ticket(s) envoyées', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertCount(1, FakeProductAiClient::$asked);

        // Refus: jeton faux, libelle qui n'est sur aucune ligne sans article du ticket, budget ferme.
        $this->client->request('POST', $base . '/recognize-line', ['_token' => 'faux', 'label' => 'Bio Dinkel Vollkornbrot']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $base . '/recognize-line', ['_token' => $token, 'label' => 'KLC.Tomaten passiert']);
        self::assertResponseRedirects($url);
        self::assertStringContainsString('Ce libellé n\'est pas à redemander', $this->flashes($this->client->followRedirect()));
        $settings = function (int $paid): void {
            static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user())->setAiPlanPaid($paid);
            static::getContainer()->get(EntityManagerInterface::class)->flush();
        };
        $settings(0);
        $this->client->request('POST', $base . '/recognize-line', ['_token' => $token, 'label' => 'Bio Dinkel Vollkornbrot']);
        self::assertResponseRedirects($url);
        self::assertCount(1, $this->client->followRedirect()->filter('[data-review-row]')->eq(3)->filter('[data-article-unknown]'));
        self::assertCount(1, FakeProductAiClient::$asked);
        $settings(15);

        // « Redemander à Claude » pour le pain: ce seul libelle part; la reponse remplace l'indice « inconnu ».
        $this->client->request('POST', $base . '/recognize-line', ['_token' => $token, 'label' => 'Bio Dinkel Vollkornbrot']);
        self::assertResponseRedirects($url);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Claude propose maintenant un type de produit pour « Bio Dinkel Vollkornbrot ». Sa proposition est écrite sous la ligne : rien n\'est appliqué sans « Reprendre ».', $this->flashes($crawler));
        self::assertCount(2, FakeProductAiClient::$asked);
        self::assertSame(['record_lines', [['id' => '1', 'label' => 'Bio Dinkel Vollkornbrot', 'unit_price' => 2.49]]], [FakeProductAiClient::$asked[1]['tool'], $this->sentLines(FakeProductAiClient::$asked[1]['instruction'])]);
        $usages = static::getContainer()->get(CourseAiUsageRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $usages);
        self::assertSame([CourseAiUsage::PURPOSE_LINES, CourseAiUsage::TRIGGER_MANUAL, 1], [$usages[1]->getPurpose(), $usages[1]->getTrigger(), $usages[1]->getProducts()]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $hints = static::getContainer()->get(CourseLineHintRepository::class)->findAll();
        self::assertCount(2, $hints);
        $stored = json_decode((string) $this->encryption->decrypt(static::getContainer()->get(CourseLineHintRepository::class)->findOneBy(['hintKey' => $this->hintKey('Bio Dinkel Vollkornbrot')])->getEncryptedHint()), true);
        self::assertSame(['Pain', 'K-Bio', (new \DateTime())->format('Y-m-d')], [$stored['type'], $stored['brand'], $stored['date']]);
        self::assertArrayNotHasKey('unknown', $stored);
        // La ligne porte maintenant la proposition, avec « Reprendre »; rien n'est pose dans ses champs.
        $rows = $crawler->filter('[data-review-row]');
        self::assertCount(0, $rows->eq(3)->filter('[data-article-unknown]'));
        self::assertSame('Proposé par Claude d\'après le libellé : Pain — K-Bio · complet · 500 g Reprendre', trim(preg_replace('/\s+/u', ' ', $rows->eq(3)->filter('[data-article-hint]')->text())));
        self::assertSame('', $rows->eq(3)->filter('input[name="lines[3][product]"]')->attr('value'));
        self::assertSame(['Bio Dinkel Vollkornbrot'], array_values(array_filter($rows->eq(3)->filter('input[name^="lines[3][new"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')))));
        // L'autre ligne reste a redemander; un libelle auquel Claude a repondu ne se redemande pas.
        self::assertCount(1, $crawler->filter('[data-article-unknown]'));
        $this->client->request('POST', $base . '/recognize-line', ['_token' => $token, 'label' => 'Bio Dinkel Vollkornbrot']);
        self::assertStringContainsString('Ce libellé n\'est pas à redemander', $this->flashes($this->client->followRedirect()));
        self::assertCount(2, FakeProductAiClient::$asked);

        // Redemande, et Claude ne reconnait toujours pas: dit en clair, l'indice reste « inconnu », la ligne garde son
        // bouton.
        $known = [];
        $this->client->request('POST', $base . '/recognize-line', ['_token' => $token, 'label' => 'COQUILLETTE 500G']);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Claude n\'a de nouveau pas reconnu « COQUILLETTE 500G ».', $this->flashes($crawler));
        self::assertCount(3, FakeProductAiClient::$asked);
        self::assertStringContainsString('Claude n\'avait pas reconnu ce libellé le ' . $today . '.', $crawler->filter('[data-review-row]')->eq(4)->filter('[data-article-unknown]')->text());
        self::assertCount(2, static::getContainer()->get(CourseLineHintRepository::class)->findAll());
    }

    /**
     * Un ticket confirme du magasin de la relecture; une ligne sans article n'en recoit pas.
     *
     * @param list<array{0: string, 1: ?CourseProduct, 2: float}> $lines libelle, article, prix
     */
    private function confirmedReceipt(string $when, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->fixture->stores['kehl'])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($when))->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $product, $price]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product?->getCategory() ?? $this->fixture->category('Épicerie salée'))
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);

        return $receipt;
    }

    private function user(): User
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->find($this->user->getId());
    }

    /** @return list<array<string, mixed>> les lignes du ticket telles qu'elles sont parties */
    private function sentLines(string $instruction): array
    {
        self::assertSame(1, preg_match('/Lines of the receipt to identify:\n(.+)$/s', $instruction, $found));

        return json_decode($found[1], true, 16, JSON_THROW_ON_ERROR);
    }

    private function upload(string $name, string $content): Crawler
    {
        file_put_contents($this->directory . '/' . $name, implode("\n", array_map('trim', explode("\n", $content))) . "\n");
        $crawler = $this->client->request('GET', '/courses/upload');
        $form = $crawler->filter('main form')->form();
        $field = $form->get('course_receipt_upload[file]');
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\FileFormField::class, $field);
        $field->upload($this->directory . '/' . $name);
        $this->client->submit($form);
        self::assertResponseRedirects();

        return $this->client->followRedirect();
    }

    private function flashes(Crawler $crawler): string
    {
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }

    /** Empreinte gardee pour ce libelle chez Kaufland. */
    private function hintKey(string $label): string
    {
        $user = static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy([]);

        return static::getContainer()->get(CourseTextKey::class)->ofHint((int) $user->getId(), 'kaufland', CourseLineHint::hash($label));
    }
}
