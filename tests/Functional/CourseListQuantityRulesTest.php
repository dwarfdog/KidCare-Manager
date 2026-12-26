<?php

namespace App\Tests\Functional;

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
 * Les quantites d'une liste quand deux appareils y ecrivent: chaque case du tableau de docs/courses-module-setup.md
 * (« Quantités : qui l'emporte »). Coche et quantite de l'ecran, part d'un ajout fait sans reseau, boutons « + » et « − ».
 *
 * Tout est invente.
 */
final class CourseListQuantityRulesTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token = '';
    private string $list = '';
    private string $line = '';
    private ?CatalogueFixture $fixture = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $metadata = $this->em()->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->em());
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->fixture = $this->account('quantites');
    }

    // Coche: la quantite de l'ecran.

    public function testATickStandsForTheQuantityOfTheScreenWhateverTheOrder(): void
    {
        // La quantite a augmente avant la coche, sans que l'ecran le montre.
        $this->start(2);
        $this->write(['quantity' => 5]);
        $tick = [['id' => 'a-1', 'at' => self::moment(5), 'op' => 'check', 'shown' => ['quantity' => 2, 'unit' => 'piece']]];
        $result = $this->send($tick);
        self::assertSame([[3, false], [2, true]], $this->quantities($result['lists'][$this->list]));
        self::assertStringContainsString('« Mimolette »', $result['notes'][0]['message'] ?? '');
        self::assertStringContainsString('2 cochés, comme sur votre écran, et une ligne de 3 à prendre', $result['notes'][0]['message'] ?? '');
        // Renvoyee deux fois: rien n'est separe de nouveau.
        $this->send($tick);
        self::assertSame([[3, false], [2, true]], $this->quantities($this->send($tick)['lists'][$this->list]));

        // En ligne, le meme geste donne la meme liste; renvoye par la file, rien ne change.
        $this->start(2);
        $this->write(['quantity' => 5]);
        $online = $this->write(['checked' => true, 'shown' => ['quantity' => 2, 'unit' => 'piece'], 'ids' => ['check' => 'a-2']]);
        self::assertSame([[3, false], [2, true]], $this->quantities($online));
        self::assertStringContainsString('« Mimolette »', $online['note']['message'] ?? '');
        self::assertSame([[3, false], [2, true]], $this->quantities($this->send([['id' => 'a-2'] + $tick[0]])['lists'][$this->list]));

        // La liste en demande moins: prise, avec sa quantite; rien a prendre.
        foreach (['ligne', 'file'] as $way) {
            $this->start(4);
            $this->write(['quantity' => 1]);
            $shown = ['quantity' => 4, 'unit' => 'piece'];
            $state = $way === 'ligne' ? $this->write(['checked' => true, 'shown' => $shown]) : $this->send([['id' => 'a-3', 'at' => self::moment(5), 'op' => 'check', 'shown' => $shown]])['lists'][$this->list];
            self::assertSame([[1, true]], $this->quantities($state), $way);
            self::assertArrayNotHasKey('note', $state);
        }
    }

    public function testOneDeviceAloneIsNeverSplitAndAnUntickUndoesTheSplit(): void
    {
        $this->start(2);
        $batch = [
            ['id' => 'b-1', 'at' => self::moment(1), 'op' => 'qty', 'quantity' => 4],
            ['id' => 'b-2', 'at' => self::moment(2), 'op' => 'step', 'delta' => 1, 'unit' => 'piece'],
            ['id' => 'b-3', 'at' => self::moment(3), 'op' => 'check', 'shown' => ['quantity' => 5, 'unit' => 'piece']],
        ];
        self::assertSame([[5, true]], $this->quantities($this->send($batch)['lists'][$this->list]));
        self::assertSame([[5, true]], $this->quantities($this->send($batch)['lists'][$this->list]));

        // Cochee puis decochee sans avoir vu le reste: la ligne retrouve sa quantite, dans un envoi ou dans deux.
        foreach ([1, 2] as $sends) {
            $this->start(2);
            $this->write(['quantity' => 5]);
            $both = [
                ['id' => 'b-4' . $sends, 'at' => self::moment(4), 'op' => 'check', 'shown' => ['quantity' => 2, 'unit' => 'piece']],
                ['id' => 'b-5' . $sends, 'at' => self::moment(5), 'op' => 'uncheck'],
            ];
            foreach ($sends === 1 ? [$both] : [[$both[0]], [$both[1]], $both] as $sent) {
                $state = $this->send($sent)['lists'][$this->list];
            }
            self::assertSame([[$this->line, 5, false]], array_map(static fn (array $item): array => [$item['id'], $item['qty'], (bool) $item['checked']], $state['items']));
        }
    }

    // Le resultat demande est deja la.

    /**
     * @dataProvider sameResults
     *
     * @param array<string, mixed>            $before    ce que la ligne devient avant tout
     * @param list<array<string, mixed>>      $gestures  ceux de A, sans reseau
     * @param array<string, mixed>            $elsewhere le meme choix, fait par B
     * @param array{0: int|float, 1: bool, 2: string} $line la ligne a la fin
     */
    public function testAGestureWhoseResultIsAlreadyThereSaysNothing(array $before, array $gestures, array $elsewhere, array $line): void
    {
        foreach (['B après A' => 5, 'B avant A' => -5] as $order => $after) {
            $this->start(3, -600);
            if ($before !== []) {
                $this->write($before + ['at' => self::moment(-500)]);
            }
            $rows = [];
            $at = self::moment(-60);
            foreach ($gestures as $index => $gesture) {
                $rows[] = $gesture + ['id' => 'e-' . $index, 'at' => $at];
            }
            $this->write($elsewhere + ['at' => self::moment(-60 + $after)]);
            // L'envoi, puis deux renvois.
            for ($send = 1; $send <= 3; ++$send) {
                $result = $this->send($rows);
                $said = $order . ', envoi ' . $send;
                self::assertSame([], $result['rejected'], $said);
                self::assertSame([], $result['notes'], $said);
                self::assertSame(array_column($rows, 'id'), $result['applied'], $said);
                self::assertSame(0, $result['conflicts'], $said);
                self::assertSame([$line], array_map(static fn (array $one): array => [$one['qty'], (bool) $one['checked'], $one['unit']], $result['lists'][$this->list]['items']), $said);
            }
            $this->forget();
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array<string, mixed>, 3: array{0: int|float, 1: bool, 2: string}}> */
    public static function sameResults(): iterable
    {
        $shown = ['shown' => ['quantity' => 3, 'unit' => 'piece']];
        yield 'coche' => [[], [['op' => 'check'] + $shown], ['checked' => true] + $shown, [3, true, 'piece']];
        yield 'decoche' => [['checked' => true], [['op' => 'uncheck']], ['checked' => false], [3, false, 'piece']];
        yield 'unite' => [[], [['op' => 'unit', 'unit' => 'kg'], ['op' => 'qty', 'quantity' => 1]], ['unit' => 'kg', 'quantity' => 1], [1, false, 'kg']];
        yield 'quantite exacte' => [[], [['op' => 'qty', 'quantity' => 4]], ['quantity' => 4], [4, false, 'piece']];
    }

    public function testTheSameArticleOrTypeChosenElsewhereSaysNothing(): void
    {
        $article = $this->fixture?->articles['mimolette']->getPublicId();
        foreach (['article' => $article, 'type' => $this->key('Mimolette')] as $op => $value) {
            $this->start(3, -600);
            $this->write([$op => $value, 'at' => self::moment(-30)]);
            foreach ([1, 2, 3] as $_) {
                $result = $this->send([['id' => 'h-' . $op, 'at' => self::moment(-60), 'op' => $op, $op => $value]]);
                self::assertSame([[], ['h-' . $op], 0], [$result['rejected'], $result['applied'], $result['conflicts']], $op);
            }
        }
        // Un autre choix reste dit.
        self::assertSame('conflict', $this->send([['id' => 'h-3', 'at' => self::moment(-700), 'op' => 'article', 'article' => $article]])['rejected'][0]['reason'] ?? null);
    }

    public function testAResultThatOnlyLooksTheSameIsStillSaid(): void
    {
        // Le 4 de B est un « + »: la quantite exacte de A ne l'a pas vu.
        $this->start(3, -600);
        $this->write(['step' => 1, 'stepUnit' => 'piece', 'at' => self::moment(-30)]);
        self::assertSame('conflict', $this->send([['id' => 'g-1', 'at' => self::moment(-60), 'op' => 'qty', 'quantity' => 4]])['rejected'][0]['reason'] ?? null);

        // Le meme nombre, dans une autre unite.
        $this->start(3, -600);
        $this->write(['unit' => 'kg', 'quantity' => 4, 'at' => self::moment(-30)]);
        self::assertSame('conflict', $this->send([['id' => 'g-2', 'at' => self::moment(-60), 'op' => 'qty', 'quantity' => 4]])['rejected'][0]['reason'] ?? null);

        // Cochee pour 3 ailleurs, 2 restent a prendre: l'ecran qui en a coche 5 le dit.
        $this->start(5, -600);
        $this->write(['checked' => true, 'shown' => ['quantity' => 3, 'unit' => 'piece'], 'at' => self::moment(-30)]);
        $result = $this->send([['id' => 'g-3', 'at' => self::moment(-60), 'op' => 'check', 'shown' => ['quantity' => 5, 'unit' => 'piece']]]);
        self::assertSame('conflict', $result['rejected'][0]['reason'] ?? null);
        self::assertSame([[2, false], [3, true]], $this->quantities($result['lists'][$this->list]));

        // Cochee ailleurs, puis decochee ailleurs: la coche de A est passee.
        $this->start(3, -600);
        $this->write(['checked' => true, 'at' => self::moment(-40)]);
        $this->write(['checked' => false, 'at' => self::moment(-30)]);
        self::assertSame('conflict', $this->send([['id' => 'g-4', 'at' => self::moment(-60), 'op' => 'check']])['rejected'][0]['reason'] ?? null);
    }

    // Ligne changee ailleurs sans que l'ecran le montre: elle reste, et c'est dit.

    /**
     * @dataProvider staleScreens
     *
     * @param array<string, mixed>       $before    ce que la ligne devient, vu par les deux ecrans
     * @param array<string, mixed>       $elsewhere ce que B change
     * @param array<string, mixed>       $online    le geste de A, tel que l'ecran l'envoie en ligne
     * @param list<array<string, mixed>> $offline   le meme, garde sur l'appareil
     * @param array{0: int|float, 1: bool, 2: string} $line la ligne a la fin
     */
    public function testALineChangedElsewhereStaysAndIsNamed(array $before, array $elsewhere, array $online, array $offline, array $line, string $said): void
    {
        $rows = [];
        $ids = [];
        // Une seule heure pour les deux gestes d'un changement d'unite, comme sur l'appareil.
        $at = self::moment(-60);
        foreach ($offline as $index => $gesture) {
            $rows[] = $gesture + ['id' => 'i-' . $index, 'at' => $at];
            $ids[$gesture['op']] = 'i-' . $index;
        }
        foreach (['en ligne' => -5, 'B avant A' => -5, 'B après A' => 5] as $way => $gap) {
            $this->start(3, -600);
            if ($before !== []) {
                $this->write($before + ['at' => self::moment(-500)]);
            }
            $this->write($elsewhere + ['at' => self::moment(-60 + $gap)]);
            if ($way === 'en ligne') {
                foreach ([1, 2] as $_) {
                    $state = $this->write($online + ['at' => self::moment(-60), 'ids' => $ids]);
                    self::assertSame([$said, 'conflict'], [$state['note']['message'] ?? null, $state['note']['reason'] ?? null], $way);
                    self::assertSame([$line], self::lineStates($state), $way);
                }
            }
            for ($send = 1; $send <= 3; ++$send) {
                $result = $this->send($rows);
                self::assertSame([$line], self::lineStates($result['lists'][$this->list]), $way . ', envoi ' . $send);
                self::assertSame([], $result['applied'], $way);
                self::assertSame(array_column($rows, 'id'), array_column($result['rejected'], 'id'), $way);
                if ($way === 'B avant A') {
                    self::assertSame([$said], array_values(array_unique(array_column($result['rejected'], 'message'))), $way);
                }
                self::assertStringContainsString('« Mimolette »', $result['rejected'][0]['message'], $way);
                self::assertSame(1, $result['conflicts'], $way . ': une seule entree dans « Conflits »');
            }
            $this->forget();
            foreach (['course_offline_action', 'course_offline_conflict'] as $table) {
                $this->em()->getConnection()->executeStatement('DELETE FROM ' . $table);
            }
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: list<array<string, mixed>>, 4: array{0: int|float, 1: bool, 2: string}, 5: string}> */
    public static function staleScreens(): iterable
    {
        $three = ['quantity' => 3, 'unit' => 'piece'];
        $tick = ['checked' => true, 'shown' => $three];
        $remove = static fn (array $shown, bool $checked): array => [['remove' => true, 'shown' => $shown, 'stepChecked' => $checked], [['op' => 'remove', 'shown' => $shown, 'checked' => $checked]]];
        yield '« Retirer », cochee ailleurs' => [[], $tick, ...$remove($three, false), ...[[3, true, 'piece'], '« Mimolette » a été coché entre-temps, sans que votre écran le montre : il reste dans la liste, coché.']];
        yield '« − » sur une ligne de 1, cochee ailleurs' => [['quantity' => 1], ['checked' => true], ...$remove(['quantity' => 1, 'unit' => 'piece'], false), ...[[1, true, 'piece'], '« Mimolette » a été coché entre-temps, sans que votre écran le montre : il reste dans la liste, coché.']];
        yield '« Retirer », decochee ailleurs' => [$tick, ['checked' => false], ...$remove($three, true), ...[[3, false, 'piece'], '« Mimolette » a été décoché entre-temps, sans que votre écran le montre : il reste dans la liste, à prendre.']];
        $unit = [['unit' => 'kg', 'quantity' => 1, 'shown' => $three], [['op' => 'unit', 'unit' => 'kg', 'shown' => $three], ['op' => 'qty', 'quantity' => 1, 'unit' => 'kg']]];
        $kept = '« Mimolette » a changé entre-temps, sans que votre écran le montre : votre changement d\'unité n\'a pas été appliqué, la ligne reste à %s.';
        yield 'unite, « + » ailleurs' => [[], ['step' => 1, 'stepUnit' => 'piece'], ...$unit, ...[[4, false, 'piece'], sprintf($kept, '4')]];
        yield 'unite, meme unite et autre quantite ailleurs' => [[], ['unit' => 'kg', 'quantity' => 2], ...$unit, ...[[2, false, 'kg'], sprintf($kept, '2 kg')]];
        yield 'coche, unite changee ailleurs' => [[], ['unit' => 'kg', 'quantity' => 1], $tick, [['op' => 'check', 'shown' => $three]], [1, false, 'kg'], 'L\'unité de « Mimolette » a changé entre-temps, sans que votre écran le montre : votre coche n\'a pas été appliquée, la ligne reste à 1 kg à prendre.'];
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<array{0: int|float, 1: bool, 2: string}>
     */
    private static function lineStates(array $state): array
    {
        return array_map(static fn (array $one): array => [$one['qty'], (bool) $one['checked'], $one['unit']], $state['items']);
    }

    public function testAnUpToDateScreenChangesTheUnitAfterItsOwnGestures(): void
    {
        $this->start(3, -600);
        $unit = self::moment(-50);
        $batch = [
            ['id' => 'j-1', 'at' => self::moment(-60), 'op' => 'step', 'delta' => 1, 'unit' => 'piece', 'checked' => false],
            ['id' => 'j-2', 'at' => $unit, 'op' => 'unit', 'unit' => 'kg', 'shown' => ['quantity' => 4, 'unit' => 'piece']],
            ['id' => 'j-3', 'at' => $unit, 'op' => 'qty', 'quantity' => 1, 'unit' => 'kg'],
            ['id' => 'j-4', 'at' => self::moment(-40), 'op' => 'check', 'shown' => ['quantity' => 1, 'unit' => 'kg']],
        ];
        foreach ([1, 2, 3] as $_) {
            $result = $this->send($batch);
            self::assertSame([], $result['rejected']);
            self::assertSame([[1, true, 'kg']], self::lineStates($result['lists'][$this->list]));
        }
    }

    // Part d'un ajout fait sans reseau.

    /**
     * @dataProvider shares
     *
     * @param list<array<string, mixed>>         $then  gestes faits apres l'ajout, sur un ecran qui ne montre que lui
     * @param list<array{0: int|float, 1: bool}> $lines la liste a la fin
     */
    public function testAnOfflineAdditionIsChangedOrRemovedWithoutTouchingTheRest(array $then, array $lines): void
    {
        $add = ['id' => 'c-0', 'at' => self::moment(-300), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-c', 'key' => $this->key('Mimolette'), 'quantity' => 1];
        $gestures = [];
        foreach ($then as $index => $gesture) {
            $gestures[] = $gesture + ['id' => 'c-' . ($index + 1), 'at' => self::moment(-290 + $index), 'item' => 'tmp-c', 'label' => 'Mimolette'];
        }
        // Ensemble; l'ajout d'abord; et une quantite de l'autre appareil avant ou entre les deux.
        foreach (['ensemble', 'en deux envois', 'ajout de l\'autre entre les deux'] as $way) {
            $this->start($way === 'ajout de l\'autre entre les deux' ? 1 : 3, -600);
            if ($way === 'ensemble') {
                $first = $this->send([$add, ...$gestures]);
            } else {
                $first = $this->send([$add]);
                if ($way !== 'en deux envois') {
                    $this->add(2);
                }
                $first = $this->send(array_map(fn (array $gesture): array => ['item' => $first['idMap']['tmp-c']] + $gesture, $gestures));
            }
            self::assertSame([], $first['rejected'], $way);
            self::assertSame($lines, $this->quantities($first['lists'][$this->list]), $way);
            // Second envoi du tout: rien ne change.
            $again = $this->send([$add, ...$gestures]);
            self::assertSame([], $again['rejected'], $way);
            self::assertSame($lines, $this->quantities($again['lists'][$this->list]), $way);
            $this->forget();
        }
    }

    /** @return iterable<string, array{0: list<array<string, mixed>>, 1: list<array{0: int|float, 1: bool}>}> */
    public static function shares(): iterable
    {
        $own = static fn (float $quantity, bool $checked = false, string $unit = 'piece'): array => ['own' => ['add' => 'c-0', 'quantity' => $quantity, 'unit' => $unit, 'checked' => $checked]];
        yield 'retiree' => [[['op' => 'remove'] + $own(1)], [[3, false]]];
        yield 'mise a 2' => [[['op' => 'qty', 'quantity' => 2] + $own(1)], [[5, false]]];
        yield 'mise a 2 puis retiree' => [[['op' => 'qty', 'quantity' => 2] + $own(1), ['op' => 'remove'] + $own(2)], [[3, false]]];
        yield 'plus un, plus un, moins un' => [[['op' => 'step', 'delta' => 1, 'unit' => 'piece'] + $own(1), ['op' => 'step', 'delta' => 1, 'unit' => 'piece'] + $own(2), ['op' => 'step', 'delta' => -1, 'unit' => 'piece'] + $own(3)], [[5, false]]];
        yield 'cochee' => [[['op' => 'check', 'shown' => ['quantity' => 1, 'unit' => 'piece']] + $own(1)], [[3, false], [1, true]]];
        yield 'cochee puis decochee puis retiree' => [[['op' => 'check', 'shown' => ['quantity' => 1, 'unit' => 'piece']] + $own(1), ['op' => 'uncheck'] + $own(1, true), ['op' => 'remove'] + $own(1)], [[3, false]]];
        yield 'cochee puis retiree' => [[['op' => 'check', 'shown' => ['quantity' => 1, 'unit' => 'piece']] + $own(1), ['op' => 'remove'] + $own(1, true)], [[3, false]]];
        // Autre unite: la part a sa ligne (0,5 kg), les 3 pieces restent.
        yield 'au kilo' => [[['op' => 'unit', 'unit' => 'kg'] + $own(1), ['op' => 'qty', 'quantity' => 0.5] + $own(1, false, 'kg')], [[0.5, false], [3, false]]];
        yield 'au kilo puis retiree' => [[['op' => 'unit', 'unit' => 'kg'] + $own(1), ['op' => 'remove'] + $own(1, false, 'kg')], [[3, false]]];
    }

    public function testWhatIsLeftWithoutAnAdditionCanBeSmallerThanTheStepOfTheButton(): void
    {
        $this->start(1, -600);
        $line = array_values(array_filter($this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'quantity' => 0.1, 'unit' => 'kg', 'at' => self::moment(-600)])['items'], static fn (array $item): bool => $item['unit'] === 'kg'))[0]['id'];
        $result = $this->send([
            ['id' => 'j-1', 'at' => self::moment(-300), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-j', 'key' => $this->key('Mimolette'), 'quantity' => 1, 'unit' => 'kg'],
            ['id' => 'j-2', 'at' => self::moment(-290), 'op' => 'remove', 'item' => 'tmp-j', 'own' => ['add' => 'j-1', 'quantity' => 1, 'unit' => 'kg']],
        ]);
        self::assertSame([[], []], [$result['rejected'], $result['notes']]);
        self::assertEquals(0.1, array_column($result['lists'][$this->list]['items'], 'qty', 'id')[$line]);
    }

    public function testAnotherArticleForAnAdditionHasItsOwnLine(): void
    {
        $this->start(3, -600);
        $article = $this->fixture?->articles['mimolette']->getPublicId();
        $result = $this->send([
            ['id' => 'd-1', 'at' => self::moment(-300), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-d', 'key' => $this->key('Mimolette'), 'quantity' => 1],
            ['id' => 'd-2', 'at' => self::moment(-290), 'op' => 'article', 'item' => 'tmp-d', 'article' => $article, 'own' => ['add' => 'd-1', 'quantity' => 1, 'unit' => 'piece']],
        ]);
        self::assertSame([], $result['rejected']);
        $lines = array_column($result['lists'][$this->list]['items'], 'qty', 'article');
        ksort($lines);
        self::assertSame(['' => 3, $article => 1], $lines);
        self::assertNotSame($this->line, $result['idMap']['tmp-d']);
    }

    public function testAnAdditionTickedElsewhereWithoutItIsStillFoundAndALaterExactQuantityWins(): void
    {
        // Ajout recu, puis coche d'un autre ecran qui montrait 3: la part est sur la ligne du reste.
        $this->start(3, -600);
        $own = ['own' => ['add' => 'e-1', 'quantity' => 1, 'unit' => 'piece', 'checked' => false]];
        $this->send([['id' => 'e-1', 'at' => self::moment(-300), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-e', 'key' => $this->key('Mimolette'), 'quantity' => 1]]);
        self::assertSame([[1, false], [3, true]], $this->quantities($this->send([['id' => 'e-2', 'at' => self::moment(-200), 'op' => 'check', 'shown' => ['quantity' => 3, 'unit' => 'piece']]])['lists'][$this->list]));
        self::assertSame([[3, true]], $this->quantities($this->send([['id' => 'e-3', 'at' => self::moment(-100), 'op' => 'remove'] + $own])['lists'][$this->list]));

        // Quantite exacte choisie apres le retrait, et apres avoir recu l'ajout: elle le comprend, le retrait est refuse et dit.
        $this->start(3, -600);
        $own['own']['add'] = 'e-4';
        $this->send([['id' => 'e-4', 'at' => self::moment(-300), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-f', 'key' => $this->key('Mimolette'), 'quantity' => 1]]);
        $this->write(['quantity' => 6]);
        $result = $this->send([['id' => 'e-5', 'at' => self::moment(-200), 'op' => 'remove'] + $own]);
        self::assertSame(['conflict'], array_column($result['rejected'], 'reason'));
        self::assertStringContainsString('« Mimolette »', $result['rejected'][0]['message']);
        self::assertSame([[6, false]], $this->quantities($result['lists'][$this->list]));
    }

    // Boutons « + » et « − ».

    public function testStepsOfTwoDevicesAddUpInEveryOrderAndAreNeverAppliedTwice(): void
    {
        $step = static fn (string $id, int $at, float $delta): array => ['id' => $id, 'at' => self::moment($at), 'op' => 'step', 'delta' => $delta, 'unit' => 'piece'];
        foreach ([[0, 1], [1, 0]] as $order) {
            $this->start(3, -600);
            $sends = [[$step('f-1' . $order[0], -300, 1)], [$step('f-2' . $order[0], -200, 1), $step('f-3' . $order[0], -190, -1), $step('f-4' . $order[0], -180, 1)]];
            foreach ([...$order, ...$order] as $index) {
                $result = $this->send($sends[$index]);
                self::assertSame([], $result['rejected']);
            }
            self::assertSame([[5, false]], $this->quantities($result['lists'][$this->list]));
        }
        // En ligne, reponse perdue, renvoye par la file; puis la requete d'origine qui arrive en retard.
        $this->start(3, -600);
        $online = ['step' => 1, 'stepUnit' => 'piece', 'ids' => ['step' => 'f-5'], 'at' => self::moment(-10)];
        self::assertSame([[4, false]], $this->quantities($this->write($online)));
        self::assertSame([[4, false]], $this->quantities($this->send([$step('f-5', -10, 1)])['lists'][$this->list]));
        self::assertSame([[4, false]], $this->quantities($this->write($online)));
    }

    public function testAnExactQuantityOrAnotherUnitChosenLaterWinsOverAStep(): void
    {
        $step = ['id' => 'g-1', 'at' => self::moment(-300), 'op' => 'step', 'delta' => 1, 'unit' => 'piece'];
        // Exacte, plus recente: dans les deux ordres d'arrivee, elle reste.
        $this->start(3, -600);
        $this->send([$step]);
        self::assertSame([[9, false]], $this->quantities($this->write(['quantity' => 9])));
        $this->start(3, -600);
        $this->write(['quantity' => 9]);
        $result = $this->send([['id' => 'g-2'] + $step]);
        self::assertSame(['conflict'], array_column($result['rejected'], 'reason'));
        self::assertSame([[9, false]], $this->quantities($result['lists'][$this->list]));
        // Exacte, plus ancienne: arrivee avant, la difference s'y ajoute; arrivee apres, elle est refusee et dite.
        $exact = ['id' => 'g-3', 'at' => self::moment(-400), 'op' => 'qty', 'quantity' => 9];
        $this->start(3, -600);
        $this->send([$exact]);
        self::assertSame([[10, false]], $this->quantities($this->send([['id' => 'g-4'] + $step])['lists'][$this->list]));
        $this->start(3, -600);
        $this->send([['id' => 'g-5'] + $step]);
        $result = $this->send([['id' => 'g-6'] + $exact]);
        self::assertSame([['conflict'], [[4, false]]], [array_column($result['rejected'], 'reason'), $this->quantities($result['lists'][$this->list])]);
        // Autre sorte d'unite que l'ecran ne montrait pas: une piece de plus ne se compte pas en kilos.
        $this->start(3, -600);
        $this->write(['unit' => 'kg']);
        $late = $this->send([['id' => 'g-7', 'at' => self::moment(5)] + $step]);
        self::assertStringContainsString('L\'unité de « Mimolette » a changé', $late['rejected'][0]['message'] ?? '');
        self::assertStringContainsString('L\'unité de « Mimolette » a changé', $this->write(['step' => 1, 'stepUnit' => 'piece'])['note']['message'] ?? '');
        // Meme sorte: convertie.
        self::assertSame([[3.5, false]], $this->quantities($this->write(['step' => 500, 'stepUnit' => 'g'])));
    }

    public function testStepsStayBetweenTheStepOfTheButtonAndTheLargestQuantity(): void
    {
        $this->start(9998);
        self::assertArrayNotHasKey('note', $this->write(['step' => 1, 'stepUnit' => 'piece']));
        $top = $this->write(['step' => 1, 'stepUnit' => 'piece']);
        self::assertSame([[9999, false]], $this->quantities($top));
        self::assertStringContainsString('ne dépasse pas 9 999', $top['note']['message'] ?? '');

        // Deux « − » faits sur deux ecrans qui montraient 2.
        $this->start(2, -600);
        $minus = static fn (string $id): array => ['id' => $id, 'at' => self::moment(-300), 'op' => 'step', 'delta' => -1, 'unit' => 'piece'];
        $this->send([$minus('h-1')]);
        $low = $this->send([$minus('h-2')]);
        self::assertSame([['h-2'], [[1, false]]], [$low['applied'], $this->quantities($low['lists'][$this->list])]);
        self::assertStringContainsString('« Mimolette » reste à 1', $low['notes'][0]['message'] ?? '');
        $this->write(['step' => 'beaucoup']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAPlusOnALineTickedMeanwhileStaysToTake(): void
    {
        $plus = ['id' => 'i-1', 'at' => self::moment(-300), 'op' => 'step', 'delta' => 1, 'unit' => 'piece', 'checked' => false];
        $tick = ['id' => 'i-2', 'at' => self::moment(-200), 'op' => 'check', 'shown' => ['quantity' => 3, 'unit' => 'piece']];
        foreach ([[$plus, $tick], [$tick, $plus]] as $index => $order) {
            $this->start(3, -600);
            foreach ($order as $gesture) {
                $result = $this->send([['id' => $gesture['id'] . $index] + $gesture]);
            }
            self::assertSame([[1, false], [3, true]], $this->quantities($result['lists'][$this->list]));
        }
    }

    /**
     * @dataProvider stepsOnATickedLine
     *
     * @param list<int>                          $deltas appuis faits sur un ecran qui montre la ligne a prendre
     * @param list<array{0: int|float, 1: bool}> $lines  la liste a la fin
     */
    public function testOppositeStepsOnALineTickedMeanwhileCancelOut(array $deltas, array $lines, ?string $said): void
    {
        foreach (['un envoi', 'un envoi par geste', 'coche faite apres', 'en ligne'] as $way) {
            $this->start(6, -600);
            $this->send([['id' => 'k-0', 'at' => self::moment($way === 'coche faite apres' ? -100 : -300), 'op' => 'check', 'shown' => ['quantity' => 6, 'unit' => 'piece']]]);
            $gestures = [];
            foreach ($deltas as $index => $delta) {
                $gestures[] = ['id' => 'k-' . ($index + 1), 'at' => self::moment(-200 + $index), 'op' => 'step', 'delta' => $delta, 'unit' => 'piece', 'checked' => false];
            }
            if ($way === 'en ligne') {
                foreach ($gestures as $gesture) {
                    $state = $this->write(['step' => $gesture['delta'], 'stepUnit' => 'piece', 'stepChecked' => false, 'at' => $gesture['at'], 'ids' => ['step' => $gesture['id']]]);
                }
                self::assertSame($lines, $this->quantities($state ?? []), $way);
            } else {
                foreach ($way === 'un envoi par geste' ? array_map(static fn (array $one): array => [$one], $gestures) : [$gestures] as $sent) {
                    $result = $this->send($sent);
                    self::assertSame([], $result['rejected'], $way);
                }
                self::assertSame($lines, $this->quantities($result['lists'][$this->list] ?? []), $way);
            }
            if ($way === 'un envoi') {
                // Le message dit la ligne telle qu'elle est a la fin de l'envoi, ou rien quand il n'en reste pas.
                self::assertSame($said === null ? [] : [$said], array_column($result['notes'] ?? [], 'message'));
            }
            self::assertSame($lines, $this->quantities($this->send($gestures)['lists'][$this->list]), $way . ', renvoye');
            $this->forget();
        }
    }

    /** @return iterable<string, array{0: list<int>, 1: list<array{0: int|float, 1: bool}>, 2: ?string}> */
    public static function stepsOnATickedLine(): iterable
    {
        $said = '« Mimolette » a été coché entre-temps : ce que vous avez ajouté est sur une ligne de %d à prendre.';
        yield 'plus, moins' => [[1, -1], [[6, true]], null];
        yield 'moins, plus' => [[-1, 1], [[6, true]], null];
        yield 'plus, plus, moins' => [[1, 1, -1], [[1, false], [6, true]], sprintf($said, 1)];
        yield 'moins, plus, plus' => [[-1, 1, 1], [[1, false], [6, true]], sprintf($said, 1)];
        yield 'plus, moins, moins' => [[1, -1, -1], [[5, true]], null];
        yield 'plus, moins, plus' => [[1, -1, 1], [[1, false], [6, true]], sprintf($said, 1)];
    }

    public function testAMinusOnALineTickedMeanwhileIsTakenFromTheLineOfTheRest(): void
    {
        // La liste demande 5, l'autre ecran en montrait 3 et les coche: 2 restent a prendre.
        $this->start(5, -600);
        $this->send([['id' => 'l-1', 'at' => self::moment(-300), 'op' => 'check', 'shown' => ['quantity' => 3, 'unit' => 'piece']]]);
        $result = $this->send([['id' => 'l-2', 'at' => self::moment(-200), 'op' => 'step', 'delta' => -1, 'unit' => 'piece', 'checked' => false]]);
        self::assertSame([[1, false], [3, true]], $this->quantities($result['lists'][$this->list]));
        // Decochee ensuite: les « − » d'avant ne sont pas rendus par un « + ».
        $this->write(['checked' => false]);
        self::assertSame([[5, false]], $this->quantities($this->write(['step' => 1, 'stepUnit' => 'piece'])));
    }

    public function testTheTickOfAnAdditionLeftToTakeIsUndoneOnItsOwnLine(): void
    {
        // Ajout recu, puis les 3 autres coches par un ecran qui ne montrait pas l'ajout.
        $tick = ['op' => 'check', 'shown' => ['quantity' => 1, 'unit' => 'piece'], 'own' => ['add' => 'm-1', 'quantity' => 1, 'unit' => 'piece', 'checked' => false]];
        $untick = ['op' => 'uncheck', 'own' => ['add' => 'm-1', 'quantity' => 1, 'unit' => 'piece', 'checked' => true]];
        foreach ([1, 2] as $sends) {
            $this->start(3, -600);
            $this->send([['id' => 'm-1', 'at' => self::moment(-400), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-m', 'key' => $this->key('Mimolette'), 'quantity' => 1]]);
            $this->send([['id' => 'm-2', 'at' => self::moment(-300), 'op' => 'check', 'shown' => ['quantity' => 3, 'unit' => 'piece']]]);
            $both = [['id' => 'm-3', 'at' => self::moment(-200)] + $tick, ['id' => 'm-4', 'at' => self::moment(-190)] + $untick];
            if ($sends === 2) {
                self::assertSame([[1, true], [3, true]], $this->quantities($this->send([$both[0]])['lists'][$this->list]));
            }
            self::assertSame([[1, false], [3, true]], $this->quantities($this->send($both)['lists'][$this->list]));
            $this->forget();
        }
    }

    // Reponse perdue: ce que la premiere disait est redit.

    public function testWhatAGestureChangedOtherwiseIsSaidAgainWhenItIsSentAgain(): void
    {
        $shown = ['quantity' => 1, 'unit' => 'piece'];
        $cases = [
            'coche' => [4, null, ['op' => 'check', 'shown' => $shown], ['checked' => true, 'shown' => $shown], 'votre écran : 1 coché, comme sur votre écran, et une ligne de 3 à prendre.'],
            'plus' => [3, ['checked' => true], ['op' => 'step', 'delta' => 1, 'unit' => 'piece', 'checked' => false], ['step' => 1, 'stepUnit' => 'piece', 'stepChecked' => false], 'a été coché entre-temps'],
            'moins' => [1, null, ['op' => 'step', 'delta' => -1, 'unit' => 'piece'], ['step' => -1, 'stepUnit' => 'piece'], 'reste à 1'],
        ];
        foreach ($cases as $name => [$quantity, $before, $gesture, $body, $said]) {
            foreach (['file', 'ligne'] as $way) {
                $this->start($quantity, -600);
                if ($before !== null) {
                    $this->write($before);
                }
                $id = 'n-' . $name . '-' . $way;
                $gesture = ['id' => $id, 'at' => self::moment(5)] + $gesture;
                $online = $body + ['ids' => [$gesture['op'] => $id]];
                $first = $way === 'file' ? $this->send([$gesture])['notes'][0]['message'] ?? '' : $this->write($online)['note']['message'] ?? '';
                self::assertStringContainsString($said, $first, $id);
                foreach ([1, 2] as $time) {
                    $again = $this->send([$gesture]);
                    self::assertSame([[$id], [$first]], [$again['applied'], array_column($again['notes'], 'message')], $id . ' ' . $time);
                }
                self::assertSame($first, $this->write($online)['note']['message'] ?? '', $id);
            }
        }
        // Ajout qui depasse la quantite la plus grande.
        $this->start(9999, -600);
        $add = ['id' => 'n-ajout', 'at' => self::moment(5), 'op' => 'add', 'item' => null, 'tempId' => 'tmp-n', 'key' => $this->key('Mimolette'), 'quantity' => 1];
        $first = $this->send([$add]);
        $again = $this->send([$add]);
        self::assertCount(1, $first['notes']);
        self::assertSame([$first['notes'], ['tmp-n' => $this->line]], [$again['notes'], $again['idMap']]);
        $online = $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'quantity' => 1, 'id' => 'n-ajout']);
        self::assertSame($first['notes'][0]['message'], $online['note']['message'] ?? '');
    }

    /** « − » sur une ligne que l'ecran montre a sa quantite la plus petite: seule cette quantite s'en va. */
    public function testAMinusOnTheSmallestQuantityOnlyRemovesTheQuantityOfTheScreen(): void
    {
        $plus = ['step' => 4, 'stepUnit' => 'piece', 'stepChecked' => false];
        $tick = ['checked' => true, 'shown' => ['quantity' => 1, 'unit' => 'piece']];
        $left = 'La liste demandait plus de « Mimolette » que votre écran : 1 retiré, comme sur votre écran, et il en reste %s.';
        foreach ([
            'rien ailleurs' => [[], [], null],
            'plus' => [[$plus], [[4, false]], sprintf($left, '4 à prendre')],
            'quantite exacte' => [[['quantity' => 5]], [[4, false]], sprintf($left, '4 à prendre')],
            'cochee, reste a prendre' => [[$plus, $tick], [[3, false], [1, true]], sprintf($left, '3 à prendre')],
            'cochee, reste d\'un seul' => [[['quantity' => 2], $tick], [[1, true]], sprintf($left, '1 déjà coché')],
            'cochee avec cinq' => [[$plus, ['checked' => true]], [[4, true]], sprintf($left, '4 déjà cochés')],
            'autre unite' => [[['unit' => 'kg', 'quantity' => 2]], [[2, false]], 'L\'unité de « Mimolette » a changé depuis un autre appareil : votre modification n\'a pas été appliquée.'],
        ] as $name => [$elsewhere, $expected, $said]) {
            foreach (['file', 'ligne'] as $way) {
                $this->start(1, -600);
                foreach ($elsewhere as $body) {
                    $this->write($body);
                }
                $id = 'm-' . substr(md5($name), 0, 8) . '-' . $way;
                $shown = ['quantity' => 1, 'unit' => 'piece'];
                $gesture = ['id' => $id, 'at' => self::moment(5), 'op' => 'remove', 'shown' => $shown, 'checked' => false];
                $online = ['remove' => true, 'shown' => $shown, 'stepChecked' => false, 'ids' => ['remove' => $id]];
                $result = $way === 'file' ? $this->send([$gesture]) : $this->write($online);
                self::assertSame($expected, $this->quantities($way === 'file' ? $result['lists'][$this->list] : $result), $name . ' ' . $way);
                self::assertSame($said, $way === 'file' ? $result['notes'][0]['message'] ?? $result['rejected'][0]['message'] ?? null : $result['note']['message'] ?? null, $name . ' ' . $way);
                if ($name === 'autre unite') {
                    continue;
                }
                // Renvoye par la file, puis par l'adresse en ligne: rien n'est refait, et le message revient.
                foreach ([1, 2] as $time) {
                    $again = $this->send([$gesture]);
                    self::assertSame([[$id], $expected, $said], [$again['applied'], $this->quantities($again['lists'][$this->list]), $again['notes'][0]['message'] ?? null], $name . ' ' . $way . ' ' . $time);
                }
                $again = $this->write($online);
                self::assertSame([$expected, $said], [$this->quantities($again), $again['note']['message'] ?? null], $name . ' ' . $way);
            }
        }
    }

    public function testAMinusOnTheSmallestQuantityMadeBeforeAChangeElsewhere(): void
    {
        $minus = ['op' => 'remove', 'at' => self::moment(-300), 'shown' => ['quantity' => 1, 'unit' => 'piece'], 'checked' => false];
        // Un ajout fait plus tard: la difference s'applique quand meme.
        $this->start(1, -600);
        $this->add(4);
        self::assertSame([[4, false]], $this->quantities($this->send([['id' => 'o-1'] + $minus])['lists'][$this->list]));
        // Une quantite exacte choisie plus tard l'emporte, et c'est dit.
        $this->start(1, -600);
        $this->write(['quantity' => 9]);
        $result = $this->send([['id' => 'o-2'] + $minus]);
        self::assertSame([[9, false]], $this->quantities($result['lists'][$this->list]));
        self::assertStringContainsString('« Mimolette » reste dans la liste : votre retrait n\'a pas été appliqué', $result['rejected'][0]['message']);
        // Un « + » fait ensuite sur une ligne cochee entre-temps rend ce que ce « − » a pris.
        $this->start(5, -600);
        $this->write(['checked' => true]);
        $plus = ['id' => 'o-4', 'op' => 'step', 'at' => self::moment(-200), 'delta' => 1, 'unit' => 'piece', 'checked' => false];
        self::assertSame([[5, true]], $this->quantities($this->send([['id' => 'o-3'] + $minus, $plus])['lists'][$this->list]));
        // « Retirer » une ligne de 3 qui en demande 5: 2 demeurent, a prendre comme cochees.
        foreach ([[false, '2 à prendre'], [true, '2 déjà cochés']] as [$checked, $said]) {
            $this->start(3, -600);
            $this->write(['quantity' => 5, 'checked' => $checked]);
            $kept = $this->write(['remove' => true, 'shown' => ['quantity' => 3, 'unit' => 'piece'], 'stepChecked' => $checked]);
            self::assertSame([[2, $checked]], $this->quantities($kept));
            self::assertSame('La liste demandait plus de « Mimolette » que votre écran : 3 retirés, comme sur votre écran, et il en reste ' . $said . '.', $kept['note']['message'] ?? null);
        }
        // Une ligne qui n'a rien de plus, changee depuis: le retrait fait avant est refuse.
        $this->start(1, -600);
        $this->write(['checked' => true]);
        $result = $this->send([['id' => 'o-5'] + $minus]);
        self::assertSame([[1, true]], $this->quantities($result['lists'][$this->list]));
        self::assertStringContainsString('« Mimolette » reste dans la liste', $result['rejected'][0]['message']);
        // La part d'une ligne ecrite dans une unite de la meme sorte.
        $this->start(1, -600);
        $this->write(['unit' => 'kg', 'quantity' => 1]);
        $grams = $this->write(['remove' => true, 'shown' => ['quantity' => 50, 'unit' => 'g'], 'stepChecked' => false]);
        self::assertSame([[0.95, false]], $this->quantities($grams));
    }

    public function testRemovingTheTakenLinesOnlyRemovesThoseOfTheScreen(): void
    {
        [$milk, $flour, $kept] = $this->lines();
        $screen = [self::shown($this->line, 3, true), self::shown($milk, 1, false), self::shown($kept, 2, true)];
        // Ailleurs: une ligne cochee, une autre decochee, une quantite cochee portee de 3 a 5.
        $this->write(['checked' => true, 'quantity' => 5]);
        $this->post($this->item($milk), ['checked' => true]);
        $this->post($this->item($flour), ['checked' => true]);
        $body = ['removeChecked' => true, 'id' => 'w-1', 'lines' => $screen];
        $said = 'La liste demandait plus de « Mimolette » que votre écran : 3 retirés, comme sur votre écran, et il en reste 2 déjà cochés.'
            . ' « Pain » a été décoché entre-temps : il reste dans la liste.'
            . ' « Lait » et « Farine » ont été cochés entre-temps, sans que votre écran les montre : ils restent dans la liste, cochés.';
        // Envoye trois fois sous le meme identifiant: retire une fois, et le message revient.
        foreach ([1, 2, 3] as $time) {
            $state = $this->post($this->whole(), $body);
            self::assertSame([['Farine', 1, true], ['Lait', 1, true], ['Mimolette', 2, true], ['Pain', 2, false]], self::named($state), (string) $time);
            self::assertSame($said, $state['note']['message'] ?? null, (string) $time);
        }
        // L'ecran a jour: tout ce qu'il montre pris s'en va, sans message.
        $state = $this->post($this->whole(), ['removeChecked' => true, 'id' => 'w-2', 'lines' => self::screen($state)]);
        self::assertSame([['Pain', 2, false]], self::named($state));
        self::assertArrayNotHasKey('note', $state);

        // Une ligne montree prise, d'une autre sorte d'unite depuis, demeure; une ligne deja partie ne gene pas.
        $this->start(3);
        $this->write(['checked' => true]);
        $this->write(['unit' => 'kg', 'quantity' => 2]);
        $state = $this->post($this->whole(), ['removeChecked' => true, 'id' => 'w-3', 'lines' => [self::shown($this->line, 3, true), self::shown($milk, 1, true)]]);
        self::assertSame([['Mimolette', 2, true]], self::named($state));
        self::assertStringContainsString('L\'unité de « Mimolette » a changé', $state['note']['message'] ?? '');

        // Une page chargee avant une mise a jour ne joint pas ses lignes: toutes les lignes cochees s'en vont.
        self::assertSame([], self::named($this->post($this->whole(), ['removeChecked' => true])));
    }

    public function testUntickingEverythingOnlyUnticksTheLinesOfTheScreen(): void
    {
        [$milk, $flour, $bread] = $this->lines();
        $screen = [self::shown($this->line, 3, true), self::shown($milk, 1, false), self::shown($bread, 2, true)];
        $this->write(['checked' => true]);
        $this->post($this->item($milk), ['checked' => true]);
        // Le meme produit, ajoute ailleurs: l'ecran ne le montrait pas, sa ligne reste a part.
        $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'quantity' => 4]);
        $body = ['uncheckAll' => true, 'id' => 'u-1', 'lines' => $screen];
        foreach ([1, 2] as $time) {
            $state = $this->post($this->whole(), $body);
            self::assertSame([['Farine', 1, false], ['Lait', 1, true], ['Mimolette', 3, false], ['Mimolette', 4, false], ['Pain', 2, false]], self::named($state), (string) $time);
            self::assertSame('« Lait » a été coché entre-temps, sans que votre écran le montre : il reste coché.', $state['note']['message'] ?? null, (string) $time);
        }
        // Une ligne cochee de nouveau apres ce geste le reste quand il est renvoye.
        $this->write(['checked' => true]);
        self::assertContains(['Mimolette', 3, true], self::named($this->post($this->whole(), $body)));

        // La part cochee et le reste a prendre se reunissent, que l'ecran montre le reste ou non.
        foreach ([true, false] as $restShown) {
            $this->start(3);
            $this->write(['quantity' => 5]);
            $split = $this->write(['checked' => true, 'shown' => ['quantity' => 3, 'unit' => 'piece']]);
            self::assertSame([[2, false], [3, true]], $this->quantities($split));
            $state = $this->post($this->whole(), ['uncheckAll' => true, 'id' => 'u-2-' . (int) $restShown, 'lines' => $restShown ? self::screen($split) : [self::shown($this->line, 3, true)]]);
            self::assertSame([[5, false]], $this->quantities($state));
            self::assertArrayNotHasKey('note', $state);
        }
    }

    public function testFinishingAListNamesWhatTheScreenDidNotShowToTake(): void
    {
        [$milk, $flour, $bread] = $this->lines();
        $this->write(['checked' => true]);
        $screen = [self::shown($this->line, 3, true), self::shown($bread, 2, true)];
        $this->post($this->item($bread), ['checked' => true]);
        foreach ([1, 2] as $time) {
            $state = $this->post($this->whole(), ['completed' => true, 'id' => 'f-1', 'lines' => $screen]);
            self::assertTrue($state['list']['completed']);
            self::assertCount(4, $state['items']);
            self::assertSame('La liste est terminée, mais « Lait » et « Farine » sont encore à prendre, sans que votre écran les montre. « Rouvrir cette liste » la remet en cours.', $state['note']['message'] ?? null, (string) $time);
        }
        // Ce que l'ecran montrait a prendre n'est pas redit.
        self::assertArrayNotHasKey('note', $this->post($this->whole(), ['completed' => true, 'id' => 'f-2', 'lines' => self::screen($state)]));
        self::assertArrayNotHasKey('note', $this->post($this->whole(), ['completed' => false]));
    }

    public function testTheListsPageOnlyArchivesTheListItShowed(): void
    {
        // La page est affichee, puis la liste change ailleurs, puis « Archiver » est envoye.
        $archive = function (callable $elsewhere): array {
            $form = $this->client->request('GET', '/courses/shopping-lists')->filter('form[action$="' . $this->list . '/archive"]')->form();
            $elsewhere();
            $this->client->submit($form);
            self::assertResponseRedirects('/courses/shopping-lists');
            $flashes = json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true, 512, JSON_THROW_ON_ERROR);
            $this->em()->clear();
            $list = $this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $this->list]);

            return [$list?->isArchived(), implode(' ', array_merge(...array_values($flashes)))];
        };
        $free = fn (string $label): array => $this->post('/courses/shop/add', ['list' => $this->list, 'label' => $label, 'quantity' => 1]);
        $refused = '« Essai » n\'a pas été archivée : elle a changé depuis l\'affichage de cette page.';

        // Ajouts: nommes. La page revenue montre la liste a jour, un second appui l'archive.
        $this->start(3);
        [$archived, $said] = $archive(static function () use ($free): void { $free('Lait'); $free('Farine'); });
        self::assertFalse($archived);
        self::assertStringContainsString($refused . ' Ajoutés depuis : « Lait » et « Farine ».', $said);
        [$archived, $said] = $archive(static fn (): null => null);
        self::assertTrue($archived);
        self::assertStringContainsString('La liste de courses a été archivée.', $said);

        // Un seul ajout, puis un changement sans ajout.
        $this->start(3);
        [$archived, $said] = $archive(static fn (): array => $free('Lait'));
        self::assertFalse($archived);
        self::assertStringContainsString($refused . ' Ajouté depuis : « Lait ».', $said);
        [$archived, $said] = $archive(fn (): array => $this->write(['checked' => true]));
        self::assertFalse($archived);
        self::assertStringContainsString($refused, $said);
        self::assertStringNotContainsString('depuis : «', $said);

        // Le compteur a avance, mais la liste est celle que la page montrait.
        [$archived] = $archive(function (): void { $this->write(['quantity' => 5]); $this->write(['quantity' => 3]); });
        self::assertTrue($archived);
    }

    public function testTheQuantityTickedIsWrittenInTheSingularBelowTwo(): void
    {
        foreach ([[1.0, 'piece', '1 coché,'], [2.0, 'piece', '2 cochés,'], [0.5, 'kg', 'kg coché,'], [1.5, 'kg', 'kg coché,'], [2.0, 'kg', 'kg cochés,']] as [$quantity, $unit, $said]) {
            $this->start(9);
            $this->write(['unit' => $unit, 'quantity' => 9]);
            self::assertStringContainsString($said, $this->write(['checked' => true, 'shown' => ['quantity' => $quantity, 'unit' => $unit]])['note']['message'] ?? '');
        }
    }

    // Outils.

    /** Une nouvelle liste avec une ligne de Mimolette. $at: heure de ce premier geste, en secondes d'ecart. */
    private function start(int $quantity, int $at = 0): void
    {
        $list = (new CourseShoppingList())->setUser($this->user())->setName('Essai');
        $this->em()->persist($list);
        $this->em()->flush();
        $this->list = $list->getPublicId();
        $state = $this->post('/courses/shop/add', ['list' => $this->list, 'key' => $this->key('Mimolette'), 'quantity' => $quantity, 'at' => self::moment($at)]);
        $this->line = $state['items'][0]['id'];
    }

    /**
     * Une nouvelle liste: 3 Mimolette et 1 Lait a prendre, 1 Farine, 2 Pain (articles hors catalogue).
     *
     * @return array{0: string, 1: string, 2: string} les lignes de Lait, Farine et Pain
     */
    private function lines(): array
    {
        $this->start(3);
        $ids = [];
        foreach (['Lait' => 1, 'Farine' => 1, 'Pain' => 2] as $label => $quantity) {
            $state = $this->post('/courses/shop/add', ['list' => $this->list, 'label' => $label, 'quantity' => $quantity]);
            $ids[] = array_column($state['items'], 'id', 'name')[$label];
        }

        return $ids;
    }

    private function whole(): string
    {
        return '/courses/shop/lists/' . $this->list;
    }

    /** @return array{id: string, quantity: int|float, unit: string, checked: bool} une ligne telle que l'ecran la montre */
    private static function shown(string $line, int|float $quantity, bool $checked): array
    {
        return ['id' => $line, 'quantity' => $quantity, 'unit' => 'piece', 'checked' => $checked];
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<array{id: string, quantity: int|float, unit: string, checked: bool}> toutes les lignes, telles qu'un ecran a jour les montre
     */
    private static function screen(array $state): array
    {
        return array_map(static fn (array $line): array => self::shown($line['id'], $line['qty'], (bool) $line['checked']), $state['items']);
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<array{0: string, 1: int|float, 2: bool}>
     */
    private static function named(array $state): array
    {
        $rows = array_map(static fn (array $line): array => [$line['name'], $line['qty'], (bool) $line['checked']], $state['items']);
        sort($rows);

        return $rows;
    }

    /** Les identifiants de geste deja recus resservent a la liste suivante. */
    private function forget(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM course_shop_gesture');
        $this->em()->clear();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function write(array $body): array
    {
        return $this->post($this->item($this->line), $body);
    }

    /**
     * @param list<array<string, mixed>> $gestures sans « item »: sur la premiere ligne
     *
     * @return array<string, mixed>
     */
    private function send(array $gestures): array
    {
        return $this->replay(array_map(fn (array $gesture): array => $gesture + ['list' => $this->list, 'item' => $this->line], $gestures));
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

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private static function moment(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.000Z';
    }
}
