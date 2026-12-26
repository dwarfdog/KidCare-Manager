<?php

namespace App\Tests\Functional;

use App\Entity\CourseLabelReading;
use App\Entity\CourseOffer;
use App\Entity\CourseOfflineAction;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseStoreManager;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Ce qu'un appareil envoie alors que le compte a change depuis: gestes d'une liste qui ecrivent la meme valeur, coche
 * et quantite, article disparu, article ou magasin reuni a un autre avant un prix en rayon ou une etiquette.
 *
 * Tout est invente.
 */
final class CourseMergedWhileOfflineTest extends WebTestCase
{
    private const NEWER = '« Mimolette » a été modifié plus récemment depuis un autre appareil : votre modification n\'a pas été appliquée.';

    private KernelBrowser $client;
    private string $token = '';
    private string $list = '';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $metadata = $this->em()->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->em());
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    // Quantite, unite, ajout; article et type.

    public function testAnOlderQuantityOrUnitDoesNotReplaceALaterAddition(): void
    {
        [, $line] = $this->listWith(2);
        // Ajoute depuis un autre appareil: 2 + 3.
        self::assertSame(5, $this->add(3)['items'][0]['qty']);
        $result = $this->replay([
            ['id' => 'q-1', 'at' => self::moment(-300), 'op' => 'qty', 'list' => $this->list, 'item' => $line, 'quantity' => 4],
            ['id' => 'q-2', 'at' => self::moment(-290), 'op' => 'unit', 'list' => $this->list, 'item' => $line, 'unit' => 'kg'],
        ]);
        self::assertSame([['conflict', self::NEWER], ['conflict', self::NEWER]], array_map(static fn (array $row): array => [$row['reason'], $row['message']], $result['rejected']));
        self::assertSame([5, 'piece'], [$result['lists'][$this->list]['items'][0]['qty'], $result['lists'][$this->list]['items'][0]['unit']]);
        // Fait apres l'ajout: applique. Un ajout ancien, lui, s'ajoute.
        $later = $this->replay([
            ['id' => 'q-3', 'at' => self::moment(-280), 'op' => 'add', 'list' => $this->list, 'tempId' => 'tmp-x', 'key' => $this->key('Mimolette'), 'quantity' => 1],
            ['id' => 'q-4', 'at' => self::moment(1), 'op' => 'qty', 'list' => $this->list, 'item' => $line, 'quantity' => 7],
        ]);
        self::assertSame([['q-3', 'q-4'], []], [$later['applied'], $later['rejected']]);
        self::assertSame(7, $later['lists'][$this->list]['items'][0]['qty']);
    }

    public function testAnOlderQuantityDoesNotReplaceALaterUnit(): void
    {
        [, $line] = $this->listWith(4);
        $this->post($this->item($line), ['unit' => 'g']);
        $result = $this->replay([['id' => 'u-1', 'at' => self::moment(-300), 'op' => 'qty', 'list' => $this->list, 'item' => $line, 'quantity' => 6]]);
        self::assertSame('conflict', $result['rejected'][0]['reason'] ?? null);
        self::assertSame([4, 'g'], [$result['lists'][$this->list]['items'][0]['qty'], $result['lists'][$this->list]['items'][0]['unit']]);
    }

    // Coche faite sans reseau, quantite changee ailleurs ensuite.

    public function testATickKeepsWhatWasTakenAndTheLaterAdditionStaysToTake(): void
    {
        [, $line] = $this->listWith(6);
        $this->add(3);
        $result = $this->replay([['id' => 'c-1', 'at' => self::moment(-300), 'op' => 'check', 'list' => $this->list, 'item' => $line, 'shown' => ['quantity' => 6, 'unit' => 'piece']]]);
        self::assertSame(['c-1'], $result['applied']);
        $state = $result['lists'][$this->list];
        self::assertSame([[3, false], [6, true]], $this->quantities($state));
        self::assertSame([2, 1], [$state['count'], $state['checked']]);
        self::assertSame('split', $result['notes'][0]['reason']);
        self::assertStringContainsString('6 cochés, comme sur votre écran, et une ligne de 3 à prendre.', $result['notes'][0]['message']);
        // La ligne prise garde son identifiant; les prix de la ligne a prendre sont ceux de 3, pas de 9.
        $rows = array_column($state['items'], null, 'checked');
        self::assertSame($line, $rows[1]['id']);
        self::assertNotEmpty($rows[0]['prices']);
        self::assertSame($rows[1]['prices'] !== [] ? array_keys($rows[1]['prices']) : [], array_keys($rows[0]['prices']));
        // Renvoyee: rien n'est separe une seconde fois. Un second ajout rejoint la ligne a prendre.
        $again = $this->replay([['id' => 'c-1', 'at' => self::moment(-300), 'op' => 'check', 'list' => $this->list, 'item' => $line, 'shown' => ['quantity' => 6, 'unit' => 'piece']]]);
        self::assertSame([[3, false], [6, true]], $this->quantities($again['lists'][$this->list]));
        self::assertSame([[4, false], [6, true]], $this->quantities($this->add(1)));
    }

    public function testATickAndALaterTypedQuantity(): void
    {
        // Augmentee: la difference reste a prendre.
        [, $line] = $this->listWith(6);
        $this->post($this->item($line), ['quantity' => 10]);
        $tick = ['at' => self::moment(-300), 'op' => 'check', 'list' => $this->list, 'item' => $line, 'shown' => ['quantity' => 6, 'unit' => 'piece']];
        self::assertSame([[4, false], [6, true]], $this->quantities($this->replay([['id' => 'c-2'] + $tick])['lists'][$this->list]));

        // Baissee: tout ce qui est demande est pris, a la derniere quantite.
        [, $line] = $this->listWith(6, 'Emmental');
        $this->post($this->item($line), ['quantity' => 4]);
        $lower = $this->replay([['id' => 'c-3', 'item' => $line, 'list' => $this->list] + $tick]);
        self::assertSame([[4, true]], $this->quantities($lower['lists'][$this->list]));
        self::assertSame([], $lower['notes']);

        // Quantite changee avant la coche, sans que l'ecran le montre: la coche vaut pour les 6 affiches.
        [, $line] = $this->listWith(6, 'Farine de blé');
        $this->post($this->item($line), ['quantity' => 9]);
        $after = $this->replay([['id' => 'c-4', 'at' => self::moment(5), 'item' => $line, 'list' => $this->list] + $tick]);
        self::assertSame([[3, false], [6, true]], $this->quantities($after['lists'][$this->list]));
    }

    // Type et article disparus.

    public function testATypeNoLongerOfferedIsRefusedWithoutNetworkAndOnline(): void
    {
        [$fixture, $line] = $this->listWith(1);
        $gone = 'g' . $fixture->types['Farine de blé']->getPublicId();
        $result = $this->replay([['id' => 't-1', 'at' => self::moment(1), 'op' => 'type', 'list' => $this->list, 'item' => $line, 'type' => $gone]]);
        self::assertSame([[], 'invalid'], [$result['applied'], $result['rejected'][0]['reason'] ?? null]);
        self::assertStringContainsString('Le type de produit choisi n\'est plus proposé pour cette ligne : « Mimolette »', $result['rejected'][0]['message']);
        $online = $this->post($this->item($line), ['type' => $gone]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('n\'est plus proposé pour cette ligne', $online['note']['message'] ?? '');
        self::assertSame($line, $online['items'][0]['id']);
        // Une unite inconnue ne passe pas pour un geste fait.
        self::assertSame('invalid', $this->replay([['id' => 't-2', 'at' => self::moment(2), 'op' => 'unit', 'list' => $this->list, 'item' => $line, 'unit' => 'seau']])['rejected'][0]['reason'] ?? null);
        $this->post($this->item($line), ['unit' => 'seau']);
        self::assertResponseStatusCodeSame(422);
        // Le type que la ligne a deja: rien a refuser.
        self::assertSame(['t-3'], $this->replay([['id' => 't-3', 'at' => self::moment(3), 'op' => 'type', 'list' => $this->list, 'item' => $line, 'type' => $this->key('Mimolette')]])['applied']);
    }

    public function testAnAdditionWhoseArticleIsGoneSaysSoOnlineAndLater(): void
    {
        [$fixture] = $this->listWith(1, 'Emmental');
        $article = $fixture->articles['mimolette-rapee']->getPublicId();
        $this->article($article)->archive();
        $this->em()->flush();
        $said = 'L\'article choisi n\'est plus au catalogue, ou il a changé de type de produit : « Mimolette » a été ajouté à votre liste sans cet article.';
        $body = ['id' => 'a-1', 'list' => $this->list, 'key' => $this->key('Mimolette'), 'article' => $article];
        self::assertSame($said, $this->post('/courses/shop/add', $body)['note']['message'] ?? null);
        // Reponse perdue, ajout renvoye: la meme chose est dite, par les deux chemins.
        self::assertSame($said, $this->post('/courses/shop/add', $body)['note']['message'] ?? null);
        $gesture = ['at' => self::moment(1), 'op' => 'add', 'tempId' => 'tmp-1'] + $body;
        self::assertSame([$said, $this->list], [$this->replay([$gesture])['notes'][0]['message'] ?? null, $this->replay([$gesture])['notes'][0]['list'] ?? null]);
        $new = $this->replay([['id' => 'a-2'] + $gesture]);
        self::assertSame([['a-2'], 'article'], [$new['applied'], $new['notes'][0]['reason'] ?? null]);
        // Un article en service: rien a dire.
        self::assertArrayNotHasKey('note', $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'article' => $fixture->articles['mimolette']->getPublicId()]));
    }

    public function testRepeatedAdditionsStopAtTheLargestQuantity(): void
    {
        $this->listWith(9990);
        $online = $this->add(20);
        self::assertSame(9999, $online['items'][0]['qty']);
        self::assertStringContainsString('ne dépasse pas 9 999', $online['note']['message'] ?? '');
        $result = $this->replay([['id' => 'm-1', 'at' => self::moment(1), 'op' => 'add', 'list' => $this->list, 'tempId' => 'tmp-m', 'key' => $this->key('Mimolette'), 'quantity' => 5]]);
        self::assertSame(9999, $result['lists'][$this->list]['items'][0]['qty']);
        self::assertStringContainsString('ne dépasse pas 9 999', $result['notes'][0]['message'] ?? '');
    }

    public function testTheCurrentListIsReadWithoutReloadingThePage(): void
    {
        $this->account('courante');
        $none = $this->read('/courses/shop/current');
        self::assertSame(['list' => null], $none);
        $this->list = $this->post('/courses/shop/add', ['key' => $this->key('Mimolette')])['list']['id'];
        self::assertSame($this->list, $this->read('/courses/shop/current')['list']['id']);
        $this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $this->list])?->archive();
        $this->em()->flush();
        self::assertNull($this->read('/courses/shop/current')['list']);
    }

    // Refus: la ligne nommee, l'ecran « Conflits ».

    public function testEveryRefusalNamesItsLineAndIsKeptOnTheConflictsScreen(): void
    {
        [$fixture, $line] = $this->listWith(2);
        $this->post($this->item($line), ['quantity' => 5]);
        $gestures = [
            ['id' => 'n-1', 'op' => 'qty', 'item' => $line, 'quantity' => 3],
            ['id' => 'n-2', 'op' => 'unit', 'item' => $line, 'unit' => 'seau'],
            ['id' => 'n-3', 'op' => 'add', 'tempId' => 'tmp-n', 'key' => 'g01ARZ3NDEKTSV4RRFFQ69G5FAV', 'name' => 'Riz rond', 'quantity' => 1],
            ['id' => 'n-4', 'op' => 'check', 'item' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'label' => 'Biscottes'],
            ['id' => 'n-5', 'op' => 'article', 'item' => $line, 'article' => $fixture->articles['lait']->getPublicId()],
            ['id' => 'n-6', 'op' => 'remove', 'item' => $line],
            ['id' => 'n-7', 'op' => 'remove', 'item' => '01ARZ3NDEKTSV4RRFFQ69G5FAW', 'label' => 'Pain'],
        ];
        $batch = array_map(fn (array $gesture): array => $gesture + ['at' => self::moment(-300), 'list' => $this->list], $gestures);
        $result = $this->replay($batch);
        self::assertSame([], $result['applied']);
        $said = array_column($result['rejected'], 'message', 'id');
        foreach (['n-1' => 'Mimolette', 'n-2' => 'Mimolette', 'n-3' => 'Riz rond', 'n-4' => 'Biscottes', 'n-5' => 'Mimolette', 'n-6' => 'Mimolette', 'n-7' => 'Pain'] as $id => $name) {
            self::assertStringContainsString('« ' . $name . ' »', $said[$id] ?? '', $id);
        }
        // Le retrait d'une ligne deja absente (n-7): la liste est telle que demande, rien n'est a lire.
        self::assertSame(5, $result['conflicts'], 'n-1 et n-2 ont la meme raison: un seul conflit');
        $page = $this->conflicts('rejected');
        foreach (['Mimolette', 'Riz rond', 'Biscottes', 'Changer la quantité : 3 · Changer l\'unité', 'Cocher'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringNotContainsString('« Pain »', $page);
        // Le meme lot renvoye: les memes raisons, aucun conflit de plus.
        $again = $this->replay($batch);
        self::assertEquals($said, array_column($again['rejected'], 'message', 'id'));
        self::assertSame([$this->list], array_values(array_unique(array_column($again['rejected'], 'list'))));
        self::assertSame(5, $again['conflicts']);
    }

    public function testGesturesOnAnArchivedOrLostListNameWhatTheyWereAbout(): void
    {
        [, $line] = $this->listWith(2);
        $this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $this->list])?->archive();
        $this->em()->flush();
        $batch = fn (string $prefix, string $list): array => [
            ['id' => $prefix . '1', 'at' => self::moment(1), 'op' => 'check', 'list' => $list, 'item' => $line, 'label' => 'Mimolette'],
            ['id' => $prefix . '2', 'at' => self::moment(2), 'op' => 'add', 'list' => $list, 'tempId' => 'tmp-' . $prefix, 'label' => 'Bougies'],
        ];
        $result = $this->replay($batch('v-', $this->list));
        self::assertSame(['archived', 'archived'], array_column($result['rejected'], 'reason'));
        $messages = array_values(array_unique(array_column($result['rejected'], 'message')));
        self::assertCount(1, $messages);
        self::assertStringContainsString('(Mimolette, Bougies)', $messages[0]);
        self::assertSame(1, $result['conflicts']);
        self::assertStringContainsString('2 gestes faits sans réseau', $this->conflicts('rejected'));
        // En ligne aussi.
        self::assertStringContainsString('« Mimolette »', $this->post($this->item($line), ['quantity' => 3])['error'] ?? '');
        self::assertStringContainsString('« Emmental »', $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Emmental')])['error'] ?? '');

        $lost = $this->replay($batch('w-', 'tmp-inconnue'));
        self::assertSame(['gone', 'gone'], array_column($lost['rejected'], 'reason'));
        self::assertStringContainsString('(Mimolette, Bougies)', $lost['rejected'][0]['message']);
        self::assertSame(2, $lost['conflicts']);
    }

    // Une part decochee.

    public function testAnUntickedPartIsJoinedToTheOneTheScreenShowedToTake(): void
    {
        $split = function (string $id): array {
            [, $line] = $this->listWith(6);
            $this->add(3);
            $state = $this->replay([['id' => $id, 'at' => self::moment(-300), 'op' => 'check', 'list' => $this->list, 'item' => $line, 'shown' => ['quantity' => 6, 'unit' => 'piece']]])['lists'][$this->list];
            self::assertSame([[3, false], [6, true]], $this->quantities($state));

            return [$line, array_values(array_filter($state['items'], static fn (array $item): bool => !$item['checked']))[0]['id']];
        };
        // En ligne.
        [$line, $rest] = $split('j-1');
        $state = $this->post($this->item($line), ['checked' => false, 'with' => $rest]);
        self::assertSame([[$line, 9, false]], array_map(static fn (array $item): array => [$item['id'], $item['qty'], (bool) $item['checked']], $state['items']));
        // Sans reseau, puis une quantite changee sur la ligne reunie; renvoye, rien ne change.
        [$line, $rest] = $split('j-2');
        $batch = [
            ['id' => 'j-3', 'at' => self::moment(5), 'op' => 'uncheck', 'list' => $this->list, 'item' => $line, 'with' => $rest],
            ['id' => 'j-4', 'at' => self::moment(6), 'op' => 'qty', 'list' => $this->list, 'item' => $line, 'quantity' => 10],
        ];
        $first = $this->replay($batch);
        self::assertSame([['j-3', 'j-4'], [[10, false]]], [$first['applied'], $this->quantities($first['lists'][$this->list])]);
        self::assertSame([[10, false]], $this->quantities($this->replay($batch)['lists'][$this->list]));
        // Le reste d'une coche la rejoint quand elle est defaite, meme si l'ecran ne le montrait pas encore.
        [$line] = $split('j-5');
        self::assertSame([[9, false]], $this->quantities($this->post($this->item($line), ['checked' => false])));
        // Une autre ligne que l'ecran ne montrait pas reste a part.
        [, $line] = $this->listWith(6);
        $this->post($this->item($line), ['checked' => true]);
        $this->add(3);
        self::assertSame([[3, false], [6, false]], $this->quantities($this->post($this->item($line), ['checked' => false])));
        // « Tout décocher ».
        $split('j-6');
        self::assertSame([[9, false]], $this->quantities($this->post('/courses/shop/lists/' . $this->list, ['uncheckAll' => true])));
    }

    public function testWhatDistinguishesTwoLinesKeepsThemApart(): void
    {
        [, $line] = $this->listWith(6);
        $other = $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'quantity' => 2, 'unit' => 'kg'])['items'];
        $other = array_values(array_filter($other, static fn (array $item): bool => $item['id'] !== $line))[0]['id'];
        $this->post($this->item($line), ['checked' => true]);
        self::assertCount(2, $this->post($this->item($line), ['checked' => false, 'with' => $other])['items']);
        // Somme au-dela de la quantite la plus grande d'une ligne.
        $this->post($this->item($line), ['quantity' => 9000, 'checked' => true]);
        $this->post($this->item($other), ['unit' => 'piece', 'quantity' => 1000]);
        self::assertSame([[1000, false], [9000, false]], $this->quantities($this->post($this->item($line), ['checked' => false, 'with' => $other])));
    }

    // Article reuni a un autre.

    public function testAShelfPriceNotedForAMergedArticleGoesToTheKeptOneWithItsOwnContent(): void
    {
        $fixture = $this->account('reuni');
        $small = $fixture->addVariants()['gourde-pomme'];
        $big = $fixture->articles['gourde-andros'];
        $last = $fixture->articles['gourde-cassis'];
        $store = $fixture->stores['Lidl']->getPublicId();
        // Une suite de reunions: 120 g, puis 400 g, puis 120 g d'une autre fiche.
        $this->merge($small, $big);
        $this->em()->clear();
        $noted = self::moment(-86400);
        $row = fn (string $id, CourseProduct $product, string $price, array $extra = []): array => ['id' => $id, 'at' => $noted, 'op' => 'shelf.price', 'product' => $product->getPublicId(), 'store' => $store, 'price' => $price, 'unit' => 'piece'] + $extra;
        self::assertSame(['p-1', 'p-2'], $this->replay([$row('p-1', $big, '3,10'), $row('p-2', $small, '1,15')])['applied']);
        $prices = $this->shelf($big);
        // Le meme jour, deux contenus: les deux prix restent.
        self::assertSame([[1.15, ['quantity' => 120.0, 'unit' => 'g']], [3.10, null]], $prices);
        $said = $this->conflicts('notice');
        self::assertStringContainsString('a été réuni à', $said);
        self::assertStringContainsString('Andros', $said);
        self::assertStringContainsString('avec le contenu de l\'article où vous l\'aviez noté (120 g).', $said);
        self::assertStringContainsString('mais pas pour l\'article ou le magasin où vous l\'aviez faite', $said);
        self::assertStringNotContainsString('Banque n', $said);

        // Une correction du meme prix remplace le sien, pas l'autre.
        $this->replay([['at' => self::moment(-86000)] + $row('p-3', $small, '1,18')]);
        self::assertSame([1.18, 3.10], array_column($this->shelf($big), 0));

        // Promotion: l'offre garde aussi le contenu.
        $this->replay([$row('p-4', $small, '0,90', ['promo' => true])]);
        $offer = $this->em()->getRepository(CourseOffer::class)->findOneBy(['product' => $this->article($big->getPublicId())]);
        self::assertSame(['quantity' => 120.0, 'unit' => 'g'], $offer?->getContent());

        // La fiche gardee est reunie a son tour: le bout de la suite.
        $this->merge($this->article($big->getPublicId()), $this->article($last->getPublicId()));
        self::assertSame(['p-5'], $this->replay([['at' => self::moment(-172800)] + $row('p-5', $small, '1,00')])['applied']);
        self::assertContains(1.00, array_column($this->shelf($last), 0));

        // En ligne aussi, et la reponse nomme l'article garde.
        $online = $this->post('/courses/products/' . $small->getPublicId() . '/shelf-price', ['store' => $store, 'price' => '1,02']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('framboise-cassis', $online['message']);

        // Le bout de la suite est archive: refuse avec la vraie raison.
        $this->article($last->getPublicId())->archive();
        $this->em()->flush();
        $refused = $this->replay([$row('p-6', $small, '1,03')])['rejected'][0];
        self::assertStringContainsString('a été réuni à', $refused['message']);
        self::assertStringContainsString('archivé depuis : le prix noté en rayon n\'a pas été enregistré.', $refused['message']);
        $this->post('/courses/products/' . $small->getPublicId() . '/shelf-price', ['store' => $store, 'price' => '1,02']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheReasonOfARefusedShelfPriceIsTheTrueOne(): void
    {
        $fixture = $this->account('raison');
        $this->article($fixture->articles['farine']->getPublicId())->archive();
        $this->em()->flush();
        $row = ['at' => self::moment(-60), 'op' => 'shelf.price', 'store' => $fixture->stores['Lidl']->getPublicId(), 'price' => '1,00'];
        $result = $this->replay([
            ['id' => 'r-1', 'product' => $fixture->articles['farine']->getPublicId()] + $row,
            ['id' => 'r-2', 'product' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'] + $row,
        ]);
        self::assertStringContainsString('a été archivé entre-temps', $result['rejected'][0]['message']);
        self::assertStringContainsString('Cet article n\'existe plus', $result['rejected'][1]['message']);
        self::assertSame(['gone', 'gone'], array_column($result['rejected'], 'reason'));
    }

    public function testAPriceNotedInAMergedStoreGoesToTheKeptOne(): void
    {
        $fixture = $this->account('magasin');
        [$lidl, $auchan, $kaufland] = array_values($fixture->stores);
        $this->mergeStores($auchan, $kaufland);
        $this->mergeStores($kaufland, $lidl);
        $row = ['at' => self::moment(-86400), 'op' => 'shelf.price', 'product' => $fixture->articles['farine']->getPublicId(), 'store' => $auchan->getPublicId(), 'price' => '1,33'];
        self::assertSame(['s-1'], $this->replay([['id' => 's-1'] + $row])['applied']);
        self::assertSame([1.33], array_column($this->shelf($fixture->articles['farine'], $lidl), 0));
        self::assertStringContainsString('Le magasin « Auchan Exempleville » a été réuni à « Lidl Exempleville » entre-temps : le prix y a été enregistré.', $this->conflicts('notice'));
        $online = $this->post('/courses/products/' . $row['product'] . '/shelf-price', ['store' => $auchan->getPublicId(), 'price' => '1,34']);
        self::assertStringContainsString('réuni à « Lidl Exempleville »', $online['message'] ?? '');

        $this->store($lidl)->archive();
        $this->em()->flush();
        self::assertStringContainsString('Le magasin « Auchan Exempleville » a été réuni à « Lidl Exempleville », archivé depuis : le prix noté en rayon n\'a pas été enregistré.', $this->replay([['id' => 's-2'] + $row])['rejected'][0]['message'] ?? '');
        $label = $this->label('s-3', $row['product'], $auchan);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('archivé depuis : l\'étiquette photographiée n\'a pas été lue.', $label['error'] ?? '');
    }

    public function testALabelOfAMergedArticleFollowsAndARefusalLeavesThePhotoOnTheDevice(): void
    {
        $fixture = $this->account('etiquette-reunie');
        $small = $fixture->addVariants()['gourde-pomme'];
        $big = $fixture->articles['gourde-andros'];
        $lidl = $fixture->stores['Lidl'];
        $before = $this->label('l-1', $small->getPublicId(), $lidl);
        if ($this->client->getResponse()->getStatusCode() === 503) {
            self::markTestSkipped('Tesseract ne lit pas le français ici: ' . ($before['error'] ?? ''));
        }
        $this->merge($this->article($small->getPublicId()), $this->article($big->getPublicId()));
        self::assertSame('applied', $this->label('l-2', $small->getPublicId(), $lidl)['outcome'] ?? null);
        $readings = $this->em()->getRepository(CourseLabelReading::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $readings);
        foreach ($readings as $reading) {
            // Arrivee avant ou apres la reunion: l'article garde, et le contenu de l'article photographie.
            self::assertSame($big->getPublicId(), $reading->getProduct()->getPublicId());
            self::assertSame(120.0, $reading->getOwn()['quantity'] ?? null);
        }
        self::assertStringContainsString('l\'étiquette y a été rattachée', $this->conflicts('notice'));
        $page = $this->client->request('GET', '/courses/labels');
        self::assertStringContainsString('120 g', $page->filter('[data-label-own]')->first()->text());
        $this->client->request('POST', '/courses/labels/' . $readings[1]->getPublicId() . '/save', ['_token' => $this->token, 'price' => '1,19', 'unit' => '']);
        self::assertSame([[1.19, ['quantity' => 120.0, 'unit' => 'g']]], $this->shelf($big));

        // Refus: 422 avec la raison, rien n'est note comme recu, la photo peut etre renvoyee.
        $this->article($big->getPublicId())->archive();
        $this->em()->flush();
        $answer = $this->label('l-3', $small->getPublicId(), $lidl);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayNotHasKey('outcome', $answer);
        self::assertStringContainsString('archivé depuis : l\'étiquette photographiée n\'a pas été lue.', $answer['error']);
        self::assertNull($this->em()->getRepository(CourseOfflineAction::class)->findOneBy(['actionId' => 'l-3']));
        $this->article($big->getPublicId())->restore();
        $this->em()->flush();
        self::assertSame('applied', $this->label('l-3', $small->getPublicId(), $lidl)['outcome'] ?? null);
    }

    public function testAnUnreadableReceiptPhotoStaysOnTheDevice(): void
    {
        $this->account('ticket');
        $path = (string) tempnam(sys_get_temp_dir(), 'ticket');
        file_put_contents($path, "\x00\x01\x02pas un ticket");
        $this->client->request('POST', '/courses/offline/receipt', ['id' => 'k-1', 'at' => self::moment(-60)], ['file' => new UploadedFile($path, 'ticket.exe', 'application/octet-stream', null, true)], $this->headers());
        self::assertResponseStatusCodeSame(422);
        self::assertNotSame('', json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? '');
        self::assertNull($this->em()->getRepository(CourseOfflineAction::class)->findOneBy(['actionId' => 'k-1']));
    }

    // Outils.

    /** @return array{0: CatalogueFixture, 1: string} le catalogue, et la ligne d'une nouvelle liste */
    private function listWith(int $quantity, string $type = 'Mimolette'): array
    {
        static $fixture = null;
        if ($this->token === '') {
            $fixture = $this->account('gestes');
        }
        $list = (new CourseShoppingList())->setUser($this->user())->setName('Essai ' . $type);
        $this->em()->persist($list);
        $this->em()->flush();
        $this->list = $list->getPublicId();
        $state = $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key($type), 'quantity' => $quantity]);
        self::assertSame($quantity, $state['items'][0]['qty']);

        return [$fixture, $state['items'][0]['id']];
    }

    /** @return array<string, mixed> */
    private function add(int $quantity): array
    {
        return $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'quantity' => $quantity]);
    }

    private function key(string $type): string
    {
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        foreach ($this->em()->getRepository(\App\Entity\CourseProductGroup::class)->findAll() as $group) {
            if ($encryption->decrypt($group->getEncryptedName()) === $type) {
                return 'g' . $group->getPublicId();
            }
        }
        throw new \LogicException('Type absent.');
    }

    private function item(string $line): string
    {
        return '/courses/shop/lists/' . $this->list . '/items/' . $line;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<array{0: int|float, 1: bool}>
     */
    private function quantities(array $state): array
    {
        $rows = array_map(static fn (array $line): array => [$line['qty'], (bool) $line['checked']], $state['items']);
        usort($rows, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        return $rows;
    }

    private function merge(CourseProduct $source, CourseProduct $target): void
    {
        static::getContainer()->get(CourseProductManager::class)->merge($this->user(), $this->article($source->getPublicId()), $this->article($target->getPublicId()));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function mergeStores(CourseStore $source, CourseStore $target): void
    {
        static::getContainer()->get(CourseStoreManager::class)->merge($this->user(), $this->store($source), $this->store($target));
        $this->em()->flush();
        $this->em()->clear();
    }

    /** @return list<array{0: float, 1: array{quantity: float, unit: string}|null}> prix vus en rayon, du plus petit au plus grand */
    private function shelf(CourseProduct $product, ?CourseStore $store = null): array
    {
        $this->em()->clear();
        $where = ['product' => $this->article($product->getPublicId()), 'source' => CoursePriceObservation::SOURCE_SHELF] + ($store !== null ? ['store' => $this->store($store)] : []);

        return array_map(static fn (CoursePriceObservation $price): array => [$price->getUnitPrice(), $price->getContent()], $this->em()->getRepository(CoursePriceObservation::class)->findBy($where, ['unitPrice' => 'ASC']));
    }

    /** @return array<string, mixed> */
    private function label(string $id, string $product, CourseStore $store): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'etiquette');
        copy(__DIR__ . '/../Fixtures/labels/fr-simple.jpg', $path);
        $this->client->request('POST', '/courses/offline/label', ['id' => $id, 'at' => self::moment(-86400), 'product' => $product, 'store' => $store->getPublicId()], ['file' => new UploadedFile($path, 'etiquette.jpg', 'image/jpeg', null, true)], $this->headers());

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function conflicts(string $kind): string
    {
        return implode(' ', $this->client->request('GET', '/courses/conflicts')->filter('[data-conflict="' . $kind . '"]')->each(static fn ($node): string => $node->text()));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $url, array $body): array
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json'] + $this->headers(), (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @return array<string, mixed> */
    private function read(string $url): array
    {
        $this->client->request('GET', $url, [], [], $this->headers());
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @param list<array<string, mixed>> $actions
     *
     * @return array<string, mixed>
     */
    private function replay(array $actions): array
    {
        $result = $this->post('/courses/shop/replay', ['actions' => $actions, 'want' => $this->list !== '' ? [$this->list] : []]);
        self::assertResponseIsSuccessful();

        return $result;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
    }

    private function account(string $username): CatalogueFixture
    {
        $manager = $this->em();
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $container = static::getContainer();
        $fixture = new CatalogueFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user);
        $this->client->loginUser($user);
        $this->token = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];

        return $fixture;
    }

    private function user(): User
    {
        return $this->em()->getRepository(User::class)->findOneBy([]) ?? throw new \LogicException('Compte absent.');
    }

    private function article(string $publicId): CourseProduct
    {
        return $this->em()->getRepository(CourseProduct::class)->findOneBy(['publicId' => $publicId]) ?? throw new \LogicException('Article absent.');
    }

    private function store(CourseStore $store): CourseStore
    {
        return $this->em()->getRepository(CourseStore::class)->findOneBy(['publicId' => $store->getPublicId()]) ?? throw new \LogicException('Magasin absent.');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private static function moment(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.000Z';
    }
}
