<?php

namespace App\Tests\Unit;

use App\Entity\BankCategory;
use App\Service\BankCategoryKeywords;
use PHPUnit\Framework\TestCase;

/** Table des familles proposees d'apres le nom d'une categorie. */
final class BankCategoryKeywordsTest extends TestCase
{
    /** @dataProvider names */
    public function testTheFamilyIsReadFromTheName(string $name, ?string $family): void
    {
        self::assertSame($family, BankCategoryKeywords::family($name), $name);
    }

    /** @return iterable<array{string, ?string}> */
    public static function names(): iterable
    {
        yield ['Alimentation', BankCategory::FAMILY_NEED];
        yield ['Hygiène- Produits d\'entretien', BankCategory::FAMILY_NEED];
        yield ['Habillement / Chaussures', BankCategory::FAMILY_NEED];
        yield ['Bricolage & Jardin', BankCategory::FAMILY_NEED];
        yield ['Assurance habitation', BankCategory::FAMILY_NEED];
        yield ['Assurance vie', BankCategory::FAMILY_SAVING];
        yield ['Épargne retraite', BankCategory::FAMILY_SAVING];
        yield ['Restaurants', BankCategory::FAMILY_WANT];
        yield ['IA', BankCategory::FAMILY_WANT];
        yield ['Jeux vidéo', BankCategory::FAMILY_WANT];
        // Un mot court ne vaut que pour un mot entier: « Médiathèque » ne contient pas « ia ».
        yield ['Médiathèque', null];
        yield ['Distributeur Espèces', null];
        yield ['À classer', null];
    }

    public function testTheCatchAllCategoryIsRecognisedWhateverItsCase(): void
    {
        self::assertTrue(BankCategoryKeywords::isCatchAll('À classer'));
        self::assertTrue(BankCategoryKeywords::isCatchAll(' a CLASSER '));
        self::assertFalse(BankCategoryKeywords::isCatchAll('Alimentation'));
    }
}
