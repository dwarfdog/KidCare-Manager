<?php

namespace App\Tests\Functional;

use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Un geste fait en ligne, recu par le serveur, dont la reponse s'est perdue: l'appareil le garde et le renvoie.
 *
 * Il est reconnu (jamais refait, jamais pris pour celui d'un autre appareil) et le geste fait ensuite n'est jamais
 * perdu. Meme regle pour un prix vu en rayon et les reglages d'une fiche. Heure d'un geste: jamais apres celle du
 * serveur, et dans un envoi, dans l'ordre ou ils ont ete faits. Le navigateur: tests/e2e/shop-lost-answers.spec.js.
 * Donnees fictives.
 */
final class CourseLostAnswerTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token = '';
    private string $list = '';
    private string $line = '';
    private CatalogueFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $manager = $this->em();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $user = (new User())->setUsername('perdu')->setPassword('test-password')->setEmail('perdu@example.test')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $container = static::getContainer();
        $this->fixture = new CatalogueFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses');
        $this->token = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        $state = $this->json('/courses/shop/add', ['key' => 'g' . $this->fixture->types['Mimolette']->getPublicId(), 'id' => 's-1', 'at' => self::moment(-600), 'now' => self::moment(0)]);
        [$this->list, $this->line] = [$state['list']['id'], $state['items'][0]['id']];
    }

    /** La coche a mis quatre secondes a arriver; decochee 1,2 seconde apres, sa reponse perdue. */
    public function testALaterUntickIsNotLostWhenTheAnswerToTheTickWas(): void
    {
        self::assertTrue($this->online(['checked' => true], ['check' => 't-1'], -4, -4)['items'][0]['checked']);
        $result = $this->replay([
            ['id' => 't-1', 'at' => self::moment(-4.0), 'op' => 'check', 'list' => $this->list, 'item' => $this->line],
            ['id' => 't-2', 'at' => self::moment(-2.8), 'op' => 'uncheck', 'list' => $this->list, 'item' => $this->line],
        ]);
        self::assertSame([['t-1', 't-2'], []], [$result['applied'], $result['rejected']]);
        self::assertFalse($result['lists'][$this->list]['items'][0]['checked']);
    }

    /**
     * @dataProvider gestures
     *
     * @param array<string, mixed> $body    corps du geste en ligne
     * @param array<string, mixed> $gesture le meme, tel que la file le garde
     * @param array<string, mixed> $newer   le geste d'un autre appareil, fait entre-temps
     */
    public function testAGestureWhoseAnswerWasLostIsRecognisedAndTouchesNothingAnymore(array $body, array $gesture, array $newer, string $field, mixed $kept): void
    {
        $this->online($body, [$gesture['op'] => 'p-1']);
        self::assertResponseIsSuccessful();
        if ($newer !== []) {
            $this->online($newer);
        }
        $result = $this->replay([['id' => 'p-1', 'at' => self::moment(-1), 'list' => $this->list, 'item' => $this->line] + $gesture]);
        self::assertSame([['p-1'], []], [$result['applied'], $result['rejected']]);
        $items = $result['lists'][$this->list]['items'];
        self::assertEquals($kept, $field === '' ? count($items) : $items[0][$field]);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: mixed}>
     */
    public static function gestures(): iterable
    {
        yield 'coche' => [['checked' => true], ['op' => 'check'], [], 'checked', true];
        yield 'quantité' => [['quantity' => 3], ['op' => 'qty', 'quantity' => 3], ['quantity' => 5], 'qty', 5];
        yield 'unité' => [['unit' => 'kg'], ['op' => 'unit', 'unit' => 'kg'], ['unit' => 'g'], 'unit', 'g'];
        yield 'article' => [['article' => ''], ['op' => 'article', 'article' => null], [], 'article', null];
        yield 'retrait' => [['remove' => true], ['op' => 'remove'], [], '', 0];
    }

    /** La requete d'origine arrive apres que la file l'a deja rejouee: elle ne defait pas le geste suivant. */
    public function testTheFirstRequestArrivingAfterItsReplayIsIgnored(): void
    {
        $this->replay([
            ['id' => 'l-1', 'at' => self::moment(-9), 'op' => 'qty', 'list' => $this->list, 'item' => $this->line, 'quantity' => 3],
            ['id' => 'l-2', 'at' => self::moment(-8), 'op' => 'qty', 'list' => $this->list, 'item' => $this->line, 'quantity' => 4],
        ]);
        self::assertEquals(4, $this->online(['quantity' => 3], ['qty' => 'l-1'], -9)['items'][0]['qty']);
        self::assertResponseIsSuccessful();
        // Sans identifiant: le geste est applique.
        self::assertEquals(6, $this->online(['quantity' => 6])['items'][0]['qty']);
    }

    /** Prix vu en rayon et reglages de fiche: recus, reponse perdue, puis rejoues par la file. */
    public function testAShelfPriceOrACardChangeSentAgainIsDoneOnlyOnce(): void
    {
        $product = $this->fixture->articles['mimolette']->getPublicId();
        $offer = ['store' => $this->fixture->stores['Lidl']->getPublicId(), 'price' => '2,10', 'promo' => true, 'until' => (new \DateTimeImmutable('+3 days'))->format('Y-m-d')];
        $this->json('/courses/products/' . $product . '/shelf-price', $offer, 'r-1');
        self::assertResponseIsSuccessful();
        self::assertSame(['r-1'], $this->replay([['id' => 'r-1', 'at' => self::moment(-1), 'op' => 'shelf.price', 'product' => $product] + $offer])['applied']);
        $this->json('/courses/products/' . $product . '/shelf-price', $offer, 'r-1');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->em()->getRepository(CourseOffer::class)->count([]));
        // Un prix refuse n'est pas retenu comme recu: corrige, il s'enregistre.
        $this->json('/courses/products/' . $product . '/shelf-price', ['price' => 'x'] + $offer, 'r-2');
        self::assertResponseStatusCodeSame(422);
        $this->json('/courses/products/' . $product . '/shelf-price', ['price' => '2,20'] + $offer, 'r-2');
        self::assertSame(2, $this->em()->getRepository(CourseOffer::class)->count([]));

        // Un type renomme comme un autre rejoint sa fiche: le rejeu ne dit pas « cette fiche n'existe plus », et la
        // suite de la file suit.
        $emmental = 'g' . $this->fixture->types['Emmental']->getPublicId();
        $answer = $this->form('/courses/card/' . $emmental . '/settings', ['name' => 'Mimolette'], 'r-3');
        self::assertNotSame($emmental, $answer['key']);
        $result = $this->replay([
            ['id' => 'r-3', 'at' => self::moment(-2), 'op' => 'type.edit', 'target' => $emmental, 'fields' => ['name' => 'Mimolette'], 'base' => ['name' => 'Emmental']],
            ['id' => 'r-4', 'at' => self::moment(-1), 'op' => 'type.edit', 'target' => $emmental, 'fields' => ['name' => 'Mimolettes'], 'base' => ['name' => 'Mimolette']],
        ]);
        self::assertSame([['r-3', 'r-4'], [], 0], [$result['applied'], $result['conflicted'], $result['conflicts']]);

        // Un article corrige, puis un autre supprime.
        $milk = $this->fixture->articles['lait']->getPublicId();
        $this->form('/courses/card/g' . $this->fixture->types['Lait demi-écrémé']->getPublicId() . '/article/' . $milk, ['brand' => 'Marque A'], 'r-5');
        self::assertResponseIsSuccessful();
        $this->form('/courses/card/g' . $this->fixture->types['Lait demi-écrémé']->getPublicId() . '/article/' . $milk, ['brand' => 'Marque B']);
        self::assertSame(['r-5'], $this->replay([['id' => 'r-5', 'at' => self::moment(-1), 'op' => 'product.edit', 'target' => $milk, 'fields' => ['brand' => 'Marque A'], 'base' => ['brand' => 'Milbona']]])['applied']);
        $created = $this->replay([['id' => 'r-6', 'at' => self::moment(-1), 'op' => 'product.create', 'tempId' => 'tmp-p', 'fields' => ['name' => 'JAMAIS ACHETE', 'defaultUnit' => 'piece']]])['idMap']['tmp-p'];
        $this->form('/courses/products/' . $created . '/delete', [], 'r-7');
        self::assertResponseIsSuccessful();
        $result = $this->replay([['id' => 'r-7', 'at' => self::moment(-1), 'op' => 'product.delete', 'target' => $created, 'base' => ['brand' => '']]]);
        self::assertSame([['r-7'], 0], [$result['applied'], $result['conflicts']]);
        self::assertNull($this->em()->getRepository(CourseProduct::class)->findOneBy(['publicId' => $created]));
    }

    /**
     * Un telephone en avance de presque cinq minutes, page gardee sans « now »: il ne bloque pas le geste fait ensuite.
     */
    public function testAGestureIsNeverDatedAfterTheServerClock(): void
    {
        self::assertSame(['a-1'], $this->replay([['id' => 'a-1', 'at' => self::moment(290), 'op' => 'check', 'list' => $this->list, 'item' => $this->line]], false)['applied']);
        self::assertSame(['a-2'], $this->replay([['id' => 'a-2', 'at' => self::moment(1), 'op' => 'uncheck', 'list' => $this->list, 'item' => $this->line]])['applied']);
    }

    /** L'horloge du telephone a ete remise a l'heure entre deux gestes: l'ordre de la file reste celui des gestes. */
    public function testOneBatchKeepsTheOrderInWhichItWasMade(): void
    {
        $result = $this->replay([
            ['id' => 'o-1', 'at' => self::moment(-10), 'op' => 'add', 'list' => $this->list, 'tempId' => 'tmp-o', 'key' => 'g' . $this->fixture->types['Emmental']->getPublicId(), 'quantity' => 1],
            ['id' => 'o-2', 'at' => self::moment(-100), 'op' => 'check', 'list' => $this->list, 'item' => 'tmp-o'],
        ]);
        self::assertSame([['o-1', 'o-2'], []], [$result['applied'], $result['rejected']]);
        self::assertTrue(array_column($result['lists'][$this->list]['items'], 'checked', 'id')[$result['idMap']['tmp-o']]);

        // Deux prix du meme jour pour le meme article: le second corrige le premier.
        $price = ['op' => 'shelf.price', 'product' => $this->fixture->articles['lait']->getPublicId(), 'store' => $this->fixture->stores['Lidl']->getPublicId()];
        $result = $this->replay([['id' => 'o-3', 'at' => self::moment(-1), 'price' => '1,10'] + $price, ['id' => 'o-4', 'at' => self::moment(-3), 'price' => '1,20'] + $price]);
        self::assertSame([['o-3', 'o-4'], 0], [$result['applied'], $result['conflicts']]);
    }

    /**
     * Une longue file part en deux lots, le premier trois secondes en route, le second aussitot: le geste fait une
     * seconde apres l'autre reste le dernier.
     *
     * De meme a la milliseconde pres: le dernier fait l'emporte.
     */
    public function testTheLastGestureWinsAcrossTwoBatchesAndWithinTheSameInstant(): void
    {
        $qty = fn (string $id, string $at, int $quantity): array => ['id' => $id, 'at' => $at, 'op' => 'qty', 'list' => $this->list, 'item' => $this->line, 'quantity' => $quantity];
        $first = $this->json('/courses/shop/replay', ['actions' => [$qty('b-1', self::moment(-65), 3)], 'now' => self::moment(-3)]);
        $second = $this->json('/courses/shop/replay', ['actions' => [$qty('b-2', self::moment(-64), 4)], 'now' => self::moment(0), 'shift' => $first['shift'] ?? null, 'want' => [$this->list]]);
        self::assertSame([['b-2'], []], [$second['applied'], $second['rejected']]);
        self::assertEquals(4, $second['lists'][$this->list]['items'][0]['qty']);

        $same = self::moment(-30);
        self::assertSame(['b-3', 'b-4'], $this->replay([$qty('b-3', $same, 5), $qty('b-4', $same, 6)], false)['applied']);
        $last = $this->replay([$qty('b-5', $same, 7), ['op' => 'remove', 'id' => 'b-6'] + $qty('b-6', $same, 0)], false);
        self::assertSame([['b-5', 'b-6'], []], [$last['applied'], $last['rejected']]);
        self::assertSame([], $last['lists'][$this->list]['items']);
    }

    /**
     * Un retrait fait sans reseau, plus ancien qu'un changement de la meme ligne: refuse, la ligne reste, et l'ecran le
     * dit.
     *
     * @dataProvider laterChanges
     *
     * @param array<string, mixed> $change
     */
    public function testAnOlderRemovalIsRefusedWhenTheLineWasChangedSince(array $change, string $field, mixed $kept): void
    {
        $this->online($change);
        self::assertResponseIsSuccessful();
        $result = $this->replay([['id' => 'r-1', 'at' => self::moment(-60), 'op' => 'remove', 'list' => $this->list, 'item' => $this->line]]);
        self::assertSame([], $result['applied']);
        self::assertSame('conflict', $result['rejected'][0]['reason']);
        self::assertStringContainsString('» reste dans la liste : votre retrait n\'a pas été appliqué, car cette ligne a été modifiée depuis.', $result['rejected'][0]['message']);
        self::assertStringStartsWith('« ' . $result['lists'][$this->list]['items'][0]['name'] . ' »', $result['rejected'][0]['message']);
        self::assertCount(1, $result['lists'][$this->list]['items']);
        self::assertEquals($kept, $result['lists'][$this->list]['items'][0][$field]);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: mixed}> */
    public static function laterChanges(): iterable
    {
        yield 'quantité' => [['quantity' => 5], 'qty', 5];
        yield 'coche' => [['checked' => true], 'checked', true];
        yield 'unité' => [['unit' => 'kg'], 'unit', 'kg'];
        yield 'article' => [['article' => ''], 'article', null];
    }

    /**
     * Une ligne retiree reste retiree: le changement recu ensuite, meme fait plus tard, n'est pas applique, et le
     * message nomme la ligne.
     *
     * Sans nom dans le geste, le message reste complet. Un second retrait dit seulement que la ligne n'y est plus.
     */
    public function testALaterChangeOnARemovedLineIsNotAppliedAndTheMessageNamesTheLine(): void
    {
        $this->online(['remove' => true], ['remove' => 'm-1'], -60);
        self::assertResponseIsSuccessful();
        $gesture = ['at' => self::moment(-10), 'list' => $this->list, 'item' => $this->line];
        $result = $this->replay([
            ['id' => 'm-2', 'op' => 'qty', 'quantity' => 4, 'label' => 'Mimolette'] + $gesture,
            ['id' => 'm-3', 'op' => 'check'] + $gesture,
            ['id' => 'm-4', 'op' => 'remove', 'label' => 'Mimolette'] + $gesture,
        ]);
        self::assertSame([], $result['applied']);
        self::assertSame(['missing', 'missing', 'missing'], array_column($result['rejected'], 'reason'));
        self::assertSame([
            'La ligne « Mimolette » a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.',
            'Une ligne a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.',
            'La ligne « Mimolette » n\'était déjà plus dans la liste.',
        ], array_column($result['rejected'], 'message'));
        self::assertSame([], $result['lists'][$this->list]['items']);
    }

    /**
     * Le retrait fait apres le changement s'applique, que le changement ait ete fait ailleurs ou par le meme appareil.
     */
    public function testARemovalMadeAfterTheChangeStillApplies(): void
    {
        $this->online(['quantity' => 5], ['qty' => 'n-1'], -30);
        $this->online(['checked' => true], ['check' => 'n-2'], -20);
        $result = $this->replay([
            ['id' => 'n-3', 'at' => self::moment(-12), 'op' => 'qty', 'list' => $this->list, 'item' => $this->line, 'quantity' => 6],
            ['id' => 'n-4', 'at' => self::moment(-10), 'op' => 'remove', 'list' => $this->list, 'item' => $this->line],
        ]);
        self::assertSame([['n-3', 'n-4'], []], [$result['applied'], $result['rejected']]);
        self::assertSame([], $result['lists'][$this->list]['items']);
    }

    /** Ajoute encore depuis un autre appareil: la quantite de la ligne a change, le retrait plus ancien est refuse. */
    public function testAnOlderRemovalIsRefusedWhenTheProductWasAddedAgainSince(): void
    {
        $line = $this->json('/courses/shop/add', ['list' => $this->list, 'key' => 'g' . $this->fixture->types['Emmental']->getPublicId(), 'quantity' => 1, 'id' => 'e-1', 'at' => self::moment(-90), 'now' => self::moment(0)])['items'];
        $id = array_values(array_diff(array_column($line, 'id'), [$this->line]))[0];
        $this->json('/courses/shop/add', ['list' => $this->list, 'key' => 'g' . $this->fixture->types['Emmental']->getPublicId(), 'quantity' => 2]);
        $result = $this->replay([['id' => 'e-2', 'at' => self::moment(-60), 'op' => 'remove', 'list' => $this->list, 'item' => $id]]);
        self::assertSame('conflict', $result['rejected'][0]['reason'] ?? null);
        self::assertEquals(3, array_column($result['lists'][$this->list]['items'], 'qty', 'id')[$id]);
    }

    /** En ligne aussi, l'ecran dit que la ligne a ete retiree ailleurs, avec le message de la file sans reseau. */
    public function testAnOnlineChangeOnARemovedLineSaysSoLikeTheQueue(): void
    {
        self::assertArrayNotHasKey('note', $this->online(['remove' => true]));
        foreach ([[['quantity' => 4], ' a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.'], [['checked' => true], ' a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.'], [['remove' => true], ' n\'était déjà plus dans la liste.']] as [$body, $end]) {
            $state = $this->online($body + ['label' => 'Mimolette']);
            self::assertResponseIsSuccessful();
            self::assertSame(['reason' => 'missing', 'message' => 'La ligne « Mimolette »' . $end], $state['note'] ?? null);
            self::assertSame([], $state['items']);
        }
    }

    /**
     * Premier ajout, sans liste en cours, recu mais sans reponse: la liste creee par l'appareil et celle du serveur
     * n'en font qu'une.
     */
    public function testTheListMadeByAFirstAddWhoseAnswerWasLostIsTakenOver(): void
    {
        $key = fn (string $name): string => 'g' . $this->fixture->types[$name]->getPublicId();
        $this->json('/courses/shop/lists/' . $this->list, ['completed' => true]);
        $made = $this->json('/courses/shop/add', ['key' => $key('Emmental'), 'id' => 'f-1', 'at' => self::moment(-60), 'now' => self::moment(0)])['list']['id'];
        self::assertNotSame($this->list, $made);
        $batch = [
            ['id' => 'f-0', 'at' => self::moment(-59), 'op' => 'list.create', 'tempId' => 'tmp-f', 'name' => 'Courses', 'first' => 'f-1'],
            ['id' => 'f-1', 'at' => self::moment(-60), 'op' => 'add', 'list' => 'tmp-f', 'tempId' => 'tmp-l1', 'key' => $key('Emmental')],
            ['id' => 'f-2', 'at' => self::moment(-50), 'op' => 'add', 'list' => 'tmp-f', 'tempId' => 'tmp-l2', 'key' => $key('Mimolette')],
        ];
        foreach ([1, 2] as $turn) {
            $result = $this->replay($batch);
            self::assertSame([['f-0', 'f-1', 'f-2'], []], [$result['applied'], $result['rejected']], 'envoi ' . $turn);
            self::assertSame($made, $result['idMap']['tmp-f']);
            self::assertEquals([1, 1], array_column($result['lists'][$made]['items'], 'qty'));
            self::assertSame(2, $this->em()->getRepository(CourseShoppingList::class)->count([]));
        }
        // Ajout jamais recu: la liste est creee.
        $result = $this->replay([['id' => 'f-3', 'at' => self::moment(-9), 'op' => 'list.create', 'tempId' => 'tmp-g', 'name' => 'Courses', 'first' => 'f-4'], ['id' => 'f-4', 'at' => self::moment(-9), 'op' => 'add', 'list' => 'tmp-g', 'key' => $key('Emmental')]]);
        self::assertSame(['f-3', 'f-4'], $result['applied']);
        self::assertSame(3, $this->em()->getRepository(CourseShoppingList::class)->count([]));
    }

    /**
     * Un identifiant deja recu l'est pour tout le compte, meme sur une autre liste ou deux fois dans le meme envoi: la
     * suite passe.
     */
    public function testAnIdentifierAlreadyReceivedOnAnotherListDoesNotStopTheQueue(): void
    {
        $result = $this->replay([
            ['id' => 'u-1', 'at' => self::moment(-9), 'op' => 'list.create', 'tempId' => 'tmp-u', 'name' => 'Autre'],
            ['id' => 's-1', 'at' => self::moment(-8), 'op' => 'add', 'list' => 'tmp-u', 'label' => 'Bougies'],
            ['id' => 'u-1', 'at' => self::moment(-8), 'op' => 'list.create', 'tempId' => 'tmp-u', 'name' => 'Autre'],
            ['id' => 'u-2', 'at' => self::moment(-7), 'op' => 'qty', 'list' => $this->list, 'item' => $this->line, 'quantity' => 6],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([['u-1', 's-1', 'u-1', 'u-2'], []], [$result['applied'], $result['rejected']]);
        self::assertEquals(6, $result['lists'][$this->list]['items'][0]['qty']);
        self::assertSame(2, $this->em()->getRepository(CourseShoppingList::class)->count([]));
    }

    /**
     * Une action que le serveur ne peut pas enregistrer est refusee, dite sur « Conflits » une seule fois, et les
     * autres passent.
     */
    public function testAnActionThatCannotBeProcessedIsRefusedAndTheOthersGoOn(): void
    {
        $this->broken("course_shop_gesture WHEN NEW.gesture_id = 'k-3'", 'UNIQUE constraint failed: essai');
        $this->broken("course_offline_action WHEN NEW.action_id = 'k-5' AND NEW.outcome <> 'rejected'", 'UNIQUE constraint failed: essai');
        $line = ['list' => $this->list, 'item' => $this->line];
        $batch = [
            ['id' => 'k-1', 'at' => self::moment(-9), 'op' => 'qty', 'quantity' => 2] + $line,
            ['id' => 'k-2', 'at' => self::moment(-8), 'op' => 'add', 'list' => $this->list, 'tempId' => 'tmp-k', 'label' => 'Bougies'],
            ['id' => 'k-3', 'at' => self::moment(-7), 'op' => 'unit', 'unit' => 'kg'] + $line,
            ['id' => 'k-4', 'at' => self::moment(-6), 'op' => 'check', 'list' => $this->list, 'item' => 'tmp-k'],
            ['id' => 'k-5', 'at' => self::moment(-5), 'op' => 'list.create', 'tempId' => 'tmp-i', 'name' => 'Impossible'],
            ['id' => 'k-6', 'at' => self::moment(-4), 'op' => 'list.create', 'tempId' => 'tmp-p', 'name' => 'Possible'],
            ['id' => 'k-7', 'at' => self::moment(-3), 'op' => 'add', 'list' => 'tmp-p', 'label' => 'Allumettes'],
            ['id' => 'k-8', 'at' => self::moment(-2), 'op' => 'qty', 'quantity' => 5] + $line,
        ];
        foreach ([1, 2] as $turn) {
            $result = $this->replay($batch);
            self::assertResponseIsSuccessful('envoi ' . $turn);
            self::assertSame(['k-1', 'k-2', 'k-4', 'k-6', 'k-7', 'k-8'], $result['applied']);
            self::assertSame([['k-3', 'error'], ['k-5', 'error']], array_map(static fn (array $row): array => [$row['id'], $row['reason']], $result['rejected']));
            self::assertStringContainsString('n\'a pas pu traiter votre modification sur « Mimolette » : elle n\'a pas été enregistrée', $result['rejected'][0]['message']);
            self::assertSame(2, $result['conflicts']);
            $items = array_column($result['lists'][$this->list]['items'], null, 'name');
            self::assertTrue($items['Bougies']['checked']);
            $other = array_values(array_filter($items, static fn (array $one): bool => $one['name'] !== 'Bougies'))[0];
            self::assertSame([5.0, 'piece'], [(float) $other['qty'], $other['unit']]);
            self::assertSame(['Allumettes'], array_column($result['lists'][$result['idMap']['tmp-p']]['items'], 'name'));
        }
        $this->client->request('GET', '/courses/conflicts');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'n\'a pas pu traiter cette action');
    }

    /** Base verrouillee: ce n'est pas un refus. L'envoi echoue, et le meme lot passe ensuite entier. */
    public function testALockedDatabaseRefusesNothing(): void
    {
        $this->broken("course_shop_gesture WHEN NEW.gesture_id = 'v-1'", 'database is locked');
        $batch = [['id' => 'v-1', 'at' => self::moment(-9), 'op' => 'qty', 'quantity' => 3, 'list' => $this->list, 'item' => $this->line]];
        $this->replay($batch);
        self::assertResponseStatusCodeSame(503);
        $this->em()->getConnection()->executeStatement('DROP TRIGGER panne_1');
        $result = $this->replay($batch);
        self::assertSame([['v-1'], [], 0], [$result['applied'], $result['rejected'], $result['conflicts']]);
    }

    private int $triggers = 0;

    /** Fait echouer un enregistrement dans la base, avec ce message. */
    private function broken(string $on, string $message): void
    {
        $this->em()->getConnection()->executeStatement(sprintf('CREATE TRIGGER panne_%d BEFORE INSERT ON %s BEGIN SELECT RAISE(ABORT, \'%s\'); END', ++$this->triggers, $on, $message));
    }

    /**
     * Un geste sur la ligne, en ligne, comme l'ecran l'envoie.
     *
     * @param array<string, mixed>  $body
     * @param array<string, string> $ids
     * @return array<string, mixed>
     */
    private function online(array $body, array $ids = [], float $at = 0, float $now = 0): array
    {
        return $this->json('/courses/shop/lists/' . $this->list . '/items/' . $this->line, $body + ($ids !== [] ? ['ids' => $ids, 'at' => self::moment($at), 'now' => self::moment($now)] : []));
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>
     */
    private function replay(array $actions, bool $clock = true): array
    {
        return $this->json('/courses/shop/replay', ['actions' => $actions] + ($clock ? ['now' => self::moment(0)] : []));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function json(string $url, array $body, ?string $action = null): array
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] + ($action !== null ? ['HTTP_X_MAISONNEE_ACTION' => $action] : []), (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function form(string $url, array $fields, ?string $action = null): array
    {
        $this->client->request('POST', $url, $fields + ['_token' => $this->token], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] + ($action !== null ? ['HTTP_X_MAISONNEE_ACTION' => $action] : []));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private static function moment(float $seconds): string
    {
        return (new \DateTimeImmutable('@' . sprintf('%.3F', microtime(true) + $seconds)))->format('Y-m-d\TH:i:s.v\Z');
    }
}
