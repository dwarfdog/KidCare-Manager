<?php

namespace App\Tests\Unit\Bank;

use App\Service\BankNaturalSorter;
use PHPUnit\Framework\TestCase;

final class BankNaturalSorterTest extends TestCase
{
    public function testAccentsDoNotSendWordsToTheEnd(): void
    {
        $sorted = (new BankNaturalSorter())->sort(['Vélo', 'Transport', 'Voitures', 'Téléphone', 'Épargne', 'Enfants'], static fn (string $name): string => $name);

        self::assertSame(['Enfants', 'Épargne', 'Téléphone', 'Transport', 'Vélo', 'Voitures'], $sorted);
    }

    public function testNumbersAreComparedByValue(): void
    {
        $sorted = (new BankNaturalSorter())->sort(['Passeport Crédit 2500', 'Passeport Crédit 1500', 'Prêt 10', 'Prêt 2'], static fn (string $name): string => $name);

        self::assertSame(['Passeport Crédit 1500', 'Passeport Crédit 2500', 'Prêt 2', 'Prêt 10'], $sorted);
    }

    public function testCaseIsIgnored(): void
    {
        self::assertSame(0, (new BankNaturalSorter())->compare('claude', 'Claude'));
    }
}
