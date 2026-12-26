<?php

namespace App\Tests\Unit;

use App\Entity\BankTransaction;
use App\Model\BankIncomingLine;
use App\Service\BankStatementMatcher;
use PHPUnit\Framework\TestCase;

final class BankStatementMatcherTest extends TestCase
{
    /** @dataProvider labels */
    public function testTheShopIsRecognisedInTheLabelOfTheBank(string $label, string $chain, string $name, bool $expected): void
    {
        self::assertSame($expected, BankStatementMatcher::namesShop($label, ['chain' => $chain, 'name' => $name]));
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function labels(): iterable
    {
        yield 'majuscules et accents' => ['CB INTERMARCHE 07/11', 'Intermarché', 'Commune Nord', true];
        yield 'point et initiale' => ['CB E.LECLERC COMMUNE', 'E.Leclerc', '', true];
        yield 'initiale absente' => ['PAIEMENT CB LECLERC 0711', 'E.Leclerc', '', true];
        yield 'initiale a part' => ['CB E LECLERC DRIVE', 'E.Leclerc Drive', '', true];
        yield 'numero colle' => ['CB LIDL1234 COMMUNE', 'Lidl', '', true];
        yield 'abreviation' => ['CB ITM COMMUNE', 'Intermarché', '', true];
        yield 'mot coupe' => ['CB CARREF COMMUNE', 'Carrefour', '', true];
        yield 'nom en deux mots' => ['CB SUPER U COMMUNE', 'Super U', '', true];
        yield 'enseigne U' => ['CB HYPER U COMMUNE', 'U', '', true];
        yield 'mot commun seul' => ['CB SUPER MARCHE COMMUNE', 'Super U', '', false];
        yield 'autre enseigne' => ['CB AUCHAN COMMUNE', 'Lidl', '', false];
        yield 'nom contenu dans un autre mot' => ['CB PAULINE COIFFURE', 'Paul', '', false];
        yield 'commerce sans enseigne' => ['CB BOUCHERIE EXEMPLE', '', 'Boucherie Exemple', true];
        yield 'meme metier, autre nom' => ['CB BOUCHERIE AUTRE', '', 'Boucherie Exemple', false];
    }

    /**
     * Repartition attendue, quel que soit l'ordre du fichier.
     *
     * @dataProvider statements
     *
     * @param array<string, array<string, array{int, bool}>> $possible ligne => operation => [ecart en jours, nommee]
     * @param array<string, string>                          $expected
     */
    public function testTheAssignmentDoesNotDependOnTheOrderOfTheFile(array $possible, array $expected): void
    {
        $operations = [];
        foreach ($possible as $list) {
            foreach (array_keys($list) as $name) {
                $operations[$name] ??= new BankTransaction();
            }
        }
        foreach ([array_keys($possible), array_reverse(array_keys($possible))] as $order) {
            $options = $lines = [];
            foreach ($order as $index => $label) {
                $lines[$index] = new BankIncomingLine(new \DateTimeImmutable('2026-11-10'), -10.0, $label);
                $options[$index] = [];
                foreach ($possible[$label] as $name => [$gap, $named]) {
                    $options[$index][] = ['operation' => $operations[$name], 'gap' => $gap, 'named' => $named];
                }
            }
            $found = [];
            foreach (BankStatementMatcher::assign($options, $lines) as $index => $operation) {
                $found[$order[$index]] = array_search($operation, $operations, true);
            }
            ksort($found);
            self::assertSame($expected, $found);
        }
    }

    /** @return iterable<string, array{array<string, array<string, array{int, bool}>>, array<string, string>}> */
    public static function statements(): iterable
    {
        yield 'l\'enseigne passe avant la date' => [['l1' => ['a' => [0, false], 'b' => [3, false]], 'l2' => ['a' => [4, true], 'b' => [1, false]]], ['l1' => 'b', 'l2' => 'a']];
        yield 'puis la date la plus proche' => [['l1' => ['a' => [3, false], 'b' => [1, false]], 'l2' => ['a' => [2, false], 'b' => [2, false]]], ['l1' => 'b', 'l2' => 'a']];
        yield 'deux achats ne donnent pas trois depenses' => [['l1' => ['a' => [1, false], 'b' => [4, false]], 'l2' => ['a' => [2, false]]], ['l1' => 'b', 'l2' => 'a']];
        yield 'enseigne nommee sur les deux' => [['l1' => ['a' => [2, true], 'b' => [1, false]], 'l2' => ['a' => [1, false], 'b' => [2, true]]], ['l1' => 'a', 'l2' => 'b']];
        yield 'plus de lignes que d\'operations' => [['l1' => ['a' => [3, false]], 'l2' => ['a' => [1, false]], 'l3' => ['a' => [2, false]]], ['l2' => 'a']];
        yield 'aucune operation' => [['l1' => []], []];
    }

    public function testALongStatementOfTheSameAmountIsAssignedQuickly(): void
    {
        $options = $lines = $days = [];
        $operations = array_map(static fn (): BankTransaction => new BankTransaction(), range(0, 299));
        foreach (range(0, 299) as $index) {
            $lines[$index] = new BankIncomingLine((new \DateTimeImmutable('2026-01-01'))->modify('+' . $index . ' days'), -1.0, 'PARKING');
            $options[$index] = [];
            foreach (range(max(0, $index - 4), min(299, $index + 4)) as $day) {
                $options[$index][] = ['operation' => $operations[$day], 'gap' => abs($day - $index), 'named' => false];
            }
        }
        $start = microtime(true);
        $found = BankStatementMatcher::assign($options, $lines);
        self::assertLessThan(15, microtime(true) - $start);
        foreach (range(0, 299) as $index) {
            $days[] = array_search($found[$index], $operations, true);
        }
        self::assertSame(range(0, 299), $days);
    }
}
