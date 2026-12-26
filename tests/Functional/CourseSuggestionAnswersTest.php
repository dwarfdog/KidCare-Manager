<?php

namespace App\Tests\Functional;

use App\Entity\CourseProduct;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\User;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseVariants;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

/**
 * « Rapprochements proposés »: quatre reponses (meme article, declinaison differente, format different, rien a voir),
 * le contenu de chaque fiche corrige sur place, et les propositions contraires aux regles (deux gouts, deux parfums,
 * deux tailles) retirees d'office.
 *
 * Aucune IA, aucun appel exterieur.
 */
final class CourseSuggestionAnswersTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;
    private ReceiptReviewFixture $fixture;
    private User $user;
    /** @var array<string, CourseProduct> */
    private array $a = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('rapprochements')->setPassword('test-password')->setEmail('rapprochements@example.test')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->entityManager->flush();
        $f = $this->fixture = new ReceiptReviewFixture($this->entityManager, $this->encryption, static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        [$sweet, $home, $baby] = [$f->category('Épicerie sucrée'), $f->category('Entretien & Maison'), $f->category('Bébé')];
        [$chocolate, $compote, $softener, $nappies] = [$f->type('Chocolat en tablette', 'kg'), $f->type('Compote en gourde', 'kg'), $f->type('Adoucissant', 'l'), $f->type('Couches-culottes', 'unit', 'culotte')];
        // Articles couvrant chaque cas: contenus, precisions, marques et codes-barres egaux, differents ou absents,
        // fiche archivee.
        $this->a = [
            'milka2' => $f->article('MILKA RIZ 2X100G', $sweet, $chocolate, 'Milka', 'au lait, riz croustillant', 2, 100, 'g'),
            'milka100' => $f->article('MILKA RIZ CROUST', $sweet, $chocolate, 'Milka', 'au lait, riz croustillant', 100),
            'deliA' => $f->article('PTIT DELI FRAMB CASSIS', $sweet, $compote, 'P\'tit Déli', 'framboise-cassis', null, 150, 'g'),
            'deliB' => $f->article('PTIT DELI FRAISE', $sweet, $compote, 'P\'tit Déli', 'fraise', null, 150, 'g'),
            'deliC' => $f->article('PTIT DELI POMME', $sweet, $compote, 'P\'tit Déli', 'pomme', null, 150, 'g'),
            'lenorA' => $f->article('LENOR JASMIN', $home, $softener, 'Lenor', 'jasmin et rose', null, 1.491, 'l'),
            'lenorB' => $f->article('LENOR AMBRE', $home, $softener, 'Lenor', 'ambre et orchidée'),
            'lenorC' => $f->article('LENOR ADOUCISSANT', $home, $softener, 'Lenor'),
            'babyM' => $f->article('BABYLOVE PANTS M', $baby, $nappies, 'babylove', 'taille m', 9),
            'babyL' => $f->article('BABYLOVE PANTS L', $baby, $nappies, 'babylove', 'taille l', 9),
            'lindt' => $f->article('LINDT LAIT 100G', $sweet, $chocolate, 'Lindt', 'au lait', null, 100, 'g'),
            'milkaLait' => $f->article('MILKA LAIT 100G', $sweet, $chocolate, 'Milka', 'au lait', null, 100, 'g'),
            'milkaBig' => $f->article('MILKA LAIT 300G', $sweet, $chocolate, 'Milka', 'au lait', null, 300, 'g'),
            'buenoA' => $f->article('KINDER BUENO', $sweet, $chocolate, 'Kinder', 'classic', 2, 21.5, 'g')->setBarcode('4008400935225'),
            'buenoB' => $f->article('KINDER BUENO WHITE', $sweet, $chocolate, 'Kinder', 'white', 2, 19.5, 'g')->setBarcode('04008400935225'),
            'old' => $f->article('MILKA ANCIEN', $sweet, $chocolate, 'Milka', 'au lait')->archive(),
        ];
        $f->articles += $this->a;
        $f->receipt('auchan', new \DateTime('-9 days'), [['MILKA RIZ 2X100G', 'milka2', 2.49], ['MILKA LAIT 100G', 'milkaLait', 1.15]]);
        $f->receipt('kehl', new \DateTime('-5 days'), [['MILKA RIZ CROUST', 'milka100', 1.29]]);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
    }

    public function testStalePendingPairsAreWithdrawnAndNeverProposedAgain(): void
    {
        // Propositions contraires aux regles: deux gouts, deux parfums, deux tailles, deux marques, une fiche archivee.
        foreach ([['deliA', 'deliB'], ['lenorA', 'lenorB'], ['babyM', 'babyL'], ['lindt', 'milkaLait'], ['old', 'milkaLait']] as [$source, $target]) {
            $this->pair($source, $target);
        }
        // Celles-ci restent: contenus differents (signales a l'ecran), precision absente d'un cote, meme code-barres.
        $this->pair('milka2', 'milka100');
        $this->pair('lenorC', 'lenorA');
        $this->pair('buenoB', 'buenoA');
        $active = count(static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user));
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:review-suggestions'));

        // A blanc: la liste en clair, rien d'ecrit.
        self::assertSame(0, $command->execute(['--dry-run' => true, '--user' => (string) $this->user->getId()]));
        $output = preg_replace('/\s+/u', ' ', $command->getDisplay());
        self::assertStringContainsString('Serait retirée : deux précisions différentes (« framboise-cassis » et « fraise ») : ce sont deux déclinaisons.', $output);
        self::assertStringContainsString('fiche reprise : Compote en gourde — P\'tit Déli · framboise-cassis · 150 g (nom sur les tickets : « PTIT DELI FRAMB CASSIS »)', $output);
        self::assertStringContainsString('fiche gardée : Compote en gourde — P\'tit Déli · fraise · 150 g', $output);
        self::assertStringContainsString('deux précisions différentes (« jasmin et rose » et « ambre et orchidée »)', $output);
        self::assertStringContainsString('babylove · taille m · 9 culottes', $output);
        self::assertStringContainsString('Serait retirée : deux marques différentes (« Lindt » et « Milka »).', $output);
        self::assertStringContainsString('Serait retirée : une des deux fiches est archivée.', $output);
        self::assertStringContainsString('[archivée]', $output);
        self::assertStringContainsString('5 proposition(s) en attente seraient retirées. Rien n\'a été écrit.', $output);
        self::assertStringNotContainsString('riz croustillant', $output);
        self::assertStringNotContainsString('Kinder', $output);
        self::assertSame(8, $this->having(CourseProductMergeSuggestion::STATUS_PENDING));

        // Pour de bon: cinq retirees, trois en attente, aucune fiche touchee. Relancee, la commande ne retire plus
        // rien.
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('5 proposition(s) en attente retirées. Aucune fiche n\'a été réunie, archivée ni modifiée.', preg_replace('/\s+/u', ' ', $command->getDisplay()));
        self::assertSame(5, $this->having(CourseProductMergeSuggestion::STATUS_WITHDRAWN));
        self::assertSame(3, $this->having(CourseProductMergeSuggestion::STATUS_PENDING));
        foreach ([['deliA', 'deliB'], ['lenorA', 'lenorB'], ['babyM', 'babyL'], ['lindt', 'milkaLait'], ['old', 'milkaLait']] as [$source, $target]) {
            self::assertSame([CourseProductMergeSuggestion::STATUS_WITHDRAWN], $this->statuses($source, $target));
        }
        foreach ([['milka2', 'milka100'], ['lenorC', 'lenorA'], ['buenoB', 'buenoA']] as [$source, $target]) {
            self::assertSame([CourseProductMergeSuggestion::STATUS_PENDING], $this->statuses($source, $target));
        }
        self::assertSame($active, count(static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user)));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('0 proposition(s) en attente retirées', $command->getDisplay());
        self::assertSame(1, $command->execute(['--user' => 'inconnu']));

        // Rien ne les repropose: ni le rangement (meme type, meme marque; libelles), ni un signalement de la recherche.
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $organizer->organize($this->user, [
            [$this->a['deliA'], $this->a['deliB'], 'Même article sous deux libellés.'],
            // Deux gouts jamais proposes jusque-la: le signalement de la recherche ne suffit pas.
            [$this->a['deliA'], $this->a['deliC'], 'Même article sous deux libellés.'],
            // Une precision d'un seul cote: la paire peut etre proposee.
            [$this->a['lenorB'], $this->a['lenorC'], 'Même article sous deux libellés.'],
        ]);
        self::assertSame([CourseProductMergeSuggestion::STATUS_WITHDRAWN], $this->statuses('deliA', 'deliB'));
        self::assertSame([], $this->statuses('deliA', 'deliC'));
        self::assertSame([], $this->statuses('deliB', 'deliC'));
        self::assertSame([], $this->statuses('milkaLait', 'milkaBig'), 'Deux contenus connus et differents de la meme marque ne sont pas proposes.');
        self::assertSame([CourseProductMergeSuggestion::STATUS_PENDING], $this->statuses('lenorB', 'lenorC'));
        self::assertSame($active, count(static::getContainer()->get(CourseProductRepository::class)->findActiveForUser($this->user)), 'Le rangement n\'a rien reuni.');

        // Une precision ecrite depuis rend deux propositions en attente sans objet: le rangement les retire lui-meme.
        static::getContainer()->get(CourseArticles::class)->setPrecision($this->a['lenorC'], 'fraîcheur d\'avril');
        $this->entityManager->flush();
        $result = $organizer->organize($this->user);
        self::assertSame(2, $result['withdrawn']);
        self::assertSame([CourseProductMergeSuggestion::STATUS_WITHDRAWN], $this->statuses('lenorC', 'lenorA'));
        self::assertSame([CourseProductMergeSuggestion::STATUS_WITHDRAWN], $this->statuses('lenorB', 'lenorC'));
        self::assertSame([CourseProductMergeSuggestion::STATUS_PENDING], $this->statuses('milka2', 'milka100'));
        self::assertSame([CourseProductMergeSuggestion::STATUS_PENDING], $this->statuses('buenoB', 'buenoA'));
    }

    public function testThePageSaysWhenContentsDifferAndLetsEachSideBeCorrectedInPlace(): void
    {
        $milka = $this->pair('milka2', 'milka100');
        $lenor = $this->pair('lenorC', 'lenorA');
        // Une proposition de Claude en attente pour le contenu de la fiche sans contenu: ecrite a cote, jamais dans les
        // cases.
        $this->a['lenorC']->proposeContent(1.491, 'l');
        $this->entityManager->flush();

        // Une paire a la fois: la premiere en attente, sa place, et « Passer » vers la suivante.
        $crawler = $this->client->request('GET', '/courses/products/suggestions');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-suggestion]'));
        $section = $crawler->filter('#suggestion-' . $milka->getPublicId());
        self::assertSame('Paire 1 sur 2', $section->filter('[data-suggestion-position]')->text());
        self::assertSame('/courses/products/suggestions?paire=' . $lenor->getPublicId(), $section->filter('a[data-suggestion-skip]')->attr('href'));
        // En tete de la paire: les contenus ne vont pas ensemble.
        self::assertSame('incoherent', $section->filter('[data-suggestion-contents]')->attr('data-suggestion-contents'));
        self::assertStringContainsString('Les contenus diffèrent : 2 × 100 g d\'un côté, 100 pièces de l\'autre.', $section->filter('[data-suggestion-contents]')->text());
        // Chaque fiche: son dernier prix au kilo. Le « 100 pièces » ne donne aucun prix au kilo.
        $cell = static fn (Crawler $in, string $row, string $side): Crawler => $in->filter('[data-suggestion-cell="' . $row . '"][data-side="' . $side . '"]');
        self::assertStringContainsString('Dernier prix au kilo', $section->filter('[data-suggestion-compare]')->text());
        self::assertStringContainsString('Fiche reprise : 12,45 € / kg Prix relevé : 2,49 € / pièce chez Auchan Exempleville', $cell($section, 'price', 'product')->text());
        self::assertStringContainsString('Fiche gardée : non calculable avec le contenu de cette fiche Prix relevé : 1,29 € / pièce chez Kaufland Kehl', $cell($section, 'price', 'target')->text());
        // D'abord ce qui differe (le contenu, le prix, les libelles); ce qui est identique est replie derriere « Tout
        // voir ».
        self::assertSame('Fiche reprise : 2 × 100 g', $cell($section, 'pack', 'product')->text());
        self::assertSame('Fiche gardée : 100 pièces', $cell($section, 'pack', 'target')->text());
        self::assertCount(0, $cell($section, 'brand', 'product'));
        self::assertCount(0, $section->filter('[data-suggestion-compare] [data-suggestion-cell="precision"]'));
        $folded = $section->filter('details[data-suggestion-same]');
        self::assertNull($folded->attr('open'));
        self::assertStringContainsString('Tout voir (4 renseignements identiques des deux côtés)', $folded->filter('summary')->text());
        self::assertSame(['Chocolat en tablette', 'Milka', 'au lait, riz croustillant', '1 achat'], $folded->filter('dd')->each(static fn (Crawler $value): string => $value->text()));
        // Quatre reponses, chacune avec ce qu'elle fait; aucune n'est mise en avant par les contenus.
        self::assertSame(['Même article : réunir', 'Déclinaison différente', 'Format différent', 'Rien à voir'], $section->filter('[data-suggestion-answer] button')->each(static fn (Crawler $button): string => trim($button->text())));
        // Ce que fait chaque reponse est dit une fois, en haut de la page; chaque bouton y renvoie.
        self::assertCount(1, $crawler->filter('details[data-suggestion-help]'));
        foreach (['variant' => 'autre goût, parfum ou taille', 'format' => 'autre contenu de paquet (100 g et 2 × 100 g)', 'refuse' => 'deux produits différents'] as $decision => $explained) {
            $described = (string) $section->filter('[data-suggestion-answer="' . $decision . '"] button')->attr('aria-describedby');
            $help = $crawler->filter('[data-suggestion-help] #' . $described)->text();
            self::assertStringContainsString($explained, $help);
            self::assertStringContainsString('la paire n\'est plus proposée', $help);
            self::assertCount(0, $section->filter('[data-suggestion-answer="' . $decision . '"] p'));
        }
        self::assertStringContainsString('La réunion ne s\'annule pas d\'un clic.', $crawler->filter('#suggestion-help-accept')->text());
        self::assertStringContainsString('Rien n\'est enregistré : la paire revient après les autres.', $crawler->filter('#' . $section->filter('a[data-suggestion-skip]')->attr('aria-describedby'))->text());
        // Reunir deux contenus differents: une confirmation qui nomme les deux et celui qui reste.
        self::assertStringContainsString('Je confirme la réunion de deux contenus différents : « 2 × 100 g » (fiche reprise) et « 100 pièces » (fiche gardée). La fiche gardée conserve « 100 pièces ». Les achats repris gardent « 200 g » : leur prix au kilo ne change pas. Ils gardent aussi leur nombre d\'unités (2) : leur prix à l\'unité ne change pas.', $section->filter('[data-suggestion-confirm]')->text());
        // La case appartient au formulaire « réunir », qui ne part pas sans elle.
        self::assertNotNull($section->filter('input[name="confirm_contents"]')->attr('required'));
        self::assertSame($section->filter('[data-suggestion-answer="accept"]')->attr('id'), $section->filter('input[name="confirm_contents"]')->attr('form'));
        // Les cases de chaque cote montrent ce que la fiche sait, et sont ouvertes quand les contenus different.
        $forms = $section->filter('[data-suggestion-content] form');
        self::assertCount(2, $forms);
        self::assertSame(['2', '100', ''], [$forms->eq(0)->filter('input[name="unitCount"]')->attr('value'), $forms->eq(0)->filter('input[name="unitQuantity"]')->attr('value'), $forms->eq(1)->filter('input[name="unitQuantity"]')->attr('value')]);
        self::assertNotNull($section->filter('[data-suggestion-content="target"]')->attr('open'));

        // L'autre paire: un contenu manque d'un cote; la proposition de Claude est a cote, les cases restent vides.
        $other = $this->client->request('GET', '/courses/products/suggestions?paire=' . $lenor->getPublicId())->filter('#suggestion-' . $lenor->getPublicId());
        self::assertSame('Paire 2 sur 2', $other->filter('[data-suggestion-position]')->text());
        self::assertSame('/courses/products/suggestions?paire=' . $milka->getPublicId(), $other->filter('a[data-suggestion-skip]')->attr('href'), 'Apres la derniere paire vient la premiere.');
        self::assertSame('missing', $other->filter('[data-suggestion-contents]')->attr('data-suggestion-contents'));
        self::assertStringContainsString('Le contenu manque sur la fiche qui serait reprise ; l\'autre indique 1,491 l.', $other->filter('[data-suggestion-contents]')->text());
        self::assertCount(0, $other->filter('[data-suggestion-confirm]'));
        $empty = $other->filter('[data-suggestion-content="product"]');
        self::assertSame('', (string) $empty->filter('input[name="unitQuantity"]')->attr('value'));
        self::assertSame('', (string) $empty->filter('input[name="unitCount"]')->attr('value'));
        self::assertStringContainsString('Proposé par Claude : 1,491 l', $empty->text());
        self::assertSame('Reprendre', trim($empty->filter('button[data-action="course-content#take"]')->text()));

        $token = (string) $section->filter('input[name="_token"]')->first()->attr('value');
        $url = '/courses/products/suggestions/' . $milka->getPublicId() . '/content';
        // Une saisie qui n'est pas un nombre: refusee, rien ne change.
        foreach (['cent', '0,0004'] as $typed) {
            $this->client->xmlHttpRequest('POST', $url, ['_token' => $token, 'side' => 'target', 'unitCount' => '', 'unitQuantity' => $typed, 'contentUnit' => 'g']);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Le contenu d\'une unité doit être un nombre plus grand que zéro', (string) json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
        }
        // Jeton absent, cote inconnu, paire d'un autre compte.
        $this->client->request('POST', $url, ['_token' => 'faux', 'side' => 'target', 'unitQuantity' => '100', 'contentUnit' => 'g']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url, ['_token' => $token, 'side' => 'autre', 'unitQuantity' => '100', 'contentUnit' => 'g']);
        self::assertResponseStatusCodeSame(404);
        $stranger = (new User())->setUsername('voisin')->setPassword('test-password')->setEmail('voisin@example.test')->setEmailVerified(true);
        $this->entityManager->persist($stranger);
        $this->entityManager->flush();
        $this->client->loginUser($stranger);
        foreach ([['POST', $url], ['POST', '/courses/products/suggestions/' . $milka->getPublicId() . '/variant'], ['GET', '/courses/products/suggestions/' . $milka->getPublicId()]] as [$method, $path]) {
            $this->client->request($method, $path, ['_token' => $token, 'side' => 'target', 'unitQuantity' => '100', 'contentUnit' => 'g']);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->loginUser($this->user);
        // La session a change: la page est relue, avec son nouveau jeton.
        $token = (string) $this->client->request('GET', '/courses/products/suggestions')->filter('#suggestion-' . $milka->getPublicId() . ' input[name="_token"]')->first()->attr('value');
        $kept = $this->product('milka100');
        self::assertSame([100.0, null], [$kept->getUnitCount(), $kept->getPackageQuantity()]);
        self::assertSame([CourseProductMergeSuggestion::STATUS_PENDING], $this->statuses('milka2', 'milka100'));

        // La fiche gardee corrigee sur place: « 100 pièces » etait 100 g. La paire revient seule, remise a jour.
        $this->client->xmlHttpRequest('POST', $url, ['_token' => $token, 'side' => 'target', 'unitCount' => '', 'unitQuantity' => '100', 'contentUnit' => 'g']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/courses/products/suggestions/' . $milka->getPublicId() . '?saved=target', $this->client->getResponse()->headers->get('Location'));
        $fragment = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $fragment->filter('[data-suggestion]'));
        self::assertSame($milka->getPublicId(), $fragment->filter('[data-suggestion]')->attr('data-suggestion'));
        // Les deux contenus sont connus et differents: c'est dit, sans rien mettre en avant.
        self::assertSame('different', $fragment->filter('[data-suggestion-contents]')->attr('data-suggestion-contents'));
        self::assertStringContainsString('Formats différents : 2 × 100 g et 100 g.', $fragment->filter('[data-suggestion-contents]')->text());
        self::assertStringContainsString('Contenu enregistré : 100 g.', $fragment->filter('[data-suggestion-content="target"] [data-suggestion-saved]')->text());
        self::assertCount(0, $fragment->filter('[data-suggestion-content="product"] [data-suggestion-saved]'));
        self::assertStringContainsString('12,90 € / kg', $cell($fragment, 'price', 'target')->text());
        self::assertStringContainsString('12,45 € / kg', $cell($fragment, 'price', 'product')->text());
        self::assertSame('Fiche gardée : 100 g', $cell($fragment, 'pack', 'target')->text());
        self::assertSame('Paire 1 sur 2', $fragment->filter('[data-suggestion-position]')->text());
        self::assertStringContainsString('« 2 × 100 g » (fiche reprise) et « 100 g » (fiche gardée). La fiche gardée conserve « 100 g ». Les achats repris gardent « 200 g » : leur prix au kilo ne change pas.', $fragment->filter('[data-suggestion-confirm]')->text());
        // Aucune reponse n'est mise en avant: les quatre boutons ont la meme allure.
        $looks = array_merge($fragment->filter('[data-suggestion-answer] button')->each(static fn (Crawler $button): string => (string) $button->attr('class')), [(string) $fragment->filter('a[data-suggestion-skip]')->attr('class')]);
        self::assertCount(5, $looks);
        self::assertCount(1, array_unique(array_slice($looks, 0, 4)));
        foreach ($looks as $look) {
            self::assertStringContainsString('btn btn-secondary min-h-[2.75rem]', $look);
        }
        self::assertSame('/courses/products/suggestions?paire=' . $lenor->getPublicId(), $fragment->filter('a[data-suggestion-skip]')->attr('href'));
        $kept = $this->product('milka100');
        self::assertSame([null, 100.0, 'g', 'user'], [$kept->getUnitCount(), $kept->getPackageQuantity(), $kept->getContentUnit(), $kept->getContentSource()]);
        $taken = $this->product('milka2');
        self::assertSame([2.0, 200.0, 'g'], [$taken->getUnitCount(), $taken->getPackageQuantity(), $taken->getContentUnit()], 'L\'autre fiche n\'a pas bouge.');

        // Sans script: le meme envoi revient sur la page, a la hauteur de la paire.
        $this->client->request('POST', $url, ['_token' => $token, 'side' => 'product', 'unitCount' => '2', 'unitQuantity' => '100', 'contentUnit' => 'g']);
        self::assertResponseRedirects('/courses/products/suggestions?paire=' . $milka->getPublicId());
        self::assertStringContainsString('Le contenu de cette fiche n\'a pas changé.', $this->flashes($this->client->followRedirect()));
    }

    public function testFourAnswersAreRecordedAndAnAnsweredPairIsNeverProposedAgain(): void
    {
        $milka = $this->pair('milka2', 'milka100');
        $lenor = $this->pair('lenorC', 'lenorA');
        $nothing = $this->pair('lindt', 'milkaLait');
        $sizes = $this->pair('milkaBig', 'milkaLait');
        $twin = $this->pair('twin', 'bottle');
        // Chaque paire a sa page (« Paire n sur 5 ») et son jeton.
        $tokens = [];
        $confirms = [];
        foreach ([$milka, $lenor, $nothing, $sizes, $twin] as $rank => $suggestion) {
            $crawler = $this->client->request('GET', '/courses/products/suggestions?paire=' . $suggestion->getPublicId());
            self::assertCount(1, $crawler->filter('[data-suggestion]'));
            self::assertSame('Paire ' . ($rank + 1) . ' sur 5', $crawler->filter('#suggestion-' . $suggestion->getPublicId() . ' [data-suggestion-position]')->text());
            $tokens[$suggestion->getPublicId()] = (string) $crawler->filter('#suggestion-' . $suggestion->getPublicId() . ' input[name="_token"]')->first()->attr('value');
            $confirms[] = $crawler->filter('[data-suggestion-confirm]')->count();
        }
        self::assertSame([1, 0, 0, 1, 0], $confirms, 'La confirmation ne vaut que pour deux contenus connus et differents.');
        // Un identifiant inconnu montre la premiere paire en attente.
        self::assertSame($milka->getPublicId(), $this->client->request('GET', '/courses/products/suggestions?paire=inconnue')->filter('[data-suggestion]')->attr('data-suggestion'));
        $token = static fn (CourseProductMergeSuggestion $suggestion): string => $tokens[$suggestion->getPublicId()];
        $answer = function (CourseProductMergeSuggestion $suggestion, string $decision, array $more = []) use ($token): void {
            $this->client->request('POST', '/courses/products/suggestions/' . $suggestion->getPublicId() . '/' . $decision, ['_token' => $token($suggestion)] + $more);
        };
        $active = fn (string $key): bool => !$this->product($key)->isArchived();

        // Jeton faux, reponse inconnue: rien.
        $this->client->request('POST', '/courses/products/suggestions/' . $milka->getPublicId() . '/format', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        $answer($milka, 'merge');
        self::assertResponseStatusCodeSame(404);

        // « Format différent »: les deux articles restent; la page revient sur la paire suivante.
        $answer($milka, 'format');
        self::assertResponseRedirects('/courses/products/suggestions?paire=' . $lenor->getPublicId());
        self::assertStringContainsString('c\'est le même produit en deux formats', $this->flashes($this->client->followRedirect()));
        self::assertSame([CourseProductMergeSuggestion::STATUS_FORMAT], $this->statuses('milka2', 'milka100'));
        self::assertTrue($active('milka2') && $active('milka100'));

        // « Déclinaison différente »: les deux articles restent et sont declinaisons l'un de l'autre, meme sans contenu
        // d'un cote.
        $answer($lenor, 'variant');
        self::assertResponseRedirects('/courses/products/suggestions?paire=' . $nothing->getPublicId());
        self::assertStringContainsString('ce sont deux déclinaisons du même produit', $this->flashes($this->client->followRedirect()));
        self::assertSame([CourseProductMergeSuggestion::STATUS_VARIANT], $this->statuses('lenorC', 'lenorA'));
        self::assertTrue($active('lenorA') && $active('lenorC'));
        // Le service est instancie ici avec les depots du noyau courant.
        $variants = fn (): CourseVariants => new CourseVariants(static::getContainer()->get(CourseProductRepository::class), static::getContainer()->get(CourseProductMergeSuggestionRepository::class), static::getContainer()->get(CourseArticles::class));
        $user = $this->manager()->find(User::class, $this->user->getId());
        $ids = static fn (array $groups): array => array_map(static fn (array $group): array => array_map(static fn (CourseProduct $product): int => (int) $product->getId(), $group), $groups);
        $softener = $this->product('lenorA')->getGroup();
        self::assertSame([[$this->a['lenorA']->getId(), $this->a['lenorC']->getId()]], $ids($variants()->groups($user, $softener)));
        $byType = $variants()->byType($user);
        self::assertSame([[$this->a['lenorA']->getId(), $this->a['lenorC']->getId()]], $ids($byType[$softener->getId()]));
        // Sans reponse: meme marque, meme contenu connu, precisions differentes (les trois compotes; les deux tailles
        // de culottes).
        self::assertSame([[$this->a['deliA']->getId(), $this->a['deliB']->getId(), $this->a['deliC']->getId()]], $ids($byType[$this->product('deliA')->getGroup()->getId()]));
        self::assertSame([[$this->a['babyM']->getId(), $this->a['babyL']->getId()]], $ids($byType[$this->product('babyM')->getGroup()->getId()]));
        self::assertArrayNotHasKey($this->product('milka2')->getGroup()->getId(), $byType, 'Deux formats ne sont pas deux declinaisons.');

        // « Rien à voir ».
        $answer($nothing, 'refuse');
        self::assertStringContainsString('n\'ont rien à voir', $this->flashes($this->client->followRedirect()));
        self::assertSame([CourseProductMergeSuggestion::STATUS_REFUSED], $this->statuses('lindt', 'milkaLait'));

        // « Même article : réunir » avec deux contenus differents: pas sans la confirmation.
        $answer($sizes, 'accept');
        self::assertResponseRedirects('/courses/products/suggestions?paire=' . $sizes->getPublicId());
        self::assertStringContainsString('Les deux fiches n\'ont pas le même contenu (« 300 g » et « 100 g ») : cochez la case de confirmation avant de les réunir. Rien n\'a été changé.', $this->flashes($this->client->followRedirect()));
        self::assertSame([CourseProductMergeSuggestion::STATUS_PENDING], $this->statuses('milkaBig', 'milkaLait'));
        self::assertTrue($active('milkaBig'));
        $answer($sizes, 'accept', ['confirm_contents' => '1']);
        self::assertStringContainsString('Les deux fiches sont réunies', $this->flashes($this->client->followRedirect()));
        self::assertSame([CourseProductMergeSuggestion::STATUS_ACCEPTED], $this->statuses('milkaBig', 'milkaLait'));
        self::assertFalse($active('milkaBig'));
        self::assertSame(100.0, $this->product('milkaLait')->getPackageQuantity(), 'La fiche gardee garde son contenu.');
        // Un contenu connu d'un seul cote: aucune confirmation a donner.
        $answer($twin, 'accept');
        self::assertResponseRedirects('/courses/products/suggestions', null, 'La derniere paire: retour a la page, sans paire a montrer.');
        self::assertSame([CourseProductMergeSuggestion::STATUS_ACCEPTED], $this->statuses('twin', 'bottle'));
        self::assertFalse($active('twin'));

        // Une reponse deja donnee ne se change pas par un second envoi.
        $answer($milka, 'accept', ['confirm_contents' => '1']);
        self::assertStringContainsString('Cette proposition a déjà reçu une réponse. Rien n\'a été changé.', $this->flashes($this->client->followRedirect()));
        self::assertSame([CourseProductMergeSuggestion::STATUS_FORMAT], $this->statuses('milka2', 'milka100'));
        self::assertTrue($active('milka2'));
        $this->client->xmlHttpRequest('POST', '/courses/products/suggestions/' . $milka->getPublicId() . '/content', ['_token' => $token($milka), 'side' => 'target', 'unitQuantity' => '100', 'contentUnit' => 'g']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(100.0, $this->product('milka100')->getUnitCount());

        // Plus rien a examiner; le rangement ne repropose aucune de ces paires.
        self::assertStringContainsString('Aucun rapprochement à examiner.', $this->client->request('GET', '/courses/products/suggestions')->filter('main')->text());
        $user = $this->manager()->find(User::class, $this->user->getId());
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $organizer->organize($user, [[$this->product('milka2'), $this->product('milka100'), 'Même article sous deux libellés.'], [$this->product('lenorA'), $this->product('lenorC'), 'Même article sous deux libellés.']]);
        self::assertSame([CourseProductMergeSuggestion::STATUS_FORMAT], $this->statuses('milka2', 'milka100'));
        self::assertSame([CourseProductMergeSuggestion::STATUS_VARIANT], $this->statuses('lenorC', 'lenorA'));
        self::assertSame([CourseProductMergeSuggestion::STATUS_REFUSED], $this->statuses('lindt', 'milkaLait'));

        // Deux declinaisons dont tout finit par coincider (meme precision, meme contenu, recherche sure des deux cotes)
        // ne sont pas reunies d'office: la reponse enregistree les separe.
        [$one, $two] = [$this->product('lenorA'), $this->product('lenorC')];
        static::getContainer()->get(CourseArticles::class)->setPrecision($two, 'jasmin et rose');
        $two->setPackageQuantity(1.491)->setContentUnit('l');
        $one->markResearched('web', 'high', null);
        $two->markResearched('web', 'high', null);
        $this->manager()->flush();
        $result = static::getContainer()->get(CourseProductOrganizer::class)->organize($user);
        self::assertSame(0, $result['merged']);
        self::assertTrue($active('lenorA') && $active('lenorC'));
    }

    private function pair(string $source, string $target): CourseProductMergeSuggestion
    {
        $suggestion = (new CourseProductMergeSuggestion())->setUser($this->user)->setProduct($this->fixture->articles[$source])->setTarget($this->fixture->articles[$target])
            ->setEncryptedReason($this->encryption->encrypt('Même type de produit et même marque.') ?? '');
        $this->entityManager->persist($suggestion);
        $this->entityManager->flush();

        return $suggestion;
    }

    /** Le gestionnaire du noyau courant: chaque requete du navigateur de test en monte un nouveau. */
    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function product(string $key): CourseProduct
    {
        $product = $this->manager()->find(CourseProduct::class, $this->fixture->articles[$key]->getId());
        $this->manager()->refresh($product);

        return $product;
    }

    private function having(string $status): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM course_product_merge_suggestion WHERE status = ?', [$status]);
    }

    /** @return list<string> statuts des propositions faites pour cette paire, dans un sens ou dans l'autre */
    private function statuses(string $a, string $b): array
    {
        [$one, $two] = [$this->fixture->articles[$a]->getId(), $this->fixture->articles[$b]->getId()];

        return array_map('strval', $this->entityManager->getConnection()->fetchFirstColumn('SELECT status FROM course_product_merge_suggestion WHERE (product_id = ?1 AND target_id = ?2) OR (product_id = ?2 AND target_id = ?1) ORDER BY id', [1 => $one, 2 => $two]));
    }

    private function flashes(Crawler $crawler): string
    {
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);

        return is_array($flashes) ? implode(' ', array_merge(...array_values($flashes))) : '';
    }
}
