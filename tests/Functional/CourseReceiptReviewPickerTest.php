<?php

namespace App\Tests\Functional;

use App\Entity\CourseProduct;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductMatcher;
use App\Service\Course\CourseProductOrganizer;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Relecture d'un ticket: le choix de l'article (une fenetre de recherche au lieu d'une liste), ce que chaque ligne dit
 * de son rattachement, les rapprochements sans IA (meme enseigne, libelles proches), bouteille ou pack, la creation
 * d'un article depuis le choix, la correction sur un ticket confirme, et les doublons du catalogue proposes par leurs
 * libelles.
 *
 * Catalogue et tickets inventes (App\Tests\Support\ReceiptReviewFixture).
 */
final class CourseReceiptReviewPickerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;
    private ReceiptReviewFixture $fixture;
    private User $user;

    protected function setUp(): void
    {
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
        // Un petit catalogue et un ticket de 8 lignes: les 5 cas a examiner, puis 3 libelles deja connus du magasin.
        $this->fixture->fill(40, 8);
        $this->fixture->matchLikeImport(static::getContainer()->get(CourseProductMatcher::class));
        $this->client->loginUser($this->user);
    }

    public function testTheReviewScreenSaysWhatEachLineIsAttachedToAndWhy(): void
    {
        $crawler = $this->client->request('GET', '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review');
        self::assertResponseIsSuccessful();

        // Aucune liste deroulante d'articles: un champ cache par ligne, et une seule fenetre de choix pour toute la
        // page.
        self::assertCount(0, $crawler->filter('select[name$="[product]"]'));
        self::assertCount(8, $crawler->filter('[data-review-row] input[type="hidden"][name$="[product]"][data-article-input]'));
        self::assertCount(1, $crawler->filter('[data-course-article-picker-target="dialog"][role="dialog"]'));
        self::assertCount(1, $crawler->filter('[data-controller~="course-article-picker"]'));
        self::assertCount(1, $crawler->filter('#article-picker-search[role="combobox"]'));
        $rows = $crawler->filter('[data-review-row]');
        $row = static fn (int $index): Crawler => $rows->eq($index)->filter('[data-article-field]');
        $chosen = static fn (int $index): string => (string) $row($index)->filter('[data-article-input]')->attr('value');

        // 1. Libelle deja associe dans ce magasin: reconnu a coup sur, dit en clair (type, article, suivi de prix).
        self::assertSame($this->fixture->articles['known']->getPublicId(), $chosen(0));
        self::assertSame('Purée de tomates', $row(0)->filter('[data-article-type]')->text());
        self::assertSame('K-Classic · 500 g', $row(0)->filter('[data-article-name]')->text());
        self::assertStringContainsString('Suivi du prix de : K-Classic · 500 g — 1,38 € / kg', $row(0)->filter('[data-article-tracking]')->text());
        self::assertStringContainsString('Reconnu : même libellé déjà associé à cet article dans ce magasin.', $row(0)->filter('[data-article-trust]')->text());
        self::assertCount(0, $row(0)->filter('[data-review-approximate]'));

        // 2. Meme libelle vu dans un autre magasin de la meme enseigne: preselectionne, « à vérifier », avec la raison.
        self::assertSame($this->fixture->articles['almond']->getPublicId(), $chosen(1));
        self::assertSame('Amandes en poudre', $row(1)->filter('[data-article-type]')->text());
        self::assertStringContainsString('À vérifier : même libellé déjà vu chez Kaufland Rastatt.', $row(1)->filter('[data-review-approximate]')->text());
        self::assertStringContainsString('8,95 € / kg', $row(1)->filter('[data-article-tracking]')->text());

        // 3. Le prix d'un pack sous le libelle de la bouteille: c'est dit, avec de quoi changer d'un clic. Rien n'est
        //    change d'office.
        self::assertSame($this->fixture->articles['bottle']->getPublicId(), $chosen(2));
        self::assertSame('Eau gazeuse', $row(2)->filter('[data-article-type]')->text());
        self::assertSame('Saint-Yorre · bouteille · 1,15 l', $row(2)->filter('[data-article-name]')->text());
        self::assertStringContainsString('— 2,82 € / l', $row(2)->filter('[data-article-tracking]')->text());
        self::assertSame('3,24 € : ce prix correspond plutôt à « Saint-Yorre · pack · 6 × 1,15 l » (dernier prix 3,19 €) qu\'à « Saint-Yorre · bouteille · 1,15 l » (0,54 €).', $row(2)->filter('[data-article-pack-text]')->text());
        self::assertSame($this->fixture->articles['pack']->getPublicId(), $row(2)->filter('[data-article-pack-button]')->attr('data-id'));
        self::assertStringContainsString('Choisir « Saint-Yorre · pack · 6 × 1,15 l »', $row(2)->filter('[data-article-pack-button]')->text());
        self::assertCount(1, $crawler->filter('[data-review-row] [data-article-pack]'), 'Aucune autre ligne ne porte cette mention.');
        // Le modele de la mention, pose par le script quand un prix ou un article change, n'est ecrit qu'une fois.
        self::assertCount(1, $crawler->filter('template[data-course-article-picker-target="packTemplate"]'));

        // 4. Libelle inconnu: rien n'est preselectionne, un nouvel article portera le libelle (champ cache, qui le
        //    suit).
        self::assertSame('', $chosen(3));
        self::assertSame('Bio Dinkel Vollkornbrot', $row(3)->filter('[data-article-new="name"]')->attr('value'));
        self::assertSame('1', $row(3)->attr('data-follow-label'));
        self::assertStringContainsString('Nouvel article, nommé d\'après le libellé du ticket', $row(3)->filter('[data-article-name]')->text());
        self::assertCount(0, $row(3)->filter('[data-article-trust]'));

        // 5. Libelle proche d'un libelle vu dans une autre enseigne: propose a cote, jamais preselectionne.
        self::assertSame('', $chosen(4));
        $proposed = $row(4)->filter('[data-article-suggestions] li');
        self::assertCount(1, $proposed);
        self::assertStringContainsString('Proposé : Coquillettes — Combino · 500 g', $proposed->text());
        self::assertSame($this->fixture->articles['pasta']->getPublicId(), $proposed->filter('button')->attr('data-id'));

        // Les candidats des lignes a verifier sont ecrits une seule fois dans la page; ceux des lignes reconnues a coup
        // sur ne sont demandes qu'a l'ouverture de leur choix.
        $data = json_decode($crawler->filter('script[data-course-article-picker-target="lines"]')->text(null, false), true);
        self::assertSame([1, 4], array_keys($data));
        self::assertSame(['id' => $this->fixture->articles['almond']->getPublicId(), 'type' => 'Amandes en poudre', 'name' => 'K-Classic · 200 g', 'reason' => 'même libellé déjà vu chez Kaufland Rastatt', 'trust' => 'check'], $data[1]['c'][0]);
        self::assertSame('suggest', $data[4]['c'][0]['trust']);
        self::assertSame(['count' => null, 'each' => 500, 'unit' => 'g', 'text' => '500 g'], $data[4]['h'][0]['content']);
        self::assertSame('1', $row(1)->attr('data-article-key'));
        self::assertNull($row(0)->attr('data-article-key'));
        // Le modele d'une ligne ajoutee a la main porte les memes champs caches, vides.
        self::assertStringContainsString('data-article-input', $crawler->filter('template[data-course-receipt-review-target="template"]')->html());
    }

    public function testRecognisedLinesAreFoldedToOneRowInReceiptOrderAndTheLinesToHandleStayOpen(): void
    {
        $url = '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-course-receipt-review-target="rows"] > [data-review-row]');
        // L'ordre du ticket est garde; une ligne reconnue est repliee, une ligne a traiter reste ouverte.
        $labels = $rows->each(static fn (Crawler $row): string => (string) $row->filter('input[name$="[rawLabel]"]')->attr('value'));
        self::assertSame(['KLC.Tomaten passiert', 'KLC.Mandeln gemahl', 'ST YORRE EAU GAZEU..', 'Bio Dinkel Vollkornbrot', 'COQUILLETTE 500G'], array_slice($labels, 0, 5));
        $state = static fn (Crawler $page): array => $page->filter('[data-course-receipt-review-target="rows"] > [data-review-row]')->each(static fn (Crawler $row): string => ($row->attr('data-review-folded') !== null ? 'repliee' : 'ouverte') . ($row->attr('data-review-todo') !== null ? ', a traiter' : ''));
        self::assertSame(['repliee', 'ouverte, a traiter', 'ouverte, a traiter', 'ouverte, a traiter', 'ouverte, a traiter', 'repliee', 'repliee', 'repliee'], $state($crawler));
        self::assertSame(['0', '1', '1', '1', '1', '0', '0', '0'], $rows->each(static fn (Crawler $row): string => (string) $row->filter('input[data-review-open]')->attr('value')));
        // La rangee d'une ligne repliee: libelle → article, quantite, paye, « Modifier ». Tous ses champs restent dans
        // le formulaire.
        $summary = $rows->eq(0)->filter('[data-review-summary]');
        self::assertSame('KLC.Tomaten passiert', $summary->filter('[data-review-summary-label]')->text());
        self::assertSame('Purée de tomates — K-Classic · 500 g', $summary->filter('[data-review-summary-article]')->text());
        self::assertSame('Quantité : 1', $summary->filter('[data-review-summary-quantity]')->text());
        self::assertSame('Payé : 0,69 €', $summary->filter('[data-review-summary-paid]')->text());
        self::assertSame('Modifier la ligne « KLC.Tomaten passiert »', $summary->filter('button')->text());
        self::assertCount(1, $rows->eq(0)->filter('select[name$="[category]"]'));
        self::assertSame('', $rows->eq(0)->filter('[data-review-todo-reasons]')->text());
        // Seules les lignes a traiter sont suivies: l'ecran relit leurs raisons a chaque correction.
        self::assertSame([false, true, true, true, true, false, false, false], $rows->each(static fn (Crawler $row): bool => $row->attr('data-review-watch') !== null));
        self::assertSame(['label', 'article', 'trust', 'pack', 'barcode', 'reading', 'price', 'family', 'amount', 'field'], array_keys(json_decode((string) $crawler->filter('form[data-controller~="course-receipt-review"]')->attr('data-course-receipt-review-reasons-value'), true)));
        // Chaque ligne a traiter dit pourquoi.
        self::assertSame('À traiter : article à vérifier', $rows->eq(1)->filter('[data-review-todo-note]')->text());
        self::assertSame('À traiter : le prix correspond plutôt à un autre article · prix inhabituel', $rows->eq(2)->filter('[data-review-todo-note]')->text());
        self::assertSame('À traiter : pas d\'article du catalogue', $rows->eq(3)->filter('[data-review-todo-note]')->text());
        self::assertSame('Ligne vérifiée : replier', $rows->eq(3)->filter('[data-review-fold-text]')->text());
        // Le compte, au-dessus des lignes et dans la barre du total: il mene a la ligne a traiter suivante.
        self::assertSame('8 lignes, dans l\'ordre du ticket : 4 à traiter, 4 repliées.', $crawler->filter('[data-course-receipt-review-target="intro"]')->text());
        self::assertSame('Tout déplier', $crawler->filter('[data-course-receipt-review-target="all"]')->text());
        $counter = $crawler->filter('[data-review-totals] button[data-course-receipt-review-target="todo"]');
        self::assertSame('4 lignes à traiter : aller à la suivante', $counter->text());
        self::assertStringNotContainsString('hidden', (string) $counter->attr('class'));
        // Le modele d'une ligne ajoutee a la main est ouvert et n'est pas compte.
        $template = $crawler->filter('template[data-course-receipt-review-target="template"]')->html();
        self::assertStringNotContainsString('data-review-folded', $template);
        self::assertStringNotContainsString('data-review-watch', $template);
        self::assertStringNotContainsString('data-review-todo ', $template);
        self::assertStringContainsString('Replier la ligne', $template);

        // Envoi refuse (le total ne correspond pas): chaque ligne revient comme elle etait. Une ligne ouverte par
        // « Modifier » reste ouverte sans etre a traiter; une ligne verifiee puis repliee reste repliee, meme sans
        // article du catalogue; une ligne a qui il manque une saisie s'ouvre.
        $token = (string) $crawler->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
        $grocery = $this->fixture->category('Épicerie salée')->getPublicId();
        $line = static fn (string $label, string $open, array $more = []): array => $more + ['rawLabel' => $label, 'kind' => 'product', 'category' => $grocery, 'quantity' => '2', 'unit' => 'kg', 'unitPrice' => '', 'lineTotal' => '3.00', 'discount' => '0.50', 'product' => '', 'newProductName' => $label, 'open' => $open];
        $crawler = $this->client->request('POST', $url, ['_token' => $token, 'purchaseDate' => (new \DateTime('-2 days'))->format('Y-m-d'), 'store' => $this->fixture->stores['kehl']->getPublicId(), 'newStoreName' => '', 'totalToPay' => '99', 'payments' => [['kind' => 'card', 'amount' => '99', 'account' => $this->fixture->account->getPublicId(), 'operation' => 'new']], 'lines' => [
            $line('KLC.Tomaten passiert', '1', ['product' => $this->fixture->articles['known']->getPublicId(), 'newProductName' => '']),
            $line('Brot neu', '0'),
            $line('Brot ohne Familie', '0', ['category' => '']),
            $line('Brot offen', '1'),
            ['rawLabel' => 'Pfand', 'kind' => 'deposit', 'category' => $grocery, 'quantity' => '1', 'unit' => 'piece', 'lineTotal' => '0.25', 'open' => '0'],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['ouverte', 'repliee', 'ouverte, a traiter', 'ouverte, a traiter', 'repliee'], $state($crawler));
        $rows = $crawler->filter('[data-course-receipt-review-target="rows"] > [data-review-row]');
        self::assertSame('Nouvel article', $rows->eq(1)->filter('[data-review-summary-article]')->text());
        self::assertSame('Quantité : 2 kg', $rows->eq(1)->filter('[data-review-summary-quantity]')->text());
        self::assertSame('Payé : 2,50 €', $rows->eq(1)->filter('[data-review-summary-paid]')->text());
        self::assertSame('À traiter : pas d\'article du catalogue · famille à choisir', $rows->eq(2)->filter('[data-review-todo-note]')->text());
        self::assertSame('Consigne', $rows->eq(4)->filter('[data-review-summary-article]')->text());
        self::assertSame('Payé : 0,25 €', $rows->eq(4)->filter('[data-review-summary-paid]')->text());
        self::assertSame('5 lignes, dans l\'ordre du ticket : 2 à traiter, 2 repliées.', $crawler->filter('[data-course-receipt-review-target="intro"]')->text());
    }

    public function testTheCatalogueAndTheLineAnswersAreReadByThePageOnly(): void
    {
        $receipt = '/courses/receipts/' . $this->fixture->pending->getPublicId();
        // Ouverts dans la barre d'adresse, ces appels ne montrent pas de JSON brut.
        foreach (['/courses/receipt-articles', $receipt . '/line-candidates?label=LAIT', $receipt . '/line-insight?product=x'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects();
        }

        // Le jeu d'articles du choix: type en clair, article, enseignes et dernier prix, libelles des tickets.
        $this->client->xmlHttpRequest('GET', '/courses/receipt-articles');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertCount(46, $data['articles']);
        $byId = array_column($data['articles'], null, 'id');
        $bottle = $byId[$this->fixture->articles['bottle']->getPublicId()];
        self::assertSame(['Eau gazeuse', 'Saint-Yorre · bouteille · 1,15 l', 'ST YORRE EAU GAZEU..', 'Saint-Yorre'], [$bottle['type'], $bottle['name'], $bottle['ticket'], $bottle['brand']]);
        self::assertSame(['Kaufland'], array_column($bottle['chains'], 'n'));
        self::assertStringContainsString('0,54 €', $bottle['chains'][0]['p']);
        self::assertSame('Kaufland Rastatt', $bottle['chains'][0]['s']);
        self::assertSame([['c' => 'Kaufland', 'l' => 'ST YORRE EAU GAZEU..']], $bottle['labels']);
        self::assertSame('Mandeln gemahlen', $byId[$this->fixture->articles['almond']->getPublicId()]['german']);
        self::assertArrayNotHasKey('type', $byId[$this->fixture->articles['twin']->getPublicId()], 'Un article sans type le dit en n\'en portant pas.');
        self::assertContains('Eau gazeuse', array_column($data['types'], 'name'));

        // Les candidats d'une ligne, demandes a l'ouverture de son choix: le sur d'abord, puis les libelles proches.
        $this->client->xmlHttpRequest('GET', $receipt . '/line-candidates', ['label' => 'ST YORRE EAU GAZEU..']);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([$this->fixture->articles['bottle']->getPublicId(), 'sure'], [$answer['c'][0]['id'], $answer['c'][0]['trust']]);
        $others = array_column($answer['c'], 'trust', 'id');
        self::assertSame('suggest', $others[$this->fixture->articles['twin']->getPublicId()]);
        self::assertSame('suggest', $others[$this->fixture->articles['pack']->getPublicId()]);
        self::assertSame(['id' => $this->fixture->types['Eau gazeuse']->getPublicId(), 'name' => 'Eau gazeuse'], $answer['h'][0]['type']);
        self::assertSame('Saint-Yorre', $answer['h'][0]['brand']);
        $this->client->xmlHttpRequest('GET', $receipt . '/line-candidates', ['label' => '']);
        self::assertSame(['c' => [], 'h' => []], json_decode((string) $this->client->getResponse()->getContent(), true));

        // Ce que la ligne devient avec un article: le pack choisi, 3,24 EUR font 0,47 EUR le litre, et plus rien a
        // signaler.
        $line = ['label' => 'ST YORRE EAU GAZEU..', 'unit' => 'piece', 'quantity' => '1', 'unitPrice' => '3.24', 'lineTotal' => '3.24'];
        $this->client->xmlHttpRequest('GET', $receipt . '/line-insight', ['product' => $this->fixture->articles['pack']->getPublicId()] + $line);
        $pack = json_decode((string) $this->client->getResponse()->getContent(), true)['article'];
        self::assertSame(['Eau gazeuse', 'Saint-Yorre · pack · 6 × 1,15 l', 'Suivi du prix de : Saint-Yorre · pack · 6 × 1,15 l — 0,47 € / l', null], [$pack['type'], $pack['article'], $pack['tracking'], $pack['pack']]);
        // Avec la bouteille, le serveur redit que ce prix est plutot celui du pack.
        $this->client->xmlHttpRequest('GET', $receipt . '/line-insight', ['product' => $this->fixture->articles['bottle']->getPublicId()] + $line);
        $bottleInsight = json_decode((string) $this->client->getResponse()->getContent(), true)['article'];
        self::assertSame($this->fixture->articles['pack']->getPublicId(), $bottleInsight['pack']['id']);
        // Le contenu saisi sur la ligne passe avant celui de l'article.
        $this->client->xmlHttpRequest('GET', $receipt . '/line-insight', ['product' => $this->fixture->articles['bottle']->getPublicId(), 'contentQuantity' => '2', 'contentUnit' => 'l'] + $line);
        self::assertStringContainsString('1,62 € / l (avec le contenu noté sur cette ligne)', json_decode((string) $this->client->getResponse()->getContent(), true)['article']['tracking']);
        // Un article inconnu: rien.
        $this->client->xmlHttpRequest('GET', $receipt . '/line-insight', ['product' => 'inconnu'] + $line);
        self::assertSame(['article' => null], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testConfirmingCreatesTheArticlesDescribedInThePickerAndReusesOnlyWhenNothingWasAsked(): void
    {
        $url = '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review';
        $crawler = $this->client->request('GET', $url);
        $token = (string) $crawler->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
        $grocery = $this->fixture->category('Épicerie salée')->getPublicId();
        $line = static fn (string $label, string $amount, array $article): array => ['rawLabel' => $label, 'kind' => 'product', 'category' => $grocery, 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => $amount] + $article + ['product' => '', 'newProductName' => ''];
        $lines = [
            // Un article existant, choisi dans la fenetre (ici le pack, propose par « ce prix correspond plutôt à… »).
            $line('ST YORRE EAU GAZEU..', '3.24', ['product' => $this->fixture->articles['pack']->getPublicId()]),
            // Un nouvel article sous un nouveau type, avec marque, precision et contenu.
            $line('Bio Dinkel Vollkornbrot', '2.49', ['newProductName' => 'Bio Dinkel Vollkornbrot', 'newCreate' => '1', 'newTypeName' => 'Pain complet', 'newBrand' => 'K-Bio', 'newPrecision' => 'épeautre', 'newEach' => '500', 'newContentUnit' => 'g']),
            // Un nouvel article sous un type existant, qui porte le meme libelle qu'un article du catalogue: cree a
            // part.
            $line('ST YORRE EAU GAZEU..', '0.60', ['newProductName' => 'ST YORRE EAU GAZEU..', 'newCreate' => '1', 'newType' => $this->fixture->types['Eau gazeuse']->getPublicId(), 'newTypeLabel' => 'Eau gazeuse', 'newPrecision' => 'verre consigné', 'newCount' => '1', 'newEach' => '1', 'newContentUnit' => 'l']),
            // Sans rien demander: un nom deja au catalogue reprend l'article existant.
            $line('COQUILLETTE 500G', '0.95', ['newProductName' => 'COQUILLETTES 500G']),
            // Ni article ni nom: le nouvel article porte le libelle de la ligne.
            $line('Brot neu', '1.00', []),
        ];
        $payload = ['_token' => $token, 'purchaseDate' => (new \DateTime('-2 days'))->format('Y-m-d'), 'store' => $this->fixture->stores['kehl']->getPublicId(), 'newStoreName' => '', 'lines' => $lines,
            'totalToPay' => '8.28', 'payments' => [['kind' => 'card', 'amount' => '8.28', 'account' => $this->fixture->account->getPublicId(), 'operation' => 'new']]];

        // Un type choisi qui n'existe plus: refuse, rien n'est cree, et la description du nouvel article est gardee.
        $broken = $payload;
        $broken['lines'][2]['newType'] = 'disparu';
        $crawler = $this->client->request('POST', $url, $broken);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Le type de produit choisi pour le nouvel article « ST YORRE EAU GAZEU.. » n\'existe plus', $crawler->filter('#review-refusal')->text());
        self::assertSame('K-Bio', $crawler->filter('input[name="lines[1][newBrand]"]')->attr('value'));
        self::assertSame('1', $crawler->filter('input[name="lines[1][newCreate]"]')->attr('value'));
        self::assertStringContainsString('Pain complet (nouveau type)', $crawler->filter('[data-review-row]')->eq(1)->filter('[data-article-type]')->text());
        self::assertStringContainsString('Nouvel article : K-Bio · épeautre · 500 g', $crawler->filter('[data-review-row]')->eq(1)->filter('[data-article-name]')->text());
        self::assertSame($this->fixture->articles['pack']->getPublicId(), $crawler->filter('input[name="lines[0][product]"]')->attr('value'));
        $this->entityManager->clear();
        self::assertCount(46, static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user));

        $this->client->request('POST', $url, $payload);
        self::assertResponseRedirects();
        $this->entityManager->clear();
        $articles = static::getContainer()->get(CourseArticles::class);
        $products = static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user);
        self::assertCount(49, $products, 'Trois articles crees: le pain, la bouteille consignee, « Brot neu ».');
        $named = [];
        foreach ($products as $product) {
            $named[$this->encryption->decrypt($product->getEncryptedName())][] = $product;
        }
        $describe = static fn (CourseProduct $product): array => [$articles->typeName($product), $articles->brand($product), $articles->precision($product), $product->getUnitCount(), $product->getPackageQuantity(), $product->getContentUnit()];
        self::assertSame(['Pain complet', 'K-Bio', 'épeautre', null, 500.0, 'g'], $describe($named['Bio Dinkel Vollkornbrot'][0]));
        self::assertCount(2, $named['ST YORRE EAU GAZEU..'], 'La creation demandee ne reprend pas l\'article du meme nom.');
        $returnable = array_values(array_filter($named['ST YORRE EAU GAZEU..'], fn (CourseProduct $product): bool => $product->getPublicId() !== $this->fixture->articles['bottle']->getPublicId()))[0];
        self::assertSame(['Eau gazeuse', null, 'verre consigné', 1.0, 1.0, 'l'], $describe($returnable));
        self::assertSame($this->fixture->types['Eau gazeuse']->getPublicId(), $returnable->getGroup()?->getPublicId());
        self::assertCount(1, $named['COQUILLETTES 500G']);
        self::assertCount(1, $named['Brot neu']);
        self::assertNull($named['Brot neu'][0]->getGroup());

        $receipt = static::getContainer()->get(CourseReceiptRepository::class)->findOneForUserByPublicId($this->user, $this->fixture->pending->getPublicId());
        self::assertTrue($receipt->isConfirmed());
        $attached = array_map(static fn (CourseReceiptLine $one): ?string => $one->getProduct()?->getPublicId(), $receipt->getLines()->toArray());
        self::assertSame([$this->fixture->articles['pack']->getPublicId(), $named['Bio Dinkel Vollkornbrot'][0]->getPublicId(), $returnable->getPublicId(), $this->fixture->articles['pasta']->getPublicId(), $named['Brot neu'][0]->getPublicId()], array_values($attached));

        // La page du ticket confirme redit a quoi chaque ligne est rattachee et le suivi de prix qu'elle nourrit.
        $crawler = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId());
        self::assertResponseIsSuccessful();
        $cells = $crawler->filter('tbody tr');
        self::assertStringContainsString('Suivi du prix de : Saint-Yorre · pack · 6 × 1,15 l — 0,47 € / l', $cells->eq(0)->filter('[data-article-tracking]')->text());
        self::assertSame('Pain complet', $cells->eq(1)->filter('[data-article-type]')->text());
        self::assertStringContainsString('K-Bio · épeautre · 500 g — 4,98 € / kg', $cells->eq(1)->filter('[data-article-tracking]')->text());
        self::assertStringContainsString('verre consigné · 1 l — 0,60 € / l', $cells->eq(2)->filter('[data-article-tracking]')->text());
    }

    public function testALineOfAConfirmedReceiptIsReattachedWithTheSamePicker(): void
    {
        $receipt = $this->fixture->confirmed;
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        // La meme fenetre de choix, une fois; aucune liste deroulante; chaque ligne dit son type, son article, son
        // suivi de prix.
        self::assertCount(0, $crawler->filter('select[name="product"]'));
        self::assertCount(1, $crawler->filter('[data-course-article-picker-target="dialog"]'));
        self::assertSame('true', $crawler->filter('[data-controller~="course-article-picker"]')->attr('data-course-article-picker-submit-value'));
        $water = $crawler->filter('tbody tr')->eq(1);
        self::assertSame('Eau gazeuse', $water->filter('[data-article-type]')->text());
        self::assertSame('Saint-Yorre · bouteille · 1,15 l', $water->filter('[data-article-name]')->text());
        self::assertSame('Suivi du prix de : Saint-Yorre · bouteille · 1,15 l — 0,48 € / l', $water->filter('[data-article-tracking]')->text());
        self::assertCount(0, $crawler->filter('tbody [data-article-pack]'), '0,55 EUR est bien le prix de la bouteille: rien a signaler.');
        self::assertCount(0, $crawler->filter('[data-article-suggestions]'));

        $line = $receipt->getLines()->get(1);
        $action = $url . '/lines/' . $line->getPublicId() . '/product';
        $form = $crawler->filter(sprintf('form[action="%s"][data-article-field]', $action));
        self::assertSame('ST YORRE EAU GAZEU..', $form->attr('data-label'));
        self::assertSame($this->fixture->articles['bottle']->getPublicId(), $form->filter('input[name="product"][data-article-input]')->attr('value'));
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $lineProduct = function () use ($line): ?CourseProduct {
            $this->entityManager->clear();

            return $this->entityManager->getRepository(CourseReceiptLine::class)->find($line->getId())?->getProduct();
        };

        // Un article existant choisi dans la fenetre: enregistre tout de suite, et appris pour ce magasin.
        $this->client->request('POST', $action, ['_token' => $token, 'product' => $this->fixture->articles['pack']->getPublicId()]);
        self::assertResponseRedirects($url);
        self::assertSame($this->fixture->articles['pack']->getPublicId(), $lineProduct()?->getPublicId());

        // Un nouvel article cree depuis la fenetre, sous un type existant: il porte le libelle de la ligne.
        $this->client->request('POST', $action, ['_token' => $token, 'product' => '', 'newCreate' => '1', 'newType' => $this->fixture->types['Eau gazeuse']->getPublicId(), 'newBrand' => 'Saint-Yorre', 'newPrecision' => 'pack de 4', 'newCount' => '4', 'newEach' => '1,15', 'newContentUnit' => 'l']);
        self::assertResponseRedirects($url);
        $created = $lineProduct();
        self::assertNotNull($created);
        self::assertNotContains($created->getPublicId(), [$this->fixture->articles['pack']->getPublicId(), $this->fixture->articles['bottle']->getPublicId()]);
        $articles = static::getContainer()->get(CourseArticles::class);
        self::assertSame(['ST YORRE EAU GAZEU..', 'Eau gazeuse', 'Saint-Yorre', 'pack de 4', 4.0, 4.6, 'l'], [$this->encryption->decrypt($created->getEncryptedName()), $articles->typeName($created), $articles->brand($created), $articles->precision($created), $created->getUnitCount(), $created->getPackageQuantity(), $created->getContentUnit()]);
        $store = $this->entityManager->getRepository(\App\Entity\CourseStore::class)->find($this->fixture->stores['kehl']->getId());
        $alias = static::getContainer()->get(CourseProductAliasRepository::class)->findOneForUserStoreAndLabel($this->user, $store, CourseStoreAlias::normalize('ST YORRE EAU GAZEU..'));
        self::assertSame($created->getPublicId(), $alias?->getProduct()?->getPublicId());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Suivi du prix de : Saint-Yorre · pack de 4 · 4 × 1,15 l — 0,12 € / l', $crawler->filter('tbody tr')->eq(1)->filter('[data-article-tracking]')->text());

        // Ni article ni creation demandee: rien a faire de cet envoi.
        $this->client->request('POST', $action, ['_token' => $token, 'product' => '']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($created->getPublicId(), $lineProduct()?->getPublicId());
    }

    /** Un article fusionne entre-temps n'est pris par aucune ligne qui ne le portait pas; celui qui l'a repris est propose. */
    public function testAnArchivedArticleIsNeverTakenByALineThatDidNotCarryIt(): void
    {
        $twin = $this->fixture->articles['twin']->getPublicId();
        $bottle = $this->fixture->articles['bottle']->getPublicId();
        $products = static::getContainer()->get(CourseProductRepository::class);
        $merge = function () use ($products, $twin, $bottle): void {
            static::getContainer()->get(\App\Service\Course\CourseProductManager::class)->merge($this->user, $products->findOneForUserByPublicId($this->user, $twin), $products->findOneForUserByPublicId($this->user, $bottle));
            $this->entityManager->flush();
        };
        $url = '/courses/receipts/' . $this->fixture->pending->getPublicId() . '/review';
        $token = (string) $this->client->request('GET', $url)->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
        $this->user = $this->entityManager->find(User::class, $this->user->getId());
        $merge();
        $payload = ['_token' => $token, 'purchaseDate' => (new \DateTime('-2 days'))->format('Y-m-d'), 'store' => $this->fixture->stores['kehl']->getPublicId(), 'newStoreName' => '', 'totalToPay' => '0.60',
            'lines' => [['rawLabel' => 'GT YORRE', 'kind' => 'product', 'product' => $twin, 'newProductName' => '', 'category' => $this->fixture->category('Épicerie salée')->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => '0.60']],
            'payments' => [['kind' => 'card', 'amount' => '0.60', 'account' => $this->fixture->account->getPublicId(), 'operation' => 'new']]];
        $page = $this->client->request('POST', $url, $payload);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ligne « GT YORRE » : l\'article «', $page->filter('#review-refusal')->text());
        self::assertStringContainsString('a été fusionné dans «', $page->filter('#review-refusal')->text());
        $row = $page->filter('[data-review-row]')->eq(0);
        self::assertSame($twin, $row->filter('[data-article-input]')->attr('data-article-refused'));
        $data = json_decode($page->filter('script[data-course-article-picker-target="lines"]')->text(null, false), true);
        self::assertSame($bottle, reset($data)['c'][0]['id'], 'L\'article gardé est proposé en premier, jamais choisi d\'office.');
        $this->entityManager->clear();
        self::assertTrue(static::getContainer()->get(CourseReceiptRepository::class)->find($this->fixture->pending->getId())->isPendingReview());

        // Le rattachement d'une ligne d'un ticket confirme refuse le meme article.
        $confirmed = '/courses/receipts/' . $this->fixture->confirmed->getPublicId();
        $line = $this->fixture->confirmed->getLines()->get(0);
        $action = $confirmed . '/lines/' . $line->getPublicId() . '/product';
        $before = $this->entityManager->find(CourseReceiptLine::class, $line->getId())->getProduct()?->getPublicId();
        $token = (string) $this->client->request('GET', $confirmed)->filter(sprintf('form[action="%s"][data-article-field] input[name="_token"]', $action))->attr('value');
        $this->client->request('POST', $action, ['_token' => $token, 'product' => $twin]);
        self::assertResponseRedirects();
        $this->entityManager->clear();
        self::assertNotSame($twin, $before);
        self::assertSame($before, $this->entityManager->find(CourseReceiptLine::class, $line->getId())->getProduct()?->getPublicId());
    }

    /** La correction d'un ticket garde l'article archive que la ligne portait deja, et le refuse sur une autre ligne. */
    public function testACorrectionKeepsTheArchivedArticleOfItsOwnLineOnly(): void
    {
        $receipt = $this->fixture->confirmed;
        $line = $receipt->getLines()->get(1);
        $product = $line->getProduct();
        self::assertNotNull($product);
        $product->archive();
        $this->entityManager->flush();
        $url = '/courses/receipts/' . $receipt->getPublicId() . '/edit';
        $page = $this->client->request('GET', $url);
        $form = $page->filter('form[data-controller~="course-receipt-review"]');
        $values = $form->form()->getPhpValues();
        $rows = $values['lines'];
        $kept = array_values(array_filter(array_keys($rows), static fn (int|string $index): bool => ($rows[$index]['product'] ?? '') === $product->getPublicId()));
        self::assertCount(1, $kept);
        $other = array_values(array_diff(array_keys($rows), $kept))[0];

        $total = array_sum(array_map(static fn (array $one): float => (float) str_replace(',', '.', (string) $one['lineTotal']), $rows));
        $values['totalToPay'] = (string) $total;
        $values['payments'] = [['kind' => 'card', 'amount' => (string) $total, 'account' => $this->fixture->account->getPublicId(), 'operation' => 'new']];
        $values['lines'][$other]['product'] = $product->getPublicId();
        $page = $this->client->request('POST', $url, $values);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('est archivé. Choisissez un autre article, ou rétablissez-le d\'abord depuis les Archives.', $page->filter('#review-refusal')->text());

        $values['lines'][$other]['product'] = $rows[$other]['product'];
        $this->client->request('POST', $url, $values);
        self::assertResponseRedirects('/courses/receipts/' . $receipt->getPublicId());
        $this->entityManager->clear();
        $again = static::getContainer()->get(CourseReceiptRepository::class)->find($receipt->getId());
        self::assertCount(1, array_filter($again->getLines()->toArray(), static fn (CourseReceiptLine $one): bool => $one->getProduct()?->getPublicId() === $product->getPublicId()));
    }

    public function testDuplicateArticlesAreProposedFromTheirLabelsAndNeverMergedOnTheirOwn(): void
    {
        $suggestions = static fn (): array => static::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseProductMergeSuggestion::class)->findAll();
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:propose-duplicates'));

        // A blanc: la paire est montree, rien n'est ecrit.
        self::assertSame(0, $command->execute(['--dry-run' => true]));
        $output = $command->getDisplay();
        self::assertStringContainsString('Dans la même enseigne (tickets de Kaufland Kehl et de Kaufland Rastatt), ces deux articles portent des libellés presque identiques (« ST YORRE EAU GAZEU.. » et « GT YORRE EAU GAZEU.. »).', $output);
        self::assertMatchesRegularExpression('/fiche gardée\s+: Eau gazeuse — Saint-Yorre · bouteille · 1,15 l \(nom sur les tickets : « ST YORRE EAU GAZEU\.\. »\)/u', $output);
        self::assertMatchesRegularExpression('/fiche reprise : sans type de produit — GT YORRE EAU GAZEU\.\./u', $output);
        self::assertStringContainsString('1 rapprochement(s) seraient proposés. Rien n\'a été écrit.', $output);
        // La bouteille et le pack de la meme eau, deux tailles du meme produit, ne sont jamais proposes.
        self::assertStringNotContainsString('6 × 1,15 l', $output);
        self::assertCount(0, $suggestions());

        // Pour de bon: une proposition, aucune reunion. Relancee, la commande ne repropose rien.
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('1 rapprochement(s) proposés', $command->getDisplay());
        self::assertCount(1, $suggestions());
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('0 rapprochement(s) proposés', $command->getDisplay());
        self::assertCount(1, $suggestions());
        self::assertCount(46, static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user), 'Aucune fiche n\'a ete reunie ni archivee.');

        // La page montre les deux fiches cote a cote (ce qui differe d'abord), et ce que la reunion ferait.
        $crawler = $this->client->request('GET', '/courses/products/suggestions');
        self::assertResponseIsSuccessful();
        self::assertSame('Paire 1 sur 1', $crawler->filter('[data-suggestion-position]')->text());
        $sides = $crawler->filter('[data-suggestion-side]');
        self::assertCount(2, $sides);
        self::assertStringContainsString('Fiche reprise', $sides->eq(0)->text());
        self::assertStringContainsString('GT YORRE EAU GAZEU..', $sides->eq(0)->text());
        foreach (['Fiche gardée', 'Eau gazeuse', 'Saint-Yorre', 'bouteille', '1,15 l'] as $expected) {
            self::assertStringContainsString($expected, $sides->eq(1)->text());
        }
        $cell = static fn (string $row, string $side): string => $crawler->filter('[data-suggestion-cell="' . $row . '"][data-side="' . $side . '"]')->text();
        self::assertStringContainsString('1 achat', $cell('bought', 'product'));
        self::assertStringContainsString('2 achats', $cell('bought', 'target'));
        self::assertStringContainsString('« GT YORRE EAU GAZEU.. » chez Kaufland', $cell('labels', 'product'));
        self::assertStringContainsString('« ST YORRE EAU GAZEU.. » chez Kaufland', $cell('labels', 'target'));
        self::assertStringContainsString('0,54 € / pièce chez Kaufland Rastatt', $cell('chains', 'target'));
        $main = $crawler->filter('main')->text();
        self::assertStringContainsString('Pourquoi cette proposition : Dans la même enseigne (tickets de Kaufland Kehl et de Kaufland Rastatt)', $main);
        self::assertStringContainsString('Si vous les réunissez : l\'achat de la fiche reprise, ses libellés de ticket, ses offres et ses lignes de liste passent à la fiche gardée', $main);
        self::assertStringContainsString('La fiche reprise est archivée', $main);

        // Refusee, la paire n'est plus jamais proposee.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $pending = static::getContainer()->get(CourseProductMergeSuggestionRepository::class)->findPendingForUser($manager->getRepository(User::class)->find($this->user->getId()));
        self::assertCount(1, $pending);
        static::getContainer()->get(CourseProductOrganizer::class)->refuse($pending[0]);
        $manager->flush();
        self::assertSame(0, $command->execute(['--dry-run' => true]));
        self::assertStringContainsString('0 rapprochement(s) seraient proposés', $command->getDisplay());
        self::assertSame(0, $command->execute(['--user' => 'inconnu']) === 0 ? 1 : 0, 'Un compte inconnu est refuse.');
    }
}
