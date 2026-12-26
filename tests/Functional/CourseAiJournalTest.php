<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiChange;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseAiChangeRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseShoppingListRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductOrganizer;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Support\Readable;

/**
 * Journal de Claude: renommer ou reunir des types de produit existants attend l'accord de l'utilisateur; le premier nom
 * d'un article et les complements d'une fiche sont faits tout de suite et s'annulent apres coup, la ou la fiche n'a pas
 * ete retouchee; une proposition refusee ne revient pas.
 *
 * Claude est remplace par une reponse connue. Tout est invente.
 */
final class CourseAiJournalTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        FakeOpenServicesHttpClient::$responses = [];
        FakeOpenServicesHttpClient::$requests = [];
        $this->client = static::createClient();
        // Un seul noyau pour tout le test: les services appeles directement et les pages partagent la meme base
        // ouverte.
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testTheTidyPassSortsArticlesIntoBroadTypesAtOnceAndEveryChangeCanBeUndone(): void
    {
        [$user] = $this->fixture('journal');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $small = $this->group($user, 'Coquillettes 500 g');
        $large = $this->group($user, 'Coquillettes Panzani 1 kg');
        $flour = $this->group($user, 'Farine T55 1 kg');
        // Deux saisies manuelles: un type nomme a la main, un article range a la main.
        $rice = $this->group($user, 'Riz')->setNameByUser(true);
        $salt = $this->group($user, 'Sel');
        $a = $this->product($user, 'COQUILLETTES 500G', $salty, $small)->setPackageQuantity(500)->setContentUnit('g');
        $b = $this->product($user, 'PANZANI COQUIL.', $salty, $large);
        $c = $this->product($user, 'RIZ LONG', $salty, $rice);
        $d = $this->product($user, 'SEL FIN', $salty, $salt)->setGroupByUser(true);
        $e = $this->product($user, 'COQ BIO', $salty, null);
        $f = $this->product($user, 'FARINE T55', $salty, $flour);
        $this->receipt($user, $lidl, '2026-10-03', [['COQUILLETTES 500G', $a, 0.89], ['PANZANI COQUIL.', $b, 2.10], ['COQ BIO', $e, 1.50], ['RIZ LONG', $c, 1.20], ['SEL FIN', $d, 0.45], ['FARINE T55', $f, 0.95]]);
        // Une ligne de liste ne doit pas se perdre quand son type est vide de ses articles.
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($large)->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            self::assertSame('record_catalogue', $tool);
            $articles = json_decode(substr($instruction, (int) strpos($instruction, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);
            // Type, precision, marque, contenu, unite, nombre, confiance.
            $answers = [
                'COQUILLETTES 500G' => ['Coquillettes', null, null, 500, 'g', null, 'high'],
                'PANZANI COQUIL.' => ['coquillettes', null, 'Panzani', 1, 'kg', null, 'high'],
                'COQ BIO' => ['Coquillettes', 'bio', null, null, null, null, 'low'],
                // La reponse sort ces deux articles de leur type: la saisie manuelle les exclut de ce changement.
                'RIZ LONG' => ['Riz long', 'long', null, 1, 'kg', null, 'medium'],
                'SEL FIN' => ['Sel fin', null, null, null, null, null, 'low'],
                'FARINE T55' => ['Farine', 'T55', null, 1, 'kg', null, 'high'],
            ];
            $rows = [];
            foreach ($articles as $article) {
                [$type, $precision, $brand, $quantity, $unit, $count, $confidence] = $answers[$article['label']];
                $rows[] = ['id' => $article['id'], 'type' => $type, 'precision' => $precision, 'brand' => $brand, 'content_quantity' => $quantity, 'content_unit' => $unit, 'unit_count' => $count, 'confidence' => $confidence];
            }
            $type = static fn (string $name, string $sub = 'Pâtes, Riz & Féculents'): array => ['name' => $name, 'subcategory' => $sub, 'compare_unit' => 'kg', 'unit_label' => null];

            return ['types' => [$type('Coquillettes'), $type('Riz long'), $type('Sel fin', 'Huiles, Vinaigres & Épices'), $type('Farine')], 'articles' => $rows];
        };
        $tidier = static::getContainer()->get(CourseCatalogueTidier::class);
        $summary = $tidier->tidy($user);
        self::assertSame([], $tidier->errors());
        // Deux articles changent de type, un article sans type en recoit un, un type entier est renomme.
        self::assertSame([2, 1, 1, 0], [$summary['moved'], $summary['named'], $summary['renamed'], $summary['awaiting']]);
        self::assertSame([3, 1, 2], [$summary['precisions'], $summary['brands'], $summary['contents']]);
        // La demande signale a Claude les saisies manuelles (« fixed »).
        $sent = FakeProductAiClient::$asked[0]['instruction'];
        self::assertStringContainsString('"label":"RIZ LONG","type":"Riz","fixed":true', $sent);
        self::assertStringContainsString('"label":"SEL FIN","type":"Sel","fixed":true', $sent);
        self::assertStringNotContainsString('"label":"PANZANI COQUIL.","type":"Coquillettes Panzani 1 kg","fixed"', $sent);

        $journal = static::getContainer()->get(CourseAiJournal::class);
        $products = static::getContainer()->get(CourseProductRepository::class);
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        $articles = static::getContainer()->get(\App\Service\Course\CourseArticles::class);
        $name = fn (?CourseProductGroup $group): ?string => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null;
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);

        // Les trois coquillettes sont un seul type, compare au kilo; la farine a garde son type, renomme.
        $typeOf = fn (CourseProduct $product): ?string => $name($products->find($product->getId())->getGroup());
        self::assertSame(['Coquillettes', 'Coquillettes', 'Coquillettes', 'Farine'], [$typeOf($a), $typeOf($b), $typeOf($e), $typeOf($f)]);
        self::assertSame($flour->getId(), $products->find($f->getId())->getGroup()->getId());
        self::assertSame('kg', $products->find($a->getId())->getGroup()->getCompareUnit());
        // Les saisies manuelles sont inchangees.
        self::assertSame(['Riz', 'Sel'], [$typeOf($c), $typeOf($d)]);
        // Precision, marque, contenu sur et sous-categorie sont poses; un contenu moins sur est seulement propose.
        $pasta = $products->find($b->getId());
        self::assertSame([1.0, 'kg', 'claude', 'Pâtes, Riz & Féculents', 'Panzani'], [$pasta->getPackageQuantity(), $pasta->getContentUnit(), $pasta->getContentSource(), $pasta->getSubcategory()?->getName(), $articles->brand($pasta)]);
        self::assertSame(['bio', false], [$articles->precision($products->find($e->getId())), $products->find($e->getId())->isPrecisionByUser()]);
        $riceProduct = $products->find($c->getId());
        self::assertSame([null, 'long'], [$riceProduct->getPackageQuantity(), $articles->precision($riceProduct)]);
        self::assertNotNull($riceProduct->getProposedContent());
        // Les types vides sont archives; la ligne de liste designe le type garde.
        self::assertTrue($groups->find($small->getId())->isArchived());
        self::assertTrue($groups->find($large->getId())->isArchived());
        $kept = $this->entityManager->getRepository(CourseShoppingList::class)->find($list->getId());
        self::assertSame('Coquillettes', $name($kept->getItems()->first()->getGroup()));
        // Rien n'attend: tout est fait, et tout est au journal.
        self::assertSame(0, $journal->pendingCount($user));
        $done = $this->changes($journal->history($user));
        $kinds = array_count_values(array_column($done, 'kind'));
        self::assertSame([2, 1, 1], [$kinds['move'], $kinds['name'], $kinds['rename']]);
        $texts = implode(' | ', array_column($done, 'text'));
        self::assertStringContainsString('L\'article « PANZANI COQUIL. » est passé du type de produit « Coquillettes Panzani 1 kg » au type « Coquillettes »', $texts);
        self::assertStringContainsString('Le type de produit « Farine T55 1 kg » s\'appelle maintenant « Farine »', $texts);
        self::assertStringContainsString('« COQ BIO » a reçu le type de produit « Coquillettes »', $texts);

        // Annuler: un deplacement, le renommage, et la precision posee sur un article.
        $this->client->loginUser($user);

        // Le journal se lit par nature de changement et se cherche sans tenir compte des accents ni de la casse.
        $page = $this->client->request('GET', '/courses/journal', ['kind' => 'types']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Farine T55 1 kg', $page->filter('[data-live-region="journal"]')->text());
        self::assertStringNotContainsString('PANZANI COQUIL.', $page->filter('[data-live-region="journal"]')->text());
        self::assertStringContainsString('Types renommés ou réunis 1', $page->filter('nav[aria-label="Nature des changements"]')->text());
        $page = $this->client->request('GET', '/courses/journal', ['kind' => 'articles', 'q' => 'panzani coquil']);
        self::assertStringContainsString('1 changement pour « panzani coquil » dans « Articles changés de type »', $page->filter('[data-live-region="journal"]')->text());
        self::assertStringContainsString('Aucun changement ne répond', $this->client->request('GET', '/courses/journal', ['q' => 'introuvable'])->filter('[data-live-region="journal"]')->text());
        // Annuler depuis une vue filtree y ramene.
        $token = $page->filter('form input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/courses/journal/decide', ['_token' => $token, 'action' => 'undo', 'ids' => [], 'kind' => 'articles', 'q' => 'panzani']);
        self::assertResponseRedirects('/courses/journal?kind=articles&q=panzani');
        $moved = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'move' && str_contains($change['text'], 'PANZANI')))[0];
        $renamed = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'rename'))[0];
        $fill = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'fill' && str_contains($change['text'], 'COQ BIO')))[0];
        self::assertContains('précision : rien → bio', $fill['details']);
        self::assertStringContainsString('3 changements annulés', $this->decide('undo', [$moved['id'], $renamed['id'], $fill['id']]));
        $this->entityManager->clear();
        self::assertSame(['Coquillettes Panzani 1 kg', 'Farine T55 1 kg', 'Coquillettes'], [$typeOf($b), $typeOf($f), $typeOf($e)]);
        self::assertFalse($groups->find($large->getId())->isArchived());
        self::assertNull($articles->precision($products->find($e->getId())));
        // La ligne de la liste de courses, qui avait suivi l'article vers « Coquillettes », revient a son type d'avant.
        self::assertSame($large->getId(), $this->entityManager->getRepository(CourseShoppingListItem::class)->findOneBy([])?->getGroup()?->getId());

        // Annuler vaut « ne plus le refaire »: un nouveau rangement ne redeplace pas l'article, ne renomme pas le type
        // et ne repose pas la precision. Une precision saisie a la main n'est pas remplacee non plus.
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);
        $articles->setPrecision($products->find($a->getId()), 'petites');
        $this->entityManager->flush();
        FakeProductAiClient::$asked = [];
        $again = static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user);
        self::assertSame([0, 0, 0], [$again['moved'], $again['named'], $again['renamed']]);
        $sent = FakeProductAiClient::$asked[0]['instruction'];
        self::assertStringContainsString('"label":"PANZANI COQUIL.","type":"Coquillettes Panzani 1 kg","fixed":true', $sent);
        self::assertStringContainsString('"label":"FARINE T55","type":"Farine T55 1 kg","fixed":true', $sent);
        $this->entityManager->clear();
        self::assertSame(['Coquillettes Panzani 1 kg', 'Farine T55 1 kg'], [$typeOf($b), $typeOf($f)]);
        self::assertNull($articles->precision($products->find($e->getId())));
        self::assertSame(['petites', true], [$articles->precision($products->find($a->getId())), $products->find($a->getId())->isPrecisionByUser()]);
    }

    public function testADryRunWritesNothingAndACachedAnswerIsNotPaidTwice(): void
    {
        [$user] = $this->fixture('essai');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $a = $this->product($user, 'PANZANI COQUIL.', $salty, $this->group($user, 'Coquillettes Panzani 1 kg'));
        $this->receipt($user, $lidl, '2026-10-03', [['PANZANI COQUIL.', $a, 2.10]]);
        $this->entityManager->flush();
        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            $articles = json_decode(substr($instruction, (int) strpos($instruction, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);

            return ['types' => [['name' => 'Coquillettes', 'subcategory' => 'Pâtes, Riz & Féculents', 'compare_unit' => 'kg', 'unit_label' => null]],
                'articles' => [['id' => $articles[0]['id'], 'type' => 'Coquillettes', 'precision' => null, 'brand' => 'Panzani', 'content_quantity' => 1, 'content_unit' => 'kg', 'unit_count' => null, 'confidence' => 'high']]];
        };
        static::getContainer()->get(\App\Service\Course\CourseSubcategorySeeder::class)->seed($user);
        $cache = sys_get_temp_dir() . '/maisonnee-tidy-' . bin2hex(random_bytes(4));
        $lines = [];
        $say = static function (string $line) use (&$lines): void {
            $lines[] = trim($line);
        };
        $tidier = static::getContainer()->get(CourseCatalogueTidier::class);
        $dry = $tidier->tidy($user, null, null, $say, false, false, true, $cache);
        self::assertSame([1, 0, 0, 0], [$dry['calls'], $dry['cached'], $dry['renamed'], $dry['contents']]);
        self::assertContains('- PANZANI COQUIL. | marque : Panzani | précision : — | contenu : 1 kg (high) | avant : Coquillettes Panzani 1 kg', $lines);
        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        self::assertSame('Coquillettes Panzani 1 kg', $this->encryption->decrypt($products->find($a->getId())->getGroup()->getEncryptedName()));
        self::assertNull($products->find($a->getId())->getPackageQuantity());

        // La meme demande, pour de bon: la reponse gardee sert, rien n'est redemande a Claude.
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'essai']);
        $real = static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user, null, null, null, false, false, false, $cache);
        self::assertSame([0, 1, 1, 1, 0.0], [$real['calls'], $real['cached'], $real['renamed'], $real['contents'], $real['cost']]);
        self::assertCount(1, FakeProductAiClient::$asked);
        $this->entityManager->clear();
        self::assertSame('Coquillettes', $this->encryption->decrypt($products->find($a->getId())->getGroup()->getEncryptedName()));
        self::assertSame(1.0, $products->find($a->getId())->getPackageQuantity());
        array_map('unlink', glob($cache . '/*.json') ?: []);
        rmdir($cache);
    }

    public function testALargeFamilyIsSentInSeveralRequestsThatShareTheirTypes(): void
    {
        [$user] = $this->fixture('grande');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        for ($i = 1; $i <= 62; ++$i) {
            $this->product($user, 'ARTICLE ' . $i, $salty, null);
        }
        $this->entityManager->flush();
        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            $articles = json_decode(substr($instruction, (int) strpos($instruction, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);

            return ['types' => [['name' => 'Truc', 'subcategory' => 'Divers', 'compare_unit' => 'kg', 'unit_label' => null, 'better_family' => null]],
                'articles' => array_map(static fn (array $article): array => ['id' => $article['id'], 'type' => 'Truc', 'precision' => null, 'brand' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'confidence' => 'low'], $articles)];
        };
        $summary = static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user);
        self::assertSame([2, 1, 62, 62], [$summary['calls'], $summary['families'], $summary['articles'], $summary['named']]);
        self::assertCount(2, FakeProductAiClient::$asked);
        self::assertStringNotContainsString('several requests', FakeProductAiClient::$asked[0]['instruction']);
        self::assertStringContainsString('several requests', FakeProductAiClient::$asked[1]['instruction']);
        self::assertStringContainsString('[{"name":"Truc","unit":"kg"}]', FakeProductAiClient::$asked[1]['instruction']);
        self::assertSame(31, substr_count(FakeProductAiClient::$asked[0]['instruction'], '"label":"ARTICLE '));
        self::assertCount(1, static::getContainer()->get(CourseProductGroupRepository::class)->findActiveForUser($user));
        // Les deux demandes de la famille commencent pareil, listes comprises: la seconde les relit dans le cache.
        self::assertStringStartsWith('Family: Épicerie salée', FakeProductAiClient::$asked[0]['stable']);
        self::assertSame(FakeProductAiClient::$asked[0]['prefix'], FakeProductAiClient::$asked[1]['prefix']);
    }

    /**
     * Outil et consignes identiques d'une famille a l'autre (cache); une sous-categorie d'une autre famille vaut
     * « Divers ».
     */
    public function testTwoFamiliesShareTheStartOfTheirRequests(): void
    {
        [$user] = $this->fixture('deux');
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        $milk = $this->product($user, 'ST YORRE', Readable::one($categories, 'name', 'Boissons', ['user' => $user]), null);
        $this->product($user, 'COUCHES', Readable::one($categories, 'name', 'Bébé', ['user' => $user]), null);
        $this->entityManager->flush();
        FakeProductAiClient::$asker = static fn (string $tool, string $instruction): array => str_contains($instruction, 'ST YORRE')
            ? ['types' => [['name' => 'Eau gazeuse', 'subcategory' => 'Pâtes, Riz & Céréales', 'compare_unit' => 'l', 'unit_label' => null]],
                'articles' => [['id' => 'a1', 'type' => 'Eau gazeuse', 'precision' => null, 'brand' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'confidence' => 'low']]]
            : ['types' => [], 'articles' => []];
        static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user, ['Boissons', 'Bébé'], null, null, true);
        self::assertCount(2, FakeProductAiClient::$asked);
        self::assertSame(['', ''], array_column(FakeProductAiClient::$asked, 'stable'));
        self::assertSame(FakeProductAiClient::$asked[0]['prefix'], FakeProductAiClient::$asked[1]['prefix']);
        self::assertSame('Divers', $this->entityManager->find(CourseProduct::class, $milk->getId())->getSubcategory()?->getName());
    }

    public function testUndoingAMoveGivesBackTheFamilyTheListLinesAndThePicture(): void
    {
        [$user] = $this->fixture('retour');
        $categories = static::getContainer()->get(CourseCategoryRepository::class);
        $salty = Readable::one($categories, 'name', 'Épicerie salée', ['user' => $user]);
        $sweet = Readable::one($categories, 'name', 'Épicerie sucrée', ['user' => $user]);
        $old = $this->group($user, 'Biscottes complètes')->setPictureRef('photo-biscottes.jpg');
        $target = $this->group($user, 'Biscottes');
        $x = $this->product($user, 'BISCOTTES COMPL.', $salty, $old)->setCategoryByUser(true);
        $this->product($user, 'BISCOTTES 36', $sweet, $target);
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($old)->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        // Le rangement deplace l'article: il prend la famille de son nouveau type, et la ligne de liste et la photo
        // suivent.
        $journal = static::getContainer()->get(CourseAiJournal::class);
        $journal->begin('tidy');
        $state = $journal->beforeMove($x);
        static::getContainer()->get(CourseProductOrganizer::class)->assign($user, $x, 'Biscottes', true);
        $journal->moved($user, $x, $old, $target, false, $state);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        $item = fn (): CourseShoppingListItem => $this->entityManager->getRepository(CourseShoppingListItem::class)->findOneBy([]);
        self::assertSame(['Épicerie sucrée', $target->getId(), true, 'photo-biscottes.jpg'], [$products->find($x->getId())->getCategory()?->getName(), $item()->getGroup()?->getId(), $groups->find($old->getId())->isArchived(), $groups->find($target->getId())->getPictureRef()]);

        // Annuler rend tout: le type, la famille choisie a la main, la ligne de liste et la photo.
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'retour']);
        $this->client->loginUser($user);
        $move = array_values(array_filter($this->changes($journal->history($user)), static fn (array $change): bool => $change['kind'] === 'move'))[0];
        self::assertStringContainsString('annulé', $this->decide('undo', [$move['id']]));
        $this->entityManager->clear();
        $back = $products->find($x->getId());
        self::assertSame([$old->getId(), 'Épicerie salée', true], [$back->getGroup()?->getId(), $back->getCategory()?->getName(), $back->isCategoryByUser()]);
        self::assertSame([$old->getId(), false, 'photo-biscottes.jpg', null], [$item()->getGroup()?->getId(), $groups->find($old->getId())->isArchived(), $groups->find($old->getId())->getPictureRef(), $groups->find($target->getId())->getPictureRef()]);
    }

    public function testAJoinMovesEverythingAndComesBackAndOnlyTheOwnerDecides(): void
    {
        [$user] = $this->fixture('reunion');
        [$stranger] = $this->fixture('voisin');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        $small = $this->group($user, 'Coquillettes');
        $large = $this->group($user, 'Coquillettes Panzani 1 kg')->setPictureRef('photo-de-la-grande.jpg');
        $rice = $this->group($user, 'Riz');
        $a = $this->product($user, 'COQUILLETTES 500G', $salty, $small);
        $b = $this->product($user, 'PANZANI COQUIL.', $salty, $large);
        $c = $this->product($user, 'RIZ LONG', $salty, $rice);
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($large)->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        $journal = static::getContainer()->get(CourseAiJournal::class);
        // Claude ne propose ni renommage ni reunion de types: les propositions de ce genre gardees en base se decident
        // encore.
        $write = fn (array $state): string => (string) $this->encryption->encrypt(json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $batch = \App\Service\UlidGenerator::generate();
        foreach ([
            [CourseAiJournal::KIND_JOIN, $large, 'Coquillettes Panzani 1 kg', ['group' => $small->getPublicId(), 'name' => 'Coquillettes', 'signature' => 'join|a']],
            [CourseAiJournal::KIND_RENAME, $rice, 'Riz', ['name' => 'Riz long grain', 'signature' => 'rename|b']],
        ] as [$kind, $type, $before, $after]) {
            $this->entityManager->persist((new CourseAiChange())->setUser($user)->setBatchId($batch)->setKind($kind)->setStatus(CourseAiChange::STATUS_PROPOSED)
                ->setEncryptedBefore($write(['group' => $type->getPublicId(), 'name' => $before]))->setEncryptedAfter($write($after + ['origin' => CourseAiJournal::ORIGIN_TIDY])));
        }
        $this->entityManager->flush();
        $ids = array_column($this->changes($journal->pending($user)), 'id', 'kind');
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        $products = static::getContainer()->get(CourseProductRepository::class);
        $lists = static::getContainer()->get(CourseShoppingListRepository::class);
        $name = fn (?CourseProductGroup $group): ?string => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null;

        // Un autre compte ne decide rien, et ne voit rien.
        $this->client->loginUser($stranger);
        $page = $this->client->request('GET', '/courses/journal');
        self::assertStringNotContainsString('Coquillettes', $page->filter('body')->text());
        $this->client->request('POST', '/courses/journal/decide', ['_token' => 'faux', 'action' => 'accept', 'ids' => [$ids['join']]]);
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($user);
        $token = $this->client->request('GET', '/courses/journal')->filter('form input[name="_token"]')->first()->attr('value');
        $this->client->loginUser($stranger);
        $this->client->request('POST', '/courses/journal/decide', ['_token' => $token, 'action' => 'accept', 'ids' => [$ids['join']]]);
        $this->entityManager->clear();
        self::assertSame(CourseAiChange::STATUS_PROPOSED, static::getContainer()->get(CourseAiChangeRepository::class)->findOneBy(['publicId' => $ids['join']])->getStatus());
        self::assertFalse($groups->find($large->getId())->isArchived());

        // Le nom vise par le renommage a change entre-temps (corrige a la main): la proposition tombe.
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'reunion']);
        static::getContainer()->get(CourseProductOrganizer::class)->rename($groups->find($rice->getId()), 'Riz long');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        // Tout le lot d'un geste: la reunion se fait, le renommage perime est retire.
        $said = $this->decide('accept', [], $this->changes(static::getContainer()->get(CourseAiJournal::class)->pending($user))[0]['batch']);
        self::assertStringContainsString('1 changement accepté', $said);
        self::assertStringContainsString('n\'avait plus cours', $said);
        $this->entityManager->clear();
        self::assertNull(static::getContainer()->get(CourseAiChangeRepository::class)->findOneBy(['publicId' => $ids['rename']]));
        self::assertSame('Riz long', $name($groups->find($rice->getId())));
        self::assertTrue($groups->find($large->getId())->isArchived());
        self::assertSame(['Coquillettes', 'Coquillettes'], [$name($products->find($a->getId())->getGroup()), $name($products->find($b->getId())->getGroup())]);
        self::assertSame('Coquillettes', $name($lists->find($list->getId())->getItems()->first()->getGroup()));
        self::assertSame('photo-de-la-grande.jpg', $groups->find($small->getId())->getPictureRef());

        // Annuler la reunion: le nom revient, avec son article, sa ligne de liste et sa photo.
        self::assertStringContainsString('1 changement annulé', $this->decide('undo', [$ids['join']]));
        $this->entityManager->clear();
        self::assertFalse($groups->find($large->getId())->isArchived());
        self::assertSame(['Coquillettes', 'Coquillettes Panzani 1 kg'], [$name($products->find($a->getId())->getGroup()), $name($products->find($b->getId())->getGroup())]);
        self::assertSame('Coquillettes Panzani 1 kg', $name($lists->find($list->getId())->getItems()->first()->getGroup()));
        self::assertSame([null, 'photo-de-la-grande.jpg'], [$groups->find($small->getId())->getPictureRef(), $groups->find($large->getId())->getPictureRef()]);
        self::assertNotNull($c->getId());
    }

    public function testTheProductSearchNamesAtOnceButAsksBeforeMovingAnArticleThatHasAName(): void
    {
        [$user] = $this->fixture('recherche');
        $other = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Autres', ['user' => $user]);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $milkGroup = $this->group($user, 'Lait');
        $fresh = $this->product($user, 'LAIT 1/2 ECR MILBONA 1L', $other, null);
        $known = $this->product($user, 'K.Fettarme Milch', $other, $milkGroup);
        $this->receipt($user, $lidl, '2026-09-20', [['LAIT 1/2 ECR MILBONA 1L', $fresh, 1.15], ['K.Fettarme Milch', $known, 0.95]]);
        $this->entityManager->flush();

        FakeProductAiClient::$responder = static function (string $instruction): array {
            preg_match_all('/"id": "(p\d+)",\s+"labels": \[\s+\{\s+"label": "([^"]+)"/', $instruction, $found, PREG_SET_ORDER);
            $brands = ['LAIT 1/2 ECR MILBONA 1L' => 'Milbona', 'K.Fettarme Milch' => 'K-Classic'];
            $rows = [];
            foreach ($found as [, $id, $label]) {
                $rows[] = ['id' => $id, 'product_type' => 'Lait demi-écrémé 1 L', 'precision' => null, 'brand' => $brands[$label], 'content_quantity' => 1, 'content_unit' => 'l', 'category' => 'Boissons', 'barcode' => null, 'photo_barcode' => null, 'source' => 'knowledge', 'source_url' => null, 'confidence' => 'high'];
            }

            return ['products' => $rows];
        };
        $summary = static::getContainer()->get(CourseProductResearcher::class)->research($user, [$fresh, $known]);
        self::assertSame(2, $summary['products']);

        $journal = static::getContainer()->get(CourseAiJournal::class);
        $products = static::getContainer()->get(CourseProductRepository::class);
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        $name = fn (?CourseProductGroup $group): ?string => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null;
        $brand = fn (CourseProduct $product): ?string => $product->getEncryptedBrand() !== null ? $this->encryption->decrypt($product->getEncryptedBrand()) : null;
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'recherche']);

        // L'article sans nom a recu le sien; celui qui en avait un le garde, et la question est posee.
        self::assertSame(['Lait demi-écrémé 1 L', 'Lait'], [$name($products->find($fresh->getId())->getGroup()), $name($products->find($known->getId())->getGroup())]);
        self::assertSame(['Milbona', 'K-Classic'], [$brand($products->find($fresh->getId())), $brand($products->find($known->getId()))]);
        $pending = $this->changes($journal->pending($user));
        self::assertSame(['Rattacher l\'article « K.Fettarme Milch » au type de produit « Lait demi-écrémé 1 L » (aujourd\'hui : « Lait »)'], array_column($pending, 'text'));
        self::assertSame('research', $pending[0]['origin']);
        $done = $this->changes($journal->history($user));
        self::assertEqualsCanonicalizing(['name', 'fill', 'fill'], array_column($done, 'kind'));
        $fill = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'fill' && str_contains($change['text'], 'MILBONA')))[0];
        self::assertContains('marque : rien → Milbona', $fill['details']);
        self::assertContains('famille : Autres → Boissons (ne s\'annule pas ici : elle se change dans la fiche)', $fill['details']);

        // Accepter: l'article change de nom usuel; l'ancien nom, vide, est archive.
        $this->client->loginUser($user);
        self::assertStringContainsString('1 changement accepté', $this->decide('accept', [$pending[0]['id']]));
        $this->entityManager->clear();
        self::assertSame('Lait demi-écrémé 1 L', $name($products->find($known->getId())->getGroup()));
        self::assertTrue($groups->find($milkGroup->getId())->isArchived());

        // Annuler: il retrouve son ancien nom, remis en service.
        self::assertStringContainsString('1 changement annulé', $this->decide('undo', [$pending[0]['id']]));
        $this->entityManager->clear();
        self::assertSame('Lait', $name($products->find($known->getId())->getGroup()));
        self::assertFalse($groups->find($milkGroup->getId())->isArchived());

        // Annuler le premier nom: le nom cree pour cet article, que plus rien ne porte, disparait avec lui.
        $named = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'name'))[0];
        $created = $products->find($fresh->getId())->getGroup();
        self::assertStringContainsString('1 changement annulé', $this->decide('undo', [$named['id']]));
        $this->entityManager->clear();
        self::assertNull($products->find($fresh->getId())->getGroup());
        self::assertTrue($groups->find($created->getId())->isArchived());

        // Annuler le complement: la marque et la contenance repartent, la famille reste (elle ne s'annule pas ici).
        self::assertStringContainsString('1 changement annulé', $this->decide('undo', [$fill['id']]));
        $this->entityManager->clear();
        $back = $products->find($fresh->getId());
        self::assertSame([null, null, 'Boissons'], [$brand($back), $back->getPackageQuantity(), $back->getCategory()?->getName()]);
    }

    /**
     * @param list<array{changes: list<array<string, mixed>>, batch: string}> $batches
     *
     * @return list<array<string, mixed>>
     */
    private function changes(array $batches): array
    {
        $changes = [];
        foreach ($batches as $batch) {
            foreach ($batch['changes'] as $change) {
                $changes[] = $change + ['batch' => $batch['batch']];
            }
        }

        return $changes;
    }

    /**
     * Un changement dont l'article ou le type n'est plus en service ne s'annule plus: rien n'est ecrit, et l'ecran le
     * dit.
     */
    public function testAChangeOnAnArchivedOrMergedArticleIsNeverUndone(): void
    {
        [$user] = $this->fixture('archives');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        $old = $this->group($user, 'Biscottes complètes');
        $target = $this->group($user, 'Biscottes');
        [$moved, $named, $filled, $kept] = array_map(fn (string $name): CourseProduct => $this->product($user, $name, $salty, $target), ['BISCOTTES COMPL.', 'BISCOTTES NOMMEES', 'BISCOTTES PLEINES', 'BISCOTTES 36']);
        $moved->setGroup($old);
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $list->addItem((new CourseShoppingListItem())->setGroup($old)->setDesiredQuantity(1)->setUnit('piece'));
        $this->entityManager->persist($list);
        $this->entityManager->flush();
        $journal = static::getContainer()->get(CourseAiJournal::class);
        $journal->begin('tidy');
        $state = $journal->beforeMove($moved);
        static::getContainer()->get(CourseProductOrganizer::class)->assign($user, $moved, 'Biscottes', true);
        $journal->moved($user, $moved, $old, $target, false, $state);
        $snapshot = $journal->snapshot($filled);
        $filled->setPackageQuantity(300)->setContentUnit('g')->setContentSource('claude');
        $journal->filled($user, $filled, $snapshot);
        $write = fn (array $values): string => (string) $this->encryption->encrypt(json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $change = fn (string $kind, ?CourseProduct $product, array $before, array $after, string $status = CourseAiChange::STATUS_APPLIED): CourseAiChange => (new CourseAiChange())->setUser($user)->setBatchId(\App\Service\UlidGenerator::generate())->setKind($kind)->setProduct($product)->setStatus($status)->setEncryptedBefore($write($before))->setEncryptedAfter($write($after + ['origin' => CourseAiJournal::ORIGIN_TIDY]));
        // Une reunion de types dont le type garde a ete archive ensuite, et une dont le seul article recu l'a ete.
        [$first, $second, $empty] = [$this->group($user, 'Pain grillé'), $this->group($user, 'Pain toasté'), $this->group($user, 'Pain sec')];
        $first->archive();
        $second->archive();
        $empty->archive();
        $rows = [
            $change(CourseAiJournal::KIND_NAME, $named, ['group' => null, 'name' => null], ['group' => $target->getPublicId(), 'name' => 'Biscottes', 'created' => false]),
            $change(CourseAiJournal::KIND_JOIN, null, ['group' => $first->getPublicId(), 'name' => 'Pain grillé', 'into' => $second->getPublicId(), 'products' => [], 'items' => [], 'observations' => []], ['group' => $second->getPublicId(), 'name' => 'Pain toasté']),
            $change(CourseAiJournal::KIND_JOIN, null, ['group' => $empty->getPublicId(), 'name' => 'Pain sec', 'into' => $target->getPublicId(), 'products' => [$moved->getPublicId()], 'items' => [], 'observations' => []], ['group' => $target->getPublicId(), 'name' => 'Biscottes']),
            $change(CourseAiJournal::KIND_UNIT, null, ['group' => $second->getPublicId(), 'name' => 'Pain toasté', 'unit' => null, 'label' => null], ['unit' => null, 'label' => null]),
        ];
        $proposal = $change(CourseAiJournal::KIND_MOVE, $named, ['group' => $target->getPublicId(), 'name' => 'Biscottes'], ['name' => 'Pain de mie', 'signature' => 'move|z'], CourseAiChange::STATUS_PROPOSED);
        foreach ([...$rows, $proposal] as $row) {
            $this->entityManager->persist($row);
        }
        $this->entityManager->flush();
        $manager = static::getContainer()->get(\App\Service\Course\CourseProductManager::class);
        foreach ([$moved, $named, $filled] as $article) {
            $manager->merge($user, $article, $kept);
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'archives']);
        $this->client->loginUser($user);

        $changes = $this->changes(static::getContainer()->get(CourseAiJournal::class)->history($user));
        self::assertEqualsCanonicalizing(['move', 'fill', 'name', 'join', 'join', 'unit'], array_column($changes, 'kind'));
        self::assertSame([], array_keys(array_filter(array_column($changes, 'canUndo'))), 'Aucune case a cocher.');
        self::assertStringContainsString('ne s\'annule plus : l\'article ou le type de produit a été archivé ou réuni à un autre depuis', $this->client->request('GET', '/courses/journal')->filter('main')->text());
        $said = $this->decide('undo', array_column($changes, 'id'));
        self::assertStringContainsString('6 changements n\'ont pas été annulés : les articles ou les types de produit ont été archivés ou réunis à d\'autres depuis.', $said);
        self::assertStringContainsString('n\'avait plus cours', $this->decide('accept', [$proposal->getPublicId()]));

        $this->entityManager->clear();
        $names = array_map(fn (CourseProductGroup $group): string => (string) $this->encryption->decrypt($group->getEncryptedName()), static::getContainer()->get(CourseProductGroupRepository::class)->findActiveForUser($this->entityManager->getRepository(User::class)->findOneBy(['username' => 'archives'])));
        self::assertSame(['Biscottes'], $names, 'Aucun type vide n\'est remis en service.');
        self::assertSame($target->getId(), $this->entityManager->getRepository(CourseShoppingListItem::class)->findOneBy([])->getGroup()?->getId());
        self::assertSame(300.0, $this->entityManager->find(CourseProduct::class, $filled->getId())->getPackageQuantity());
        self::assertSame(array_fill(0, 6, CourseAiChange::STATUS_APPLIED), array_map(static fn (CourseAiChange $one): string => $one->getStatus(), $this->entityManager->getRepository(CourseAiChange::class)->findBy([], ['id' => 'ASC'])));
    }

    /**
     * Decide depuis l'ecran du journal; rend les messages affiches ensuite.
     *
     * @param list<string> $ids
     */
    private function decide(string $action, array $ids, string $batch = ''): string
    {
        $token = $this->client->request('GET', '/courses/journal')->filter('form input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/courses/journal/decide', ['_token' => $token, 'action' => $action, 'ids' => $ids, 'batch' => $batch]);
        self::assertResponseRedirects('/courses/journal');

        $flashes = json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true);

        return implode(' | ', array_merge(...array_values(is_array($flashes) ? $flashes : []) ?: [[]]));
    }

    /** Tout ce que le rangement envoie est dit sur la page de confidentialite. */
    public function testThePrivacyPageSaysWhatTheTidyPassSends(): void
    {
        [$user] = $this->fixture('envoi');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        $secret = fn (string $text): ?string => $this->encryption->encrypt($text);
        $rice = $this->product($user, 'RIZ', $salty, $this->group($user, 'Riz'))->setGroupByUser(true)->setPackageQuantity(1)->setContentUnit('kg')->setEncryptedBrand($secret('Marque'))->setEncryptedPrecision($secret('long'));
        $this->receipt($user, $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR'), '2026-10-03', [['RIZ LONG', $rice, 1.0]]);
        $this->entityManager->flush();
        $sent = '';
        FakeProductAiClient::$asker = static function (string $tool, string $instruction) use (&$sent): array {
            $sent = $instruction;

            return ['types' => [], 'articles' => []];
        };
        static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user);
        $words = [
            'label' => 'nom dans votre catalogue', 'other_labels' => 'libellés de ticket', 'type' => 'type de produit', 'fixed' => 'réglé par vous', 'brand' => 'marque', 'precision' => 'précision',
            'content' => 'contenu du paquet', 'sold_by' => 'vente à la pièce, au poids ou au volume', 'price' => 'dernier prix', 'chain' => 'enseigne', 'country' => 'pays',
        ];
        self::assertEqualsCanonicalizing(['id', ...array_keys($words)], array_keys(json_decode(substr($sent, (int) strpos($sent, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR)[0]));
        $page = $this->client->request('GET', '/privacy-policy')->filter('#services')->text();
        foreach ([...$words, 'sous-catégories', 'types de produit', 'unité de comparaison'] as $word) {
            self::assertStringContainsString($word, $page);
        }
    }

    /**
     * Deux types qui echangent leurs noms: le type vide par le premier echange n'est plus propose au second, et chaque
     * article finit sous un type en service. L'annulation rend les deux types de depart.
     */
    public function testTwoTypesMaySwapTheirNames(): void
    {
        [$user] = $this->fixture('echange');
        $salty = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        $rice = $this->group($user, 'Riz');
        $pasta = $this->group($user, 'Pâtes');
        $a = $this->product($user, 'ARTICLE A', $salty, $rice);
        $b = $this->product($user, 'ARTICLE B', $salty, $pasta);
        $c = $this->product($user, 'ARTICLE C', $salty, $pasta);
        $this->receipt($user, $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR'), '2026-10-03', [['ARTICLE A', $a, 1.0], ['ARTICLE B', $b, 2.0], ['ARTICLE C', $c, 3.0]]);
        $this->entityManager->flush();
        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            $articles = json_decode(substr($instruction, (int) strpos($instruction, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);
            usort($articles, static fn (array $one, array $two): int => $one['label'] <=> $two['label']);
            $type = static fn (string $name): array => ['name' => $name, 'subcategory' => 'Pâtes, Riz & Féculents', 'compare_unit' => 'kg', 'unit_label' => null];

            return ['types' => [$type('Pâtes'), $type('Riz')], 'articles' => array_map(static fn (array $article): array => ['id' => $article['id'], 'type' => $article['label'] === 'ARTICLE A' ? 'Pâtes' : 'Riz', 'precision' => null, 'brand' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'confidence' => 'high'], $articles)];
        };
        $tidier = static::getContainer()->get(CourseCatalogueTidier::class);
        $tidier->tidy($user);
        self::assertSame([], $tidier->errors());
        $this->entityManager->clear();
        $products = static::getContainer()->get(CourseProductRepository::class);
        $typeOf = function (CourseProduct $product) use ($products): array {
            $group = $products->find($product->getId())->getGroup();

            return [$group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null, $group?->isArchived()];
        };
        self::assertSame([['Pâtes', false], ['Riz', false], ['Riz', false]], [$typeOf($a), $typeOf($b), $typeOf($c)]);
        self::assertSame('kg', $products->find($b->getId())->getGroup()->getCompareUnit());

        $this->client->loginUser($this->entityManager->getRepository(User::class)->findOneBy(['username' => 'echange']));
        $this->decide('undo', array_map(static fn (CourseAiChange $change): string => $change->getPublicId(), static::getContainer()->get(CourseAiChangeRepository::class)->findAll()));
        $this->entityManager->clear();
        self::assertSame([['Riz', false], ['Pâtes', false], ['Pâtes', false]], [$typeOf($a), $typeOf($b), $typeOf($c)]);
    }

    private function fixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$user, $account, $food] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();

        return [$user, $account];
    }

    private function store(User $user, string $name, string $chain, string $country): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain($chain)->setCountry($country);
        $this->entityManager->persist($store);

        return $store;
    }

    private function group(User $user, string $name): CourseProductGroup
    {
        $group = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '');
        $this->entityManager->persist($group);

        return $group;
    }

    private function product(User $user, string $name, CourseCategory $category, ?CourseProductGroup $group): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group);
        $this->entityManager->persist($product);

        return $product;
    }

    /** @param list<array{0: string, 1: CourseProduct, 2: float}> $lines */
    private function receipt(User $user, CourseStore $store, string $date, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $product, $amount]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($amount)->setLineTotal($amount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);

        return $receipt;
    }
}
