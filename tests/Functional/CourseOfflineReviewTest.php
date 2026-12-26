<?php

namespace App\Tests\Functional;

use App\Entity\CourseOfflineAction;
use App\Entity\CourseOfflineConflict;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Repository\CourseOfflineConflictRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\Offline\CourseOfflineConflicts;
use App\Service\Course\Offline\CourseOfflineReplay;
use App\Tests\Support\CatalogueFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Courses sans reseau, cas limites: actions d'un autre compte, liste creee sans reseau dont l'identifiant provisoire
 * revient plus tard, faux conflits (contenu d'un paquet, type donne a un article), ajout en ligne dont la reponse s'est
 * perdue, prix en rayon plus ancien, action et son accuse dans la meme transaction, famille archivee, « Rétablir » qui
 * echoue, « ma valeur » devenue sans effet.
 *
 * Tout est invente: aucun extrait d'un vrai ticket.
 */
final class CourseOfflineReviewTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token = '';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $manager = $this->em();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testActionsQueuedByAnotherAccountAreRefusedAsAWhole(): void
    {
        [$user] = $this->account('compte-b');
        $other = $user->getId() + 41;
        $batch = [
            ['id' => 'x-1', 'at' => self::moment(-60), 'op' => 'list.create', 'tempId' => 'tmp-a', 'name' => 'Liste de A', 'account' => (string) $other],
            ['id' => 'x-2', 'at' => self::moment(-50), 'op' => 'product.create', 'tempId' => 'tmp-p', 'account' => (string) $user->getId(), 'fields' => ['name' => 'PRODUIT DE A', 'defaultUnit' => 'piece']],
        ];
        $products = $this->rows(CourseProduct::class, $user);
        $result = $this->replay($batch);
        // Une seule action d'un autre compte suffit: rien du lot n'est applique.
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame(false, $result['account'] ?? null);
        self::assertArrayNotHasKey('applied', $result);
        self::assertSame(0, $this->rows(CourseShoppingList::class, $user));
        self::assertSame($products, $this->rows(CourseProduct::class, $user));
        self::assertSame(0, $this->rows(CourseOfflineAction::class, $user));

        // Les memes actions, marquees du compte connecte: appliquees.
        $batch[0]['account'] = (string) $user->getId();
        $result = $this->replay($batch);
        self::assertResponseIsSuccessful();
        self::assertSame(['x-1', 'x-2'], $result['applied']);

        // Une photo de ticket gardee par un autre compte: refusee de la meme facon, rien n'est enregistre.
        $path = tempnam(sys_get_temp_dir(), 'ticket');
        file_put_contents($path, "TICKET INVENTE\nPAIN 1,20\nTOTAL 1,20\n");
        $this->client->request('POST', '/courses/offline/receipt', ['id' => 'ph-1', 'at' => self::moment(-30), 'account' => (string) $other], ['file' => new UploadedFile($path, 'ticket.txt', 'text/plain', null, true)], ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame(2, $this->rows(CourseOfflineAction::class, $user));
    }

    public function testAGestureSentLaterUnderTheTemporaryIdOfAListCreatedOfflineStillReachesIt(): void
    {
        [$user, $fixture] = $this->account('provisoire');
        $mimolette = 'g' . $fixture->types['Mimolette']->getPublicId();
        $emmental = 'g' . $fixture->types['Emmental']->getPublicId();
        $first = $this->replay([
            ['id' => 'p-1', 'at' => self::moment(-600), 'op' => 'list.create', 'tempId' => 'tmp-liste', 'name' => 'Samedi'],
            ['id' => 'p-2', 'at' => self::moment(-590), 'op' => 'add', 'list' => 'tmp-liste', 'tempId' => 'tmp-l1', 'key' => $mimolette, 'quantity' => 1],
        ]);
        $listId = $first['idMap']['tmp-liste'];
        $lineId = $first['idMap']['tmp-l1'];
        // Un autre envoi (ecran pas encore au courant du vrai identifiant, ou second onglet): memes identifiants
        // provisoires.
        $second = $this->replay([
            ['id' => 'p-3', 'at' => self::moment(-300), 'op' => 'add', 'list' => 'tmp-liste', 'tempId' => 'tmp-l2', 'key' => $emmental, 'quantity' => 1],
            ['id' => 'p-4', 'at' => self::moment(-290), 'op' => 'check', 'list' => 'tmp-liste', 'item' => $lineId],
            ['id' => 'p-5', 'at' => self::moment(-280), 'op' => 'list.rename', 'list' => 'tmp-liste', 'name' => 'Samedi matin', 'base' => ['name' => 'Samedi']],
        ]);
        self::assertSame(['p-3', 'p-4', 'p-5'], $second['applied']);
        self::assertSame([], $second['rejected']);
        self::assertSame($listId, $second['idMap']['tmp-liste'] ?? null);
        $state = $second['lists'][$listId];
        self::assertSame('Samedi matin', $state['list']['name']);
        self::assertCount(2, $state['items']);
        self::assertTrue(array_column($state['items'], null, 'id')[$lineId]['checked']);
        self::assertSame(1, $this->rows(CourseShoppingList::class, $user));
    }

    public function testGesturesOnAListThatNoLongerExistsAreToldOnTheConflictsScreenOnce(): void
    {
        [$user, $fixture] = $this->account('perdue');
        $mimolette = 'g' . $fixture->types['Mimolette']->getPublicId();
        $batch = [
            ['id' => 'q-1', 'at' => self::moment(-60), 'op' => 'add', 'list' => 'tmp-inconnue', 'tempId' => 'tmp-l1', 'key' => $mimolette, 'quantity' => 2],
            ['id' => 'q-2', 'at' => self::moment(-50), 'op' => 'check', 'list' => 'tmp-inconnue', 'item' => 'tmp-l1'],
        ];
        $result = $this->replay($batch);
        self::assertSame([], $result['applied']);
        self::assertSame(['q-1', 'q-2'], array_column($result['rejected'], 'id'));
        self::assertSame('gone', $result['rejected'][0]['reason']);
        // Jamais perdu en silence: l'ecran « Conflits » le dit, une fois pour la liste.
        self::assertSame(1, $result['conflicts']);
        $rows = static::getContainer()->get(CourseOfflineConflicts::class)->open($this->user('perdue'));
        self::assertCount(1, $rows);
        self::assertSame(CourseOfflineConflict::KIND_REJECTED, $rows[0]['kind']);
        self::assertStringContainsString('2 gestes', (string) $rows[0]['mine']);
        self::assertStringContainsString('n\'existe plus', (string) $rows[0]['message']);
        // Le meme lot renvoye (reponse perdue): rien de plus.
        $again = $this->replay($batch);
        self::assertSame(['q-1', 'q-2'], array_column($again['rejected'], 'id'));
        self::assertSame(1, $again['conflicts']);
    }

    public function testFillingAMissingPackageContentIsNotAConflict(): void
    {
        [$user, $fixture] = $this->account('contenu');
        $farine = $fixture->articles['farine']->getPublicId();
        $piles = $fixture->articles['piles']->getPublicId();
        // Le formulaire montre « g » preselectionne alors que l'article n'a pas de contenu: ce n'est pas une valeur.
        $result = $this->replay([
            ['id' => 'c-1', 'at' => self::moment(-60), 'op' => 'product.edit', 'target' => $farine, 'fields' => ['unitCount' => '', 'unitQuantity' => '500', 'contentUnit' => 'g'], 'base' => ['unitCount' => '', 'unitQuantity' => '', 'contentUnit' => 'g']],
            // Un article qui se compte (8 piles): le nombre seul, l'unite du contenu preselectionnee n'y change rien.
            ['id' => 'c-2', 'at' => self::moment(-50), 'op' => 'product.edit', 'target' => $piles, 'fields' => ['unitCount' => '8', 'unitQuantity' => '', 'contentUnit' => 'g'], 'base' => ['unitCount' => '', 'unitQuantity' => '', 'contentUnit' => 'g']],
        ]);
        self::assertSame(['c-1', 'c-2'], $result['applied']);
        self::assertSame([], $result['conflicted']);
        self::assertSame(0, $result['conflicts']);
        self::assertEquals(500, $this->product($user, $farine)->getPackageQuantity());
        self::assertEquals(8, $this->product($user, $piles)->getUnitCount());

        // Un vrai conflit reste un conflit: le contenu a change sur le serveur entre-temps.
        $result = $this->replay([
            ['id' => 'c-3', 'at' => self::moment(-40), 'op' => 'product.edit', 'target' => $farine, 'fields' => ['unitCount' => '', 'unitQuantity' => '1', 'contentUnit' => 'kg'], 'base' => ['unitCount' => '', 'unitQuantity' => '', 'contentUnit' => 'g']],
        ]);
        self::assertSame(['c-3'], array_column($result['conflicted'], 'id'));
        self::assertEquals(500, $this->product($user, $farine)->getPackageQuantity());
    }

    public function testGivingATypeToAnUntypedArticleFromItsCardIsNotAConflict(): void
    {
        [$user, $fixture] = $this->account('type');
        $piles = $fixture->articles['piles']->getPublicId();
        // La fiche d'un article sans type montre un nom de type vide: c'est ce que l'ecran envoie comme valeur d'avant.
        $result = $this->replay([
            ['id' => 't-1', 'at' => self::moment(-60), 'op' => 'type.edit', 'target' => 'p' . $piles, 'fields' => ['name' => 'Piles'], 'base' => ['name' => ''], 'label' => 'PILES LR06 X8'],
        ]);
        self::assertSame(['t-1'], $result['applied']);
        self::assertSame([], $result['conflicted']);
        self::assertSame(0, $result['conflicts']);
        $group = $this->product($user, $piles)->getGroup();
        self::assertNotNull($group);
        self::assertSame('Piles', $this->secret($group->getEncryptedName()));

        // Le type donne ailleurs entre-temps: la, c'est un conflit, et l'ecran dit de quel article il s'agit.
        $bougie = $fixture->articles['bougie']->getPublicId();
        $product = $this->product($user, $bougie);
        static::getContainer()->get(CourseProductOrganizer::class)->assign($this->user('type'), $product, 'Bougies');
        $this->em()->flush();
        $result = $this->replay([
            ['id' => 't-2', 'at' => self::moment(-50), 'op' => 'type.edit', 'target' => 'p' . $bougie, 'fields' => ['name' => 'Décoration'], 'base' => ['name' => ''], 'label' => 'BOUGIE PARFUMEE'],
        ]);
        self::assertSame([], $result['applied']);
        self::assertGreaterThan(0, $result['conflicts']);
    }

    public function testAnOnlineAddWhoseAnswerWasLostIsNotAppliedTwice(): void
    {
        [, $fixture] = $this->account('double');
        $mimolette = 'g' . $fixture->types['Mimolette']->getPublicId();
        $created = $this->replay([['id' => 'd-0', 'at' => self::moment(-600), 'op' => 'list.create', 'tempId' => 'tmp-liste', 'name' => 'Double']]);
        $listId = $created['idMap']['tmp-liste'];
        $add = fn (): array => $this->json('/courses/shop/add', ['list' => $listId, 'key' => $mimolette, 'quantity' => 1, 'unit' => 'kg', 'id' => 'd-1']);
        $state = $add();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $state['items']);
        self::assertEquals(1, $state['items'][0]['qty']);
        // La reponse s'est perdue: l'ecran renvoie le meme ajout (meme identifiant).
        $state = $add();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $state['items']);
        self::assertEquals(1, $state['items'][0]['qty']);
        // ... ou le garde dans sa file et le rejoue plus tard: toujours une seule fois.
        $result = $this->replay([['id' => 'd-1', 'at' => self::moment(-10), 'op' => 'add', 'list' => $listId, 'tempId' => 'tmp-l', 'key' => $mimolette, 'quantity' => 1, 'unit' => 'kg']]);
        self::assertSame(['d-1'], $result['applied']);
        self::assertCount(1, $result['lists'][$listId]['items']);
        self::assertEquals(1, $result['lists'][$listId]['items'][0]['qty']);
        self::assertSame($state['items'][0]['id'], $result['idMap']['tmp-l'] ?? null);
        // Un autre ajout (autre identifiant) compte bien.
        $state = $this->json('/courses/shop/add', ['list' => $listId, 'key' => $mimolette, 'quantity' => 1, 'unit' => 'kg', 'id' => 'd-2']);
        self::assertEquals(2, $state['items'][0]['qty']);
    }

    public function testAShelfPriceNotedOfflineDoesNotReplaceANewerOneOfTheSameDay(): void
    {
        [$user, $fixture] = $this->account('rayon');
        $product = $fixture->articles['mimolette'];
        $store = $fixture->stores['Lidl']->getPublicId();
        // Note sans reseau il y a deux minutes; un autre prix a ete saisi en ligne depuis (maintenant).
        $noted = self::earlierToday(120);
        $managed = $this->product($user, $product->getPublicId());
        $submitted = static::getContainer()->get(CourseShelfPrices::class)->submit($this->user('rayon'), $managed, ['store' => $store, 'price' => '3,45']);
        self::assertNull($submitted['error']);
        $result = $this->replay([['id' => 's-1', 'at' => $noted, 'op' => 'shelf.price', 'product' => $product->getPublicId(), 'store' => $store, 'price' => '3,10']]);
        self::assertSame([], $result['applied']);
        self::assertSame(['s-1'], array_column($result['rejected'], 'id'));
        self::assertSame(1, $result['conflicts']);
        self::assertEquals([3.45], $this->shelfPrices($user, $product->getPublicId()));
        $rows = static::getContainer()->get(CourseOfflineConflicts::class)->open($this->user('rayon'));
        self::assertStringContainsString('3,10', (string) $rows[0]['mine']);
        self::assertStringContainsString('3,45', (string) $rows[0]['message']);

        // Dans l'autre sens (le prix note sans reseau est le plus recent): il remplace celui du jour, comme en ligne.
        $this->em()->getConnection()->executeStatement('UPDATE course_price_observation SET recorded_at = :at WHERE source = :source', ['at' => (new \DateTime('-10 minutes'))->format('Y-m-d H:i:s'), 'source' => CoursePriceObservation::SOURCE_SHELF]);
        $result = $this->replay([['id' => 's-2', 'at' => self::earlierToday(60), 'op' => 'shelf.price', 'product' => $product->getPublicId(), 'store' => $store, 'price' => '3,20']]);
        self::assertSame(['s-2'], $result['applied']);
        self::assertEquals([3.20], $this->shelfPrices($user, $product->getPublicId()));
        // Le meme prix que celui deja note plus tard: rien a dire.
        $result = $this->replay([['id' => 's-3', 'at' => self::earlierToday(90), 'op' => 'shelf.price', 'product' => $product->getPublicId(), 'store' => $store, 'price' => '3,20']]);
        self::assertSame(['s-3'], $result['applied']);
        self::assertSame(1, $result['conflicts']);
    }

    /**
     * La photo d'un ticket: le ticket et le constat de sa reception vont ensemble, quel que soit le moment de l'arret.
     */
    public function testAReceiptPhotoAndItsReceptionAreSavedTogetherOrNotAtAll(): void
    {
        [$user] = $this->account('photo-ensemble');
        $before = $this->rows(CourseReceipt::class, $user);
        $path = sys_get_temp_dir() . '/ticket-ensemble-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($path, "MAGASIN EXEMPLE\nPATES COMPLETES 500G   1,20\nLAIT 1L   0,95\nTOTAL   2,15\n");
        $send = function () use ($path): void {
            $copy = $path . '.' . bin2hex(random_bytes(3));
            copy($path, $copy);
            $this->client->request('POST', '/courses/offline/receipt', ['id' => 'photo-ensemble', 'at' => self::moment(-60)], ['file' => new UploadedFile($copy, 'ticket.txt', 'text/plain', null, true)], ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        };
        $listener = new class() {
            public bool $armed = true;

            public function prePersist(object $event): void
            {
                if ($this->armed && method_exists($event, 'getObject') && $event->getObject() instanceof CourseOfflineAction) {
                    throw new \RuntimeException('Arret entre les deux ecritures.');
                }
            }
        };
        $this->client->disableReboot();
        $this->em()->getEventManager()->addEventListener(Events::prePersist, $listener);
        $send();
        self::assertResponseStatusCodeSame(500);
        self::assertSame(0, $this->rows(CourseOfflineAction::class, $user));
        // Le ticket n'est pas reste sans son constat: renvoyee, la photo serait refusee comme deja envoyee.
        self::assertSame($before, $this->rows(CourseReceipt::class, $user));
        $listener->armed = false;
        $this->em()->clear();
        $send();
        self::assertResponseIsSuccessful();
        self::assertSame('applied', json_decode((string) $this->client->getResponse()->getContent(), true)['outcome']);
        self::assertSame($before + 1, $this->rows(CourseReceipt::class, $user));
        array_map('unlink', glob($path . '*') ?: []);
    }

    /** « L'archiver quand même »: le choix applique et le conflit regle vont ensemble. */
    public function testAChoiceAndItsConflictAreSavedTogetherOrNotAtAll(): void
    {
        [$user, $fixture] = $this->account('choix-ensemble');
        $manager = $this->em();
        $list = (new CourseShoppingList())->setUser($user)->setName('Nom du serveur');
        $manager->persist($list);
        $container = static::getContainer();
        $conflicts = $container->get(CourseOfflineConflicts::class);
        $conflict = $conflicts->record($user, CourseOfflineConflict::KIND_EDITED, ['id' => 'c-1', 'op' => 'list.archive'], time() * 1000, CourseOfflineConflict::TARGET_LIST, $list->getPublicId(), 'Liste', null, 'Archivée', 'Modifiée', null, []);
        $manager->flush();
        $listener = new class() {
            public function preUpdate(object $event): void
            {
                if (method_exists($event, 'getObject') && $event->getObject() instanceof CourseOfflineConflict) {
                    throw new \RuntimeException('Arret entre les deux ecritures.');
                }
            }
        };
        $manager->getEventManager()->addEventListener(Events::preUpdate, $listener);
        try {
            $conflicts->resolve($user, $conflict, CourseOfflineConflict::MINE);
            self::fail('Le reglage du conflit aurait du echouer.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Arret entre les deux ecritures.', $exception->getMessage());
        }
        $connection = $manager->getConnection();
        self::assertFalse($connection->isTransactionActive());
        // La liste n'est pas archivee alors que le conflit attend toujours.
        self::assertSame([['archived' => 0]], $connection->fetchAllAssociative('SELECT archived_at IS NOT NULL AS archived FROM course_shopping_list WHERE public_id = ?', [$list->getPublicId()]));
    }

    public function testAnActionAndItsReceiptAreSavedTogetherOrNotAtAll(): void
    {
        [$user] = $this->account('ensemble');
        $manager = $this->em();
        $products = $this->rows(CourseProduct::class, $user);
        // L'enregistrement de l'accuse de reception echoue (comme un arret de PHP entre les deux ecritures).
        $listener = new class() {
            public bool $armed = true;

            public function prePersist(object $event): void
            {
                if ($this->armed && method_exists($event, 'getObject') && $event->getObject() instanceof CourseOfflineAction) {
                    throw new \RuntimeException('Arret entre les deux ecritures.');
                }
            }
        };
        $manager->getEventManager()->addEventListener(Events::prePersist, $listener);
        $replay = static::getContainer()->get(CourseOfflineReplay::class);
        foreach ([
            ['id' => 'e-1', 'at' => self::moment(-60), 'op' => 'list.create', 'tempId' => 'tmp-liste', 'name' => 'Une seule fois'],
            ['id' => 'e-2', 'at' => self::moment(-50), 'op' => 'product.create', 'tempId' => 'tmp-p', 'fields' => ['name' => 'PRODUIT UNE FOIS', 'defaultUnit' => 'piece']],
        ] as $action) {
            try {
                $replay->replay($this->user('ensemble'), [$action]);
                self::fail('L\'ecriture de l\'accuse aurait du echouer.');
            } catch (\RuntimeException $exception) {
                self::assertSame('Arret entre les deux ecritures.', $exception->getMessage());
            }
        }
        $listener->armed = false;
        $manager->clear();
        // Rien n'est reste: l'appareil renverra l'action, et elle ne sera faite qu'une fois.
        self::assertSame(0, $this->rows(CourseShoppingList::class, $user));
        self::assertSame($products, $this->rows(CourseProduct::class, $user));
        self::assertSame(0, $this->rows(CourseOfflineAction::class, $user));
        self::assertFalse($manager->getConnection()->isTransactionActive());
    }

    public function testAnUntypedArticleInAnArchivedFamilyCanStillBeCorrectedOffline(): void
    {
        [$user, $fixture] = $this->account('archivee');
        $piles = $fixture->articles['piles']->getPublicId();
        $product = $this->product($user, $piles);
        $family = $product->getCategory();
        self::assertNotNull($family);
        $family->archive();
        $this->em()->flush();
        $result = $this->replay([
            ['id' => 'f-1', 'at' => self::moment(-60), 'op' => 'product.edit', 'target' => $piles, 'fields' => ['brand' => 'Duracell'], 'base' => ['brand' => '']],
        ]);
        self::assertSame(['f-1'], $result['applied']);
        self::assertSame([], $result['rejected']);
        $product = $this->product($user, $piles);
        self::assertSame('Duracell', $this->secret($product->getEncryptedBrand()));
        // La famille que le formulaire ne montrait pas n'a pas bouge.
        self::assertSame($family->getPublicId(), $product->getCategory()?->getPublicId());
    }

    public function testRestoringADeletedArticleWithAChangeThatIsRefusedRestoresNothing(): void
    {
        [$user, $fixture] = $this->account('retablir');
        $piles = $fixture->articles['piles']->getPublicId();
        $managed = $this->product($user, $piles);
        static::getContainer()->get(CourseProductManager::class)->remove($this->user('retablir'), $managed);
        $this->em()->flush();
        self::assertTrue($this->product($user, $piles)->isArchived());
        // Modifie sans reseau alors qu'il a ete supprime entre-temps; la modification elle-meme est refusable (nom
        // vide).
        $result = $this->replay([
            ['id' => 'r-1', 'at' => self::moment(-60), 'op' => 'product.edit', 'target' => $piles, 'fields' => ['name' => '', 'brand' => 'Duracell'], 'base' => ['name' => 'PILES LR06 X8', 'brand' => '']],
        ]);
        self::assertSame(['r-1'], array_column($result['conflicted'], 'id'));
        $conflicts = static::getContainer()->get(CourseOfflineConflicts::class);
        $conflict = static::getContainer()->get(CourseOfflineConflictRepository::class)->findOpenForUser($this->user('retablir'))[0];
        self::assertSame(CourseOfflineConflict::KIND_DELETED, $conflict->getKind());
        $error = $conflicts->resolve($this->user('retablir'), $conflict, CourseOfflineConflict::MINE);
        self::assertNotNull($error);
        // Rien n'a ete retabli a moitie: l'article est toujours supprime, et « ma valeur » reste proposee.
        self::assertTrue($this->product($user, $piles)->isArchived());
        $rows = $conflicts->open($this->user('retablir'));
        self::assertCount(1, $rows);
        self::assertTrue($rows[0]['canMine']);
    }

    public function testMyValueOnAFamilyConflictSaysSoWhenTheArticleGotATypeSince(): void
    {
        [$user, $fixture] = $this->account('famille');
        $piles = $fixture->articles['piles']->getPublicId();
        $product = $this->product($user, $piles);
        $before = (string) $product->getCategory()?->getPublicId();
        $families = [];
        foreach ($this->em()->getRepository(\App\Entity\CourseCategory::class)->findBy(['user' => $this->user('famille')]) as $category) {
            $families[$category->getName()] = $category;
        }
        // Sur le serveur, la famille a change entre-temps; sans reseau, une autre a ete choisie: conflit.
        $product->setCategory($families['Boissons']);
        $this->em()->flush();
        $wanted = $families['Entretien & Maison']->getPublicId();
        $result = $this->replay([
            ['id' => 'm-1', 'at' => self::moment(-60), 'op' => 'product.edit', 'target' => $piles, 'fields' => ['category' => $wanted, 'subcategory' => ''], 'base' => ['category' => $before, 'subcategory' => '']],
        ]);
        self::assertSame(['m-1'], array_column($result['conflicted'], 'id'));
        // Depuis, l'article a recu un type de produit: sa famille est celle du type.
        $managed = $this->product($user, $piles);
        static::getContainer()->get(CourseProductOrganizer::class)->assign($this->user('famille'), $managed, 'Piles');
        $this->em()->flush();
        $conflicts = static::getContainer()->get(CourseOfflineConflicts::class);
        $conflict = static::getContainer()->get(CourseOfflineConflictRepository::class)->findOpenForUser($this->user('famille'))[0];
        $error = $conflicts->resolve($this->user('famille'), $conflict, CourseOfflineConflict::MINE);
        // « Votre choix a été appliqué » serait faux: rien n'a change, et l'ecran le dit.
        self::assertNotNull($error);
        self::assertStringContainsString('type', (string) $error);
        self::assertTrue($conflict->isOpen());
        self::assertSame($families['Boissons']->getPublicId(), $this->product($user, $piles)->getCategory()?->getPublicId());
    }

    // Outils.

    /** @return array{0: User, 1: CatalogueFixture} un compte connecte, son catalogue, et le jeton de ses gestes */
    private function account(string $username): array
    {
        $manager = $this->em();
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $container = static::getContainer();
        $fixture = new CatalogueFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses');
        $this->token = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];

        return [$user, $fixture];
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>
     */
    private function replay(array $actions): array
    {
        return $this->json('/courses/shop/replay', ['actions' => $actions]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function json(string $url, array $body): array
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function user(string $username): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['username' => $username]) ?? throw new \LogicException('Compte absent.');
    }

    /** @param class-string $class */
    private function rows(string $class, User $user): int
    {
        return (int) $this->em()->createQuery(sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.user = :user', $class))->setParameter('user', $this->user($user->getUsername()))->getSingleScalarResult();
    }

    /** L'article tel qu'il est enregistre maintenant. */
    private function product(User $user, string $publicId): CourseProduct
    {
        $this->em()->clear();

        return $this->em()->getRepository(CourseProduct::class)->findOneBy(['publicId' => $publicId, 'user' => $this->user($user->getUsername())]) ?? throw new \LogicException('Article absent.');
    }

    /** @return list<float> les prix vus en rayon gardes pour un article */
    private function shelfPrices(User $user, string $publicId): array
    {
        $rows = $this->em()->getRepository(CoursePriceObservation::class)->findBy(['product' => $this->product($user, $publicId), 'source' => CoursePriceObservation::SOURCE_SHELF]);

        return array_values(array_map(static fn (CoursePriceObservation $row): float => $row->getUnitPrice(), $rows));
    }

    private function secret(?string $encrypted): ?string
    {
        return $encrypted !== null ? static::getContainer()->get(BankEncryptionService::class)->decrypt($encrypted) : null;
    }

    /** Il y a tant de secondes, mais jamais hier: juste apres minuit, minuit. */
    private static function earlierToday(int $seconds): string
    {
        return self::moment(-min($seconds, time() - (int) strtotime('today')));
    }

    private static function moment(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.000Z';
    }
}
