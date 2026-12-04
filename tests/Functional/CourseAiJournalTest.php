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

/**
 * Journal de Claude (mode mixte): renommer ou reunir des noms usuels existants attend l'accord de
 * l'utilisateur; le premier nom d'un article et les complements d'une fiche sont faits tout de suite et
 * s'annulent apres coup, la ou la fiche n'a pas ete retouchee; une proposition refusee ne revient pas.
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
        // Un seul noyau pour tout le test: les services appeles directement et les pages partagent la meme base ouverte.
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testTheTidyPassProposesNameChangesAndWhatItDidAtOnceCanBeUndone(): void
    {
        [$user] = $this->fixture('journal');
        $salty = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $small = $this->group($user, 'Coquillettes 500 g');
        $large = $this->group($user, 'Coquillettes Panzani 1 kg');
        $a = $this->product($user, 'COQUILLETTES 500G', $salty, $small)->setPackageQuantity(500)->setContentUnit('g');
        $b = $this->product($user, 'PANZANI COQUIL.', $salty, $large);
        $e = $this->product($user, 'COQ BIO', $salty, null);
        $this->receipt($user, $lidl, '2026-10-03', [['COQUILLETTES 500G', $a, 0.89], ['PANZANI COQUIL.', $b, 2.10], ['COQ BIO', $e, 1.50]]);
        $this->receipt($user, $lidl, '2026-10-10', [['COQUILLETTES 500G', $a, 0.89]]);
        $this->entityManager->flush();

        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            $groups = json_decode(substr($instruction, (int) strpos($instruction, '[{"id"')), true, 512, JSON_THROW_ON_ERROR);
            $answers = [
                'Coquillettes 500 g' => ['Coquillettes', [500, 'g', 'high']],
                'Coquillettes' => ['Coquillettes', [500, 'g', 'high']],
                'Coquillettes Panzani 1 kg' => ['coquillettes', [1, 'kg', 'high']],
                'COQ BIO' => ['Coquillettes', [null, null, 'low']],
            ];
            $rows = [];
            foreach ($groups as $group) {
                [$name, $content] = $answers[$group['name']];
                $rows[] = ['id' => $group['id'], 'usual_name' => $name, 'subcategory' => 'Pâtes, Riz & Féculents', 'compare_unit' => 'kg', 'unit_label' => null,
                    'articles' => array_map(static fn (array $article): array => ['id' => $article['id'], 'content_quantity' => $content[0], 'content_unit' => $content[1], 'unit_count' => null, 'confidence' => $content[2]], $group['articles'])];
            }

            return ['groups' => $rows];
        };
        $tidier = static::getContainer()->get(CourseCatalogueTidier::class);
        $summary = $tidier->tidy($user);
        self::assertSame([2, 1], [$summary['awaiting'], $summary['named']]);

        $journal = static::getContainer()->get(CourseAiJournal::class);
        $products = static::getContainer()->get(CourseProductRepository::class);
        $groups = static::getContainer()->get(CourseProductGroupRepository::class);
        $name = fn (?CourseProductGroup $group): ?string => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : null;
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);

        // Les noms existants n'ont pas bouge; l'article sans nom a rejoint celui que Claude designe; les complements sont poses.
        self::assertSame(['Coquillettes 500 g', 'Coquillettes Panzani 1 kg', 'Coquillettes 500 g'], [$name($products->find($a->getId())->getGroup()), $name($products->find($b->getId())->getGroup()), $name($products->find($e->getId())->getGroup())]);
        self::assertSame([1.0, 'kg', 'claude', 'Pâtes, Riz & Féculents'], [$products->find($b->getId())->getPackageQuantity(), $products->find($b->getId())->getContentUnit(), $products->find($b->getId())->getContentSource(), $products->find($b->getId())->getSubcategory()?->getName()]);
        self::assertSame('kg', $groups->find($small->getId())->getCompareUnit());
        self::assertSame(2, $journal->pendingCount($user));
        $pending = $this->changes($journal->pending($user));
        self::assertEquals(['rename' => 'Renommer le nom usuel « Coquillettes 500 g » en « Coquillettes »', 'join' => 'Réunir le nom usuel « Coquillettes Panzani 1 kg » avec « Coquillettes 500 g »'], array_column($pending, 'text', 'kind'));
        $done = $this->changes($journal->history($user));
        self::assertEqualsCanonicalizing(['fill', 'fill', 'fill', 'unit', 'name'], array_column($done, 'kind'));

        // L'ecran: un bandeau sur les pages des Courses, et les deux propositions.
        $this->client->loginUser($user);
        $page = $this->client->request('GET', '/courses/products');
        self::assertStringContainsString('Claude propose 2 changements de nom usuel', $page->filter('body')->text());
        $ids = array_column($pending, 'id', 'kind');

        // Refuser la reunion, accepter le renommage (un par un).
        self::assertStringContainsString('1 proposition refusée', $this->decide('refuse', [$ids['join']]));
        self::assertStringContainsString('1 changement accepté', $this->decide('accept', [$ids['rename']]));
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);
        self::assertSame(['Coquillettes', 'Coquillettes Panzani 1 kg', false], [$name($groups->find($small->getId())), $name($groups->find($large->getId())), $groups->find($large->getId())->isArchived()]);
        self::assertSame(0, $journal->pendingCount($user));

        // Un nouveau rangement ne represente pas la proposition refusee.
        $again = static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user);
        self::assertSame(0, $again['awaiting']);
        self::assertSame(0, static::getContainer()->get(CourseAiJournal::class)->pendingCount($user));
        self::assertSame('Coquillettes Panzani 1 kg', $name($products->find($b->getId())->getGroup()));

        // Annuler le premier nom de l'article: il redevient sans nom usuel, le nom (qui existait avant lui) reste.
        $done = array_values(array_filter($this->changes($journal->history($user)), static fn (array $change): bool => $change['status'] === 'applied'));
        $named = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'name'))[0];
        self::assertStringContainsString('« COQ BIO » a reçu le nom usuel', $named['text']);
        self::assertStringContainsString('1 changement annulé', $this->decide('undo', [$named['id']]));
        $this->entityManager->clear();
        self::assertNull($products->find($e->getId())->getGroup());
        self::assertFalse($groups->find($small->getId())->isArchived());

        // La fiche retouchee depuis: seule la partie restee telle que Claude l'avait posee revient en arriere.
        $fill = array_values(array_filter($done, static fn (array $change): bool => $change['kind'] === 'fill' && str_contains($change['text'], 'PANZANI')))[0];
        self::assertContains('contenance : 1 kg', $fill['details']);
        $retouched = $products->find($b->getId());
        $retouched->setSubcategory(null);
        $this->entityManager->flush();
        self::assertStringContainsString('annulé en partie', $this->decide('undo', [$fill['id']]));
        $this->entityManager->clear();
        $back = $products->find($b->getId());
        self::assertSame([null, null, null, null], [$back->getPackageQuantity(), $back->getContentUnit(), $back->getContentSource(), $back->getSubcategory()]);
        // Deja annule: un second essai ne fait rien.
        self::assertStringNotContainsString('annulé', $this->decide('undo', [$fill['id']]));

        // L'unite de comparaison et le renommage accepte s'annulent aussi.
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);
        $now = $this->changes(static::getContainer()->get(CourseAiJournal::class)->history($user));
        $unit = array_values(array_filter($now, static fn (array $change): bool => $change['kind'] === 'unit' && $change['status'] === 'applied'))[0];
        $renamed = array_values(array_filter($now, static fn (array $change): bool => $change['kind'] === 'rename' && $change['status'] === 'applied'))[0];
        self::assertStringContainsString('2 changements annulés', $this->decide('undo', [$unit['id'], $renamed['id']]));
        $this->entityManager->clear();
        self::assertSame(['Coquillettes 500 g', null], [$name($groups->find($small->getId())), $groups->find($small->getId())->getCompareUnit()]);
        // Le journal garde la trace de tout, barre.
        $page = $this->client->request('GET', '/courses/journal');
        self::assertStringContainsString('Rien n\'attend votre accord.', $page->filter('#journal-attente')->closest('section')->text());
        self::assertGreaterThanOrEqual(4, $page->filter('.line-through')->count());
        self::assertSame(1, $page->filter('span:contains("refusé le")')->count());

        // Annuler vaut « ne plus proposer » (decision du 04/12/2026): un nouveau rangement ne redonne ni le nom
        // annule, ni la contenance et la sous-categorie annulees, ni l'unite de comparaison, et ne represente
        // pas le renommage accepte puis annule.
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);
        $third = static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user);
        self::assertSame([0, 0, 0], [$third['awaiting'], $third['named'], $third['units']]);
        $this->entityManager->clear();
        self::assertNull($products->find($e->getId())->getGroup());
        $back = $products->find($b->getId());
        self::assertSame([null, null], [$back->getPackageQuantity(), $back->getSubcategory()]);
        self::assertSame(['Coquillettes 500 g', null], [$name($groups->find($small->getId())), $groups->find($small->getId())->getCompareUnit()]);
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'journal']);
        self::assertSame(0, static::getContainer()->get(CourseAiJournal::class)->pendingCount($user));
    }

    public function testAJoinMovesEverythingAndComesBackAndOnlyTheOwnerDecides(): void
    {
        [$user] = $this->fixture('reunion');
        [$stranger] = $this->fixture('voisin');
        $salty = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Épicerie salée']);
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
        $journal->begin(CourseAiJournal::ORIGIN_TIDY);
        self::assertTrue($journal->proposeJoin($user, $large, $small, 'Coquillettes'));
        // La meme proposition n'est pas notee deux fois.
        self::assertFalse($journal->proposeJoin($user, $large, $small, 'Coquillettes'));
        self::assertTrue($journal->proposeRename($user, $rice, 'Riz long grain'));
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

        // Le nom vise par le renommage a change entre-temps (l'utilisateur l'a corrige lui-meme): la proposition tombe.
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
        $other = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $user, 'name' => 'Autres']);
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
                $rows[] = ['id' => $id, 'usual_name' => 'Lait demi-écrémé 1 L', 'brand' => $brands[$label], 'content_quantity' => 1, 'content_unit' => 'l', 'category' => 'Boissons', 'barcode' => null, 'photo_barcode' => null, 'source' => 'knowledge', 'source_url' => null, 'confidence' => 'high'];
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
        self::assertSame(['Rattacher l\'article « K.Fettarme Milch » au nom usuel « Lait demi-écrémé 1 L » (aujourd\'hui : « Lait »)'], array_column($pending, 'text'));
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
