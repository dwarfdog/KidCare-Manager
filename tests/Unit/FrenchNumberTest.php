<?php

namespace App\Tests\Unit;

use App\Form\Extension\PastedNumberExtension;
use App\Service\BankRequestResolver;
use App\Service\Course\CourseContentParser;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CourseUnits;
use App\Service\FrenchNumber;
use App\Service\TabularExport;
use App\Twig\TextExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Forms;

/** Un montant affiche ne se coupe jamais en fin de ligne; un export garde des espaces ordinaires. */
final class FrenchNumberTest extends TestCase
{
    public function testAnAmountNeverBreaks(): void
    {
        self::assertSame("1\u{00A0}234\u{00A0}567,50\u{202F}€", FrenchNumber::money(1234567.5));
        self::assertSame("-12\u{202F}€", FrenchNumber::money('-12.00', 0));
        self::assertSame("0,0140\u{202F}$", FrenchNumber::money(0.014, 4, '$'));
        self::assertSame('0,00', FrenchNumber::decimal(null));
        self::assertSame("12,95\u{202F}€ / kg", CourseUnits::unitPrice(12.95, 'kg'));
        self::assertSame("0,30\u{202F}€ / œuf", CourseUnits::price(0.3, 'œuf'));
        self::assertSame("reste -34,36\u{202F}€", TextExtension::frenchAmounts('reste -34.36 €'));
    }

    /** @dataProvider written */
    public function testAWrittenNumberIsReadWithItsSpacesAndItsSymbol(mixed $written, ?float $expected): void
    {
        self::assertSame($expected, FrenchNumber::parse($written));
        self::assertSame($expected, BankRequestResolver::parseAmount($written));
        self::assertSame($expected, CourseNumbers::tryParse(is_string($written) ? $written : ''));
    }

    /** @return iterable<string, array{mixed, ?float}> */
    public static function written(): iterable
    {
        yield 'espace ordinaire et symbole' => ['12,95 €', 12.95];
        yield 'montant affiche' => [FrenchNumber::money(1234567.5), 1234567.5];
        yield 'espaces ordinaires' => ['1 234,56', 1234.56];
        yield 'insecables' => ["1\u{00A0}234,56\u{00A0}€", 1234.56];
        yield 'fines insecables' => ["1\u{202F}234,56\u{202F}€", 1234.56];
        yield 'point des milliers' => ['1.234,56', 1234.56];
        yield 'signe moins typographique' => ["\u{2212}5,00 €", -5.0];
        yield 'point decimal' => ['12.5', 12.5];
        yield 'texte' => ['douze', null];
        yield 'vide' => ['', null];
        yield 'symbole seul' => ['€', null];
        yield 'absent' => [null, null];
        yield 'tableau' => [['12'], null];
    }

    /** La table de verite partagee avec assets/lib/money-text.js (tests/e2e/typed-amounts.spec.js). */
    public function testTheSharedTableOfTypedAmounts(): void
    {
        $factory = Forms::createFormFactoryBuilder()->addTypeExtensions([new PastedNumberExtension()])->getFormFactory();
        $wrong = [];
        $cells = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/amounts.json'), true, 8, \JSON_THROW_ON_ERROR);
        self::assertGreaterThan(60, count($cells));
        foreach ($cells as $cell) {
            foreach ([false => $cell['read'], true => $cell['percent'] ?? $cell['read']] as $percent => $expected) {
                $expected = $expected !== null ? (float) $expected : null;
                $form = $factory->create(NumberType::class, null, ['scale' => 6, 'percentage' => (bool) $percent, 'required' => false]);
                $form->submit($cell['typed']);
                $field = $form->isSynchronized() ? $form->getData() : 'refus';
                $blank = trim($cell['typed']) === '';
                if (FrenchNumber::parse($cell['typed'], (bool) $percent) !== $expected || $field !== ($expected ?? ($blank ? null : 'refus'))) {
                    $wrong[] = [$cell['typed'], (bool) $percent, FrenchNumber::parse($cell['typed'], (bool) $percent), $field, $expected];
                }
            }
        }
        self::assertSame([], $wrong);
    }

    /** Un champ de formulaire accepte un montant copie d'une page, et rend tel quel un texte illisible. */
    public function testAFormFieldReadsAPastedAmount(): void
    {
        $factory = Forms::createFormFactoryBuilder()->addTypeExtensions([new PastedNumberExtension()])->getFormFactory();
        foreach ([[NumberType::class, ['html5' => true, 'scale' => 2]], [NumberType::class, ['scale' => 2]], [MoneyType::class, []]] as [$type, $options]) {
            foreach (['1 234,56', "1\u{00A0}234,56\u{202F}€", '1234,56', '1234.56', '1.234,56 €'] as $text) {
                $form = $factory->create($type, null, $options);
                $form->submit($text);
                self::assertSame([true, 1234.56], [$form->isSynchronized(), $form->getData()], $type . ' ' . $text);
            }
            $form = $factory->create($type, null, $options);
            $form->submit('douze €');
            self::assertSame([false, 'douze €'], [$form->isSynchronized(), $form->getViewData()], $type);
        }
    }

    /** Une quantite de mille et plus ne se coupe pas entre ses chiffres; un export garde une espace ordinaire. */
    public function testAQuantityNeverBreaksBetweenItsDigits(): void
    {
        self::assertSame("1\u{00A0}000 g", CourseUnits::content(1000, 'g'));
        self::assertSame("12\u{00A0}500,5 ml", CourseUnits::quantity(12500.5, 'ml'));
        self::assertSame("les 1\u{00A0}500 g", CourseUnits::phrase(null, 1500, 'g'));
        self::assertSame('1 000 g', FrenchNumber::plain(CourseUnits::content(1000, 'g')));
        self::assertSame(['quantity' => 1000.0, 'unit' => 'g'], CourseContentParser::parseRecord(CourseUnits::content(1000, 'g')));
    }

    public function testAnExportKeepsOrdinarySpaces(): void
    {
        $handle = fopen('php://memory', 'w+');
        TabularExport::csv($handle, ['Prix ' . FrenchNumber::money(1234.5), 12.5]);
        rewind($handle);
        self::assertSame("\"Prix 1 234,50 €\";12.5\n", stream_get_contents($handle));
    }

    /** Aucun ecran n'ecrit un montant autrement que par les filtres « money » et « decimal ». */
    public function testEveryPageUsesTheSharedFormat(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/templates', \FilesystemIterator::SKIP_DOTS)) as $file) {
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/number_format\([^)]*\'\s\'\)|\}\}\s[€$]|\'\s[€$]|\d\s€</u', $line) === 1) {
                    $found[] = $file->getFilename() . ':' . ($number + 1);
                }
            }
        }
        self::assertSame([], $found);
    }

    /** Meme regle dans les messages du serveur; les commandes et l'agenda exporte gardent la leur. */
    public function testEveryMessageUsesTheSharedFormat(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (str_starts_with($name, 'Command/') || $name === 'Service/CareCalendarExporter.php') {
                continue;
            }
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/number_format\(.*\' \'\)|%[\d$]*[sd] [€$]/u', $line) === 1) {
                    $found[] = $name . ':' . ($number + 1);
                }
            }
        }
        self::assertSame([], $found);
    }
}
