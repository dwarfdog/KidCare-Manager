<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProductAlias;
use App\Entity\CourseStoreAlias;
use PHPUnit\Framework\TestCase;

/**
 * La forme sous laquelle deux libelles sont compares: ni les accents ni la ponctuation ne comptent.
 *
 * Les alias enregistres portent cette forme (migration Version20261204120000).
 */
final class CourseStoreAliasTest extends TestCase
{
    /** @dataProvider sameLabels */
    public function testAccentsCaseAndPunctuationDoNotCount(string $expected, string ...$labels): void
    {
        foreach ($labels as $label) {
            self::assertSame($expected, CourseStoreAlias::normalize($label), $label);
        }
        // Une forme deja calculee ne change plus: la migration et le code donnent le meme resultat.
        self::assertSame($expected, CourseStoreAlias::normalize($expected));
    }

    /** @return iterable<string, list<string>> */
    public static function sameLabels(): iterable
    {
        yield 'accents et majuscules' => ['cafe moulu', 'CAFE MOULU', 'Café moulu', '  café   MOULU '];
        yield 'signe de pourcentage' => ['creme uht 18', 'Crème UHT 18%', 'CREME UHT 18 %', 'Creme UHT 18%'];
        yield 'trait d\'union' => ['coca cola', 'COCA-COLA', 'Coca Cola', 'coca_cola'];
        yield 'virgule ou point' => ['pomme de terre 2 5kg', 'Pomme de terre 2,5kg', 'Pomme de terre 2.5kg'];
        yield 'libelle coupe par le ticket' => ['st yorre eau gazeu', 'ST YORRE EAU GAZEU..', 'ST YORRE EAU GAZEU'];
        yield 'point ou tiret' => ['klc miwa 9 0 5l', 'KLC. Miwa 9/0,5l', 'KLC- Miwa 9/0,5l'];
        yield 'trema ou circonflexe' => ['snack gout oignon', 'Snack goût oignon', 'Snack goüt oignon'];
        yield 'allemand' => ['musli 750g', 'Müsli 750g', 'MUSLI 750G'];
        yield 'magasin' => ['lidl exempleville', 'Lidl Exempleville', 'LIDL - EXEMPLEVILLE', 'Lidl-Exempleville'];
        yield 'rien que des signes' => ['', '***', ' -- ', ''];
    }

    public function testWhatStillTellsTwoLabelsApart(): void
    {
        // La ponctuation devient un espace, elle ne disparait pas: « 1,5L » n'est pas « 15L ».
        self::assertNotSame(CourseStoreAlias::normalize('Eau 1,5L'), CourseStoreAlias::normalize('Eau 15L'));
        self::assertNotSame(CourseStoreAlias::normalize('Lait 1/2 écrémé'), CourseStoreAlias::normalize('Lait 12 écrémé'));
        // Les chiffres et les lettres comptent toujours.
        self::assertNotSame(CourseStoreAlias::normalize('Oeufs x6'), CourseStoreAlias::normalize('Oeufs x12'));
        // Une lettre liee n'est pas un accent: elle reste telle quelle.
        self::assertSame('œufs frais', CourseStoreAlias::normalize('Œufs frais'));
        self::assertSame('sußkartoffel', CourseStoreAlias::normalize('Süßkartoffel'));
    }

    public function testBothKindsOfAliasStoreThatForm(): void
    {
        self::assertSame('creme uht 18', (new CourseProductAlias())->setNormalizedLabel('Crème UHT 18%')->getNormalizedLabel());
        self::assertSame('lidl exempleville', (new CourseStoreAlias())->setNormalizedLabel('LIDL - Exempleville')->getNormalizedLabel());
    }
}
