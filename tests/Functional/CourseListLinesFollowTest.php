<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiChange;
use App\Entity\CourseCategory;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductOrganizer;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use App\Tests\Support\Readable;

/**
 * Une ligne de liste de courses ou un prix du jour ne reste jamais sur un type de produit vide de ses articles: ils
 * suivent les articles (rangement, recherche, changement a la main), et la commande de reprise rattache ceux qui
 * etaient restes, sans jamais choisir entre plusieurs types.
 *
 * Tout est invente.
 */
final class CourseListLinesFollowTest extends WebTestCase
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

    /** Plusieurs articles deplaces avant un seul enregistrement: le dernier emmene la ligne et le prix. */
    public function testLinesFollowWhenSeveralArticlesLeaveBeforeOneFlush(): void
    {
        [$user, $category, $store] = $this->start('suivi');
        $old = $this->group($user, 'Litière minérale');
        $articles = [$this->product($user, 'LITIERE A', $category, $old), $this->product($user, 'LITIERE B', $category, $old), $this->product($user, 'LITIERE C', $category, $old)];
        [$item, $price] = $this->pointers($user, $store, $old);

        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        foreach ($articles as $article) {
            $organizer->assign($user, $article, 'Litière', true);
        }
        $this->entityManager->flush();

        self::assertSame(['Litière', 'Litière'], $this->typesOf($item, $price));
        self::assertTrue($this->reload($old)->isArchived());
    }

    /** Articles repartis entre deux types: rien n'est choisi, la liste propose les types possibles. */
    public function testLinesAreNotLostWhenTheArticlesAreSplitOverTwoTypes(): void
    {
        [$user, $category, $store] = $this->start('partage');
        $old = $this->group($user, 'Haricots');
        $articles = ['HARICOTS A' => 'Haricots verts', 'HARICOTS B' => 'Haricots verts', 'HARICOTS C' => 'Haricots rouges', 'HARICOTS D' => 'Haricots rouges'];
        $products = array_map(fn (string $name): CourseProduct => $this->product($user, $name, $category, $old), array_keys($articles));
        [$item, $price] = $this->pointers($user, $store, $old);

        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        foreach (array_values($articles) as $index => $type) {
            $organizer->assign($user, $products[$index], $type, true);
        }
        $this->entityManager->flush();

        self::assertSame(['Haricots', 'Haricots'], $this->typesOf($item, $price));
        self::assertFalse($this->reload($old)->isArchived());
        $organizer = static::getContainer()->get(CourseProductOrganizer::class);
        $user = $this->entityManager->getRepository(User::class)->find($user->getId());
        $organizer->organize($user);
        self::assertSame(['Haricots', 'Haricots'], $this->typesOf($item, $price));
        self::assertFalse($this->reload($old)->isArchived());

        // L'ecran propose les deux types; un autre type est refuse; le choix fait, la ligne est au catalogue.
        $this->client->loginUser($this->entityManager->getRepository(User::class)->find($user->getId()));
        $list = $this->entityManager->getRepository(CourseShoppingListItem::class)->find($item->getId())?->getShoppingList();
        self::assertNotNull($list);
        $config = json_decode($this->client->request('GET', '/courses/shopping-lists/' . $list->getPublicId())->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        $line = $config['state']['items'][0];
        self::assertSame(['Haricots', true, false], [$line['name'], $line['free'], $line['otherUnit']]);
        self::assertSame([['Haricots rouges', 2], ['Haricots verts', 2]], array_map(static fn (array $one): array => [$one['name'], $one['articles']], self::byName($line['split'])));
        $choose = function (string $key) use ($list, $line, $config): array {
            $this->client->request('POST', '/courses/shop/lists/' . $list->getPublicId() . '/items/' . $line['id'], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $config['token']], json_encode(['type' => $key], JSON_THROW_ON_ERROR));
            self::assertResponseIsSuccessful();

            return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'][0];
        };
        self::assertSame('Haricots', $choose('g' . $old->getPublicId())['name']);
        $after = $choose(self::byName($line['split'])[1]['key']);
        self::assertSame(['Haricots verts', false, []], [$after['name'], $after['free'], $after['split']]);
    }

    /**
     * Memes produit, unite et etat: une ligne.
     *
     * Unites ou etats differents: deux, et c'est dit. Annuler rend les deux.
     */
    public function testLinesOfTheSameTypeOnOneListBecomeOneAndUndoingSplitsThemAgain(): void
    {
        [$user, $category, $store] = $this->start('reunion');
        [$old, $kept] = [$this->group($user, 'Haricots verts en boîte'), $this->group($user, 'Haricots verts en conserve')];
        $this->product($user, 'HARICOTS A', $category, $kept);
        $moved = $this->product($user, 'HARICOTS B', $category, $kept);
        [$first] = $this->pointers($user, $store, $old);
        $list = $first->getShoppingList();
        self::assertNotNull($list);
        $add = function (float $quantity, string $unit, bool $checked) use ($list, $kept): CourseShoppingListItem {
            $list->addItem($item = (new CourseShoppingListItem())->setGroup($kept)->setDesiredQuantity($quantity)->setUnit($unit)->setChecked($checked));

            return $item;
        };
        $add(2, 'piece', false);
        $add(1, 'kg', false);
        $add(4, 'piece', true);
        $this->moved($user, $moved, $old);
        $old->archive();
        $this->entityManager->flush();
        $lines = function () use ($list): array {
            $this->entityManager->clear();
            $rows = array_map(fn (CourseShoppingListItem $item): array => [$this->encryption->decrypt((string) $item->getGroup()?->getEncryptedName()), $item->getDesiredQuantity(), $item->getUnit(), $item->isChecked()], $this->entityManager->getRepository(CourseShoppingListItem::class)->findBy(['shoppingList' => $list->getId()]));
            sort($rows);

            return $rows;
        };
        $before = $lines();

        $said = $this->repair(['--dry-run' => true]);
        self::assertStringContainsString('deviendraient une seule ligne', $said);
        self::assertSame($before, $lines());
        $said = $this->repair([]);
        self::assertStringContainsString('devenues une seule ligne', $said);
        self::assertStringContainsString('les unités sont différentes', $said);
        self::assertStringContainsString('déjà prise', $said);
        $name = 'Haricots verts en conserve';
        self::assertSame([[$name, 1.0, 'kg', false], [$name, 3.0, 'piece', false], [$name, 4.0, 'piece', true]], $lines());
        self::assertStringContainsString('réunies à une autre de la même liste : 0', (string) preg_replace('/\s+/', ' ', $this->repair([])));

        $this->undoMoves($user, $moved);
        self::assertSame($before, $lines());
    }

    /** @param list<array{key: string, name: string, articles: int}> $choices */
    private static function byName(array $choices): array
    {
        usort($choices, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $choices;
    }

    /** Le rangement du catalogue par Claude (reponse connue), et son annulation qui rend tout. */
    public function testTheTidyPassCarriesTheLinesAndUndoingGivesThemBack(): void
    {
        [$user, $category, $store] = $this->start('rangement');
        $old = $this->group($user, 'Litière minérale pour chat');
        $this->product($user, 'LITIERE A', $category, $old);
        $this->product($user, 'LITIERE B', $category, $old);
        // Le type d'arrivee existe deja, avec son article: rien n'est simplement renomme.
        $this->product($user, 'LITIERE C', $category, $this->group($user, 'Litière'));
        [$item, $price] = $this->pointers($user, $store, $old);
        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            $sent = json_decode(substr($instruction, (int) strpos($instruction, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);

            return [
                'types' => [['name' => 'Litière', 'subcategory' => 'Pâtes, Riz & Féculents', 'compare_unit' => 'kg', 'unit_label' => null]],
                'articles' => array_map(static fn (array $one): array => ['id' => $one['id'], 'type' => 'Litière', 'precision' => null, 'brand' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'confidence' => 'high'], $sent),
            ];
        };
        $tidier = static::getContainer()->get(CourseCatalogueTidier::class);
        self::assertSame(2, $tidier->tidy($user)['moved']);
        self::assertSame([], $tidier->errors());
        self::assertSame(['Litière', 'Litière'], $this->typesOf($item, $price));
        self::assertTrue($this->reload($old)->isArchived());

        $this->undoMoves($user);
        self::assertSame(['Litière minérale pour chat', 'Litière minérale pour chat'], $this->typesOf($item, $price));
        self::assertFalse($this->reload($old)->isArchived());
    }

    /**
     * L'organisation automatique n'archive un type vide encore designe que si elle sait ou envoyer ce qui le designe.
     */
    public function testOrganizingNeverArchivesATypeThatLinesStillPointToWithoutHandingThemOver(): void
    {
        [$user, $category, $store] = $this->start('archive');
        $one = $this->group($user, 'Lessive liquide');
        $several = $this->group($user, 'Haricots');
        $none = $this->group($user, 'Bougies');
        $free = $this->group($user, 'Type vide');
        [$one1, $one2] = $this->pointers($user, $store, $one);
        [$several1, $several2] = $this->pointers($user, $store, $several);
        [$none1, $none2] = $this->pointers($user, $store, $none);
        $this->moved($user, $this->product($user, 'LESSIVE A', $category, $this->group($user, 'Lessive')), $one);
        $this->moved($user, $this->product($user, 'HARICOTS A', $category, $this->group($user, 'Haricots verts')), $several);
        $this->moved($user, $this->product($user, 'HARICOTS B', $category, $this->group($user, 'Haricots rouges')), $several);

        static::getContainer()->get(CourseProductOrganizer::class)->organize($user);
        $this->entityManager->flush();

        self::assertSame(['Lessive', 'Lessive'], $this->typesOf($one1, $one2));
        self::assertSame(['Haricots', 'Haricots'], $this->typesOf($several1, $several2));
        self::assertSame(['Bougies', 'Bougies'], $this->typesOf($none1, $none2));
        self::assertSame([true, false, false, true], array_map(fn (CourseProductGroup $type): bool => $this->reload($type)->isArchived(), [$one, $several, $none, $free]));
    }

    public function testTheRepairCommandFollowsFactsOnlyAndNeverChooses(): void
    {
        [$user, $category, $store] = $this->start('reprise');
        [$one, $several, $none] = [$this->group($user, 'Lessive liquide'), $this->group($user, 'Haricots'), $this->group($user, 'Bougies')];
        [$one1, $one2] = $this->pointers($user, $store, $one);
        [$several1, $several2] = $this->pointers($user, $store, $several);
        [$none1, $none2] = $this->pointers($user, $store, $none);
        $soap = $this->product($user, 'LESSIVE A', $category, $this->group($user, 'Lessive'));
        $this->moved($user, $soap, $one);
        // Un deplacement annule est ignore.
        $this->moved($user, $this->product($user, 'LESSIVE B', $category, $this->group($user, 'Savon')), $one, CourseAiChange::STATUS_UNDONE);
        $this->moved($user, $this->product($user, 'HARICOTS A', $category, $this->group($user, 'Haricots verts')), $several);
        $this->moved($user, $this->product($user, 'HARICOTS B', $category, $this->group($user, 'Haricots rouges')), $several);
        array_map(static fn (CourseProductGroup $type) => $type->archive(), [$one, $several, $none]);
        $this->entityManager->flush();

        // A blanc: tout est dit, rien n'est ecrit.
        $said = $this->repair(['--dry-run' => true, '--user' => 'reprise']);
        self::assertStringContainsString('passerait à « Lessive »', $said);
        self::assertStringContainsString('À CHOISIR', $said);
        self::assertStringContainsString('« Haricots verts »', $said);
        self::assertStringContainsString('« Haricots rouges »', $said);
        self::assertStringContainsString('Aucun type en service ne reprend ses articles', $said);
        self::assertSame(['Lessive liquide', 'Lessive liquide'], $this->typesOf($one1, $one2));

        self::assertStringContainsString('passé à « Lessive »', $this->repair([]));
        self::assertSame(['Lessive', 'Lessive'], $this->typesOf($one1, $one2));
        self::assertSame(['Haricots', 'Haricots'], $this->typesOf($several1, $several2));
        self::assertSame(['Bougies', 'Bougies'], $this->typesOf($none1, $none2));
        self::assertStringNotContainsString('Lessive', $this->repair([]));

        // Annuler le deplacement de l'article rend la ligne et le prix a leur type d'avant.
        $this->undoMoves($user, $soap);
        self::assertSame(['Lessive liquide', 'Lessive liquide'], $this->typesOf($one1, $one2));
        self::assertFalse($this->reload($one)->isArchived());
    }

    /** @return array{0: User, 1: CourseCategory, 2: CourseStore} */
    private function start(string $username): array
    {
        [$user] = $this->fixture($username);
        $category = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        self::assertNotNull($category);

        return [$user, $category, $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR')];
    }

    /**
     * Une ligne de liste et un prix du jour qui designent ce type, sans article.
     *
     * @return array{0: CourseShoppingListItem, 1: CoursePriceObservation}
     */
    private function pointers(User $user, CourseStore $store, CourseProductGroup $type): array
    {
        $list = (new CourseShoppingList())->setUser($user)->setName('Samedi');
        $item = (new CourseShoppingListItem())->setGroup($type)->setDesiredQuantity(1)->setUnit('piece');
        $list->addItem($item);
        $price = (new CoursePriceObservation())->setUser($user)->setStore($store)->setGroup($type)->setSource(CoursePriceObservation::SOURCE_WEB)->setObservedOn(new \DateTime('today'))->setUnitPrice(2.5)->setUnit('piece');
        $this->entityManager->persist($list);
        $this->entityManager->persist($price);
        $this->entityManager->flush();

        return [$item, $price];
    }

    /** Un deplacement note au journal sans que la ligne ni le prix n'aient suivi. */
    private function moved(User $user, CourseProduct $product, CourseProductGroup $from, string $status = CourseAiChange::STATUS_APPLIED): void
    {
        $this->entityManager->flush();
        $write = fn (array $state): string => (string) $this->encryption->encrypt(json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $to = $product->getGroup();
        self::assertNotNull($to);
        $this->entityManager->persist((new CourseAiChange())->setUser($user)->setProduct($product)->setKind('move')->setStatus($status)
            ->setEncryptedBefore($write(['group' => $from->getPublicId(), 'name' => 'avant']))
            ->setEncryptedAfter($write(['group' => $to->getPublicId(), 'name' => 'apres', 'created' => false])));
        $this->entityManager->flush();
    }

    private function undoMoves(User $user, ?CourseProduct $only = null): void
    {
        $user = $this->entityManager->getRepository(User::class)->find($user->getId());
        $journal = static::getContainer()->get(CourseAiJournal::class);
        $criteria = ['user' => $user, 'kind' => 'move', 'status' => CourseAiChange::STATUS_APPLIED] + ($only !== null ? ['product' => $only->getId()] : []);
        $changes = $this->entityManager->getRepository(CourseAiChange::class)->findBy($criteria, ['id' => 'DESC']);
        self::assertNotSame([], $changes);
        foreach ($changes as $change) {
            $journal->undo($user, $change);
        }
        $this->entityManager->flush();
    }

    /** @param array<string, mixed> $options */
    private function repair(array $options): string
    {
        $tester = new CommandTester((new Application(static::getContainer()->get('kernel')))->find('app:courses:repair-list-lines'));
        self::assertSame(0, $tester->execute($options));

        return $tester->getDisplay();
    }

    /** @return list<?string> */
    private function typesOf(CourseShoppingListItem $item, CoursePriceObservation $price): array
    {
        $this->entityManager->clear();

        return array_map(function (string $class, ?int $id): ?string {
            $type = $this->entityManager->getRepository($class)->find($id)?->getGroup();

            return $type !== null ? $this->encryption->decrypt($type->getEncryptedName()) : null;
        }, [CourseShoppingListItem::class, CoursePriceObservation::class], [$item->getId(), $price->getId()]);
    }

    private function reload(CourseProductGroup $type): CourseProductGroup
    {
        $this->entityManager->clear();
        $found = $this->entityManager->getRepository(CourseProductGroup::class)->find($type->getId());
        self::assertNotNull($found);

        return $found;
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
}
