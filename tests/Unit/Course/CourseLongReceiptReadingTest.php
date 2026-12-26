<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseAiUsage;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Model\CourseParsedReceipt;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiBudgetException;
use App\Service\Course\Ai\CourseAiClientInterface;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptParts;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Lecture d'un long ticket par Claude en plusieurs demandes: chaque ligne une seule fois, dans l'ordre, total et
 * paiements de la fin, une reservation par demande, et les parties lues gardees quand une autre echoue.
 *
 * Les tickets sont inventes et le client est simule: il rend les articles ecrits dans le texte recu.
 */
final class CourseLongReceiptReadingTest extends TestCase
{
    /** @var list<CourseAiUsage> */
    private array $usages = [];
    /** @var list<string> */
    private array $order = [];

    /** @dataProvider sizes */
    public function testEveryLineIsReadOnceInOrder(int $lines, int $requests): void
    {
        $client = $this->client();
        $receipt = $this->read($client, $this->text($lines));

        self::assertCount($requests, $client->instructions);
        self::assertSame($this->labels($lines), array_map(static fn ($line): string => $line->rawLabel, $receipt->lines));
        self::assertSame([self::total($lines), true], [$receipt->total, $receipt->balanced()]);
        self::assertSame(['EXEMPLE VILLE', '2026-11-07'], [$receipt->storeNameGuess, $receipt->date?->format('Y-m-d')]);
        self::assertSame([['CARTE BANCAIRE', self::total($lines)]], array_map(static fn ($payment): array => [$payment->label, $payment->amount], $receipt->payments));
        self::assertSame([], $receipt->warnings);
        // Une demande n'est reservee qu'une fois la precedente reglee.
        self::assertSame(array_merge(...array_fill(0, $requests, ['reserve', 'envoi', 'regle'])), $this->order);
        self::assertSame(array_fill(0, $requests, [CourseAiUsage::STATUS_OK, true]), array_map(static fn (CourseAiUsage $usage): array => [$usage->getStatus(), $usage->isAdopted()], $this->usages));
        foreach ($client->instructions as $rank => $instruction) {
            // Le masquage vaut pour chaque partie, et chacune sait laquelle elle est.
            self::assertStringNotContainsString('PRENOM', $instruction);
            self::assertStringNotContainsString('2990001234567', $instruction);
            self::assertSame($requests > 1, str_contains($instruction, sprintf('This is part %d of %d.', $rank + 1, $requests)));
        }
    }

    /** @return iterable<string, array{int, int}> */
    public static function sizes(): iterable
    {
        yield '67 lignes' => [67, 1];
        yield '150 lignes' => [150, 2];
        yield '300 lignes' => [300, 4];
        yield '1 000 lignes' => [1000, 14];
    }

    /** Une remise, un poids ou une quantite restent avec leur article, meme quand la partie est pleine. */
    public function testACutNeverSeparatesAnItemFromWhatCompletesIt(): void
    {
        $blocks = [
            ["CAFE MOULU 4,10 A", 'REMISE FIDELITE -0,50'],
            ['BANANES 1,20 A', '0,532 kg x 2,25 EUR/kg'],
            ['YAOURT NATURE', '2 x 1,50 3,00 A'],
            ['EAU GAZEUSE 2,40 A', 'Pfand 0,25 A'],
            ['PAIN COMPLET 2,30 A'],
        ];
        for ($shift = 0; $shift < 9; ++$shift) {
            $lines = array_map(static fn (int $rank): string => 'LAIT DEMI ECREME 1,1' . $rank . ' A', $shift > 0 ? range(1, $shift) : []);
            $first = [];
            for ($index = 0; $index < 120; ++$index) {
                $first[count($lines)] = true;
                array_push($lines, ...$blocks[$index % 5]);
            }
            $starts = CourseReceiptParts::split($lines);
            self::assertGreaterThan(2, count($starts));
            foreach (array_slice($starts, 1) as $start) {
                self::assertTrue(isset($first[$start]) || $start < $shift, sprintf('Coupure avant « %s ».', $lines[$start]));
            }
        }
    }

    /** @dataProvider failures */
    public function testAFailedPartKeepsTheOthers(int $part, string $failure, array $read, array $statuses, array $notes): void
    {
        $client = $this->client();
        $client->failures[$part] = $failure;
        $receipt = $this->read($client, $this->text(300));

        $labels = $this->labels(300);
        $sizes = [70, 70, 70, 90];
        $expected = [];
        foreach ($read as $rank) {
            array_push($expected, ...array_slice($labels, array_sum(array_slice($sizes, 0, $rank)), $sizes[$rank]));
        }
        self::assertSame($expected, array_map(static fn ($line): string => $line->rawLabel, $receipt->lines));
        self::assertSame($statuses, array_map(static fn (CourseAiUsage $usage): string => $usage->getStatus(), $this->usages));
        self::assertSame($notes, $receipt->warnings);
        self::assertSame($notes, array_values(array_filter($receipt->warnings, CourseAiReader::isPartNote(...))));
        self::assertSame(in_array(3, $read, true) ? 540.0 : null, $receipt->total);
    }

    /** @return iterable<string, array{int, string, list<int>, list<string>, list<string>}> */
    public static function failures(): iterable
    {
        $ok = CourseAiUsage::STATUS_OK;
        yield 'reponse coupee' => [2, 'max_tokens', [0, 2, 3], [$ok, CourseAiUsage::STATUS_ERROR, $ok, $ok], [
            'Lecture par Claude incomplète : la partie 2 sur 4 du ticket n\'a pas été lue (La réponse de Claude est incomplète ou illisible). Il manque les lignes du ticket de « ARTICLE NUMERO 0071 2,35 A » à « ARTICLE NUMERO 0140 1,25 A ». Ajoutez-les à la main.',
        ]];
        yield 'refus' => [1, 'refusal', [1, 2, 3], [CourseAiUsage::STATUS_REFUSED, $ok, $ok, $ok], [
            'Lecture par Claude incomplète : la partie 1 sur 4 du ticket n\'a pas été lue (Claude a décliné la lecture de ce ticket). Il manque les lignes du ticket de « EXEMPLE VILLE » à « ARTICLE NUMERO 0070 1,25 A ». Ajoutez-les à la main.',
        ]];
        yield 'un envoi echoue' => [3, 'envoi', [0, 1, 3], [$ok, $ok, CourseAiUsage::STATUS_ERROR, $ok], [
            'Lecture par Claude incomplète : la partie 3 sur 4 du ticket n\'a pas été lue (Service injoignable). Il manque les lignes du ticket de « ARTICLE NUMERO 0141 2,35 A » à « ARTICLE NUMERO 0210 1,25 A ». Ajoutez-les à la main.',
        ]];
        yield 'budget epuise' => [3, 'budget', [0, 1], [$ok, $ok], [
            'Lecture par Claude incomplète : les parties 3 à 4 sur 4 du ticket n\'ont pas été lues (Budget épuisé). Il manque les lignes du ticket de « ARTICLE NUMERO 0141 2,35 A » à « Merci de votre visite » ; le total et les paiements, imprimés à la fin, peuvent manquer aussi. Ajoutez-les à la main.',
        ]];
    }

    /** Aucune partie lue: la premiere erreur remonte, et deux envois echoues de suite arretent les demandes. */
    public function testNothingReadGivesTheFirstError(): void
    {
        $client = $this->client();
        $client->failures = [1 => 'envoi', 2 => 'envoi', 3 => 'envoi', 4 => 'envoi'];
        try {
            $this->read($client, $this->text(300));
            self::fail('Une lecture sans aucune partie doit lever une erreur.');
        } catch (CourseAiException $exception) {
            self::assertSame('Service injoignable.', $exception->getMessage());
        }
        self::assertCount(2, $client->instructions);
    }

    /** Fichier de plusieurs tickets: il n'est pas coupe, et une reponse trop longue dit quoi faire. */
    public function testAFileOfSeveralReceiptsIsNotCut(): void
    {
        $client = $this->client();
        $this->read($client, $this->text(150), 'Read only receipt number 1.');
        self::assertCount(1, $client->instructions);
        $client->failures[2] = 'max_tokens';
        $this->expectExceptionMessage('Envoyez-le seul dans un fichier');
        $this->read($client, $this->text(150), 'Read only receipt number 1.');
    }

    private function read(PartsAiClient $client, string $text, ?string $focus = null): CourseParsedReceipt
    {
        $settings = $this->createMock(CourseSettingsRepository::class);
        $settings->method('forUser')->willReturn(new CourseSettings());
        $budget = $this->createMock(CourseAiBudget::class);
        $budget->method('reserve')->willReturnCallback(function (User $user, string $model, string $purpose, string $trigger) use ($client): CourseAiUsage {
            if (($client->failures[count($client->instructions) + 1] ?? null) === 'budget') {
                throw new CourseAiBudgetException('Budget épuisé.');
            }
            $this->order[] = 'reserve';

            return $this->usages[] = (new CourseAiUsage())->setUser($user)->setModel($model)->setPurpose($purpose)->setTrigger($trigger)->setStatus(CourseAiUsage::STATUS_RESERVED);
        });
        $budget->method('settle')->willReturnCallback(function (): void {
            $this->order[] = 'regle';
        });
        $budget->method('settleFailure')->willReturnCallback(static function (CourseAiUsage $usage): void {
            $usage->setStatus(CourseAiUsage::STATUS_ERROR);
        });
        $client->sent = function (): void {
            $this->order[] = 'envoi';
        };
        $redactor = new CourseReceiptRedactor();
        $image = new ImageTextExtractor('tesseract', 'fra');
        $reader = new CourseAiReader($client, $redactor, new CourseReceiptImageMasker($image, new PdfTextExtractor($image, ''), $redactor), $settings, $this->createMock(CourseAiUsageRepository::class), $budget);
        $receipt = $reader->read(new User(), null, $text, null, '', '', CourseAiUsage::TRIGGER_MANUAL, $focus);
        $reader->markAdopted();

        return $receipt;
    }

    /** Les articles valent 2,35 et 1,25, tour a tour. */
    private static function total(int $count): float
    {
        return round(intdiv($count + 1, 2) * 2.35 + intdiv($count, 2) * 1.25, 2);
    }

    /** @return list<string> */
    private function labels(int $count): array
    {
        return array_map(static fn (int $rank): string => sprintf('ARTICLE NUMERO %04d', $rank), range(1, $count));
    }

    private function text(int $count): string
    {
        $total = number_format(self::total($count), 2, ',', '');

        return implode("\n", ['EXEMPLE VILLE', '07/11/2026 10:12', ...array_map(static fn (string $label, int $rank): string => $label . ($rank % 2 === 0 ? ' 1,25 A' : ' 2,35 A'), $this->labels($count), range(1, $count)),
            'TOTAL A PAYER ' . $total . ' EUR', 'CARTE BANCAIRE ' . $total, 'Montant TVA 0,57', 'Vous avez été accueilli par PRENOM', 'Votre carte Lidl Plus', 'N° 2990001234567', 'Merci de votre visite']);
    }

    private function client(): PartsAiClient
    {
        return new PartsAiClient();
    }
}

/** Client simule: rend les articles ecrits dans le texte recu, ou l'echec demande pour ce rang. */
final class PartsAiClient implements CourseAiClientInterface
{
    /** @var list<string> */
    public array $instructions = [];
    /** @var array<int, string> echec par rang de demande */
    public array $failures = [];
    public ?\Closure $sent = null;

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(string $model, string $system, string $instruction, array $images, array $schema, int $maxTokens = 16000): array
    {
        $this->instructions[] = $instruction;
        ($this->sent)();
        $failure = $this->failures[count($this->instructions)] ?? null;
        if ($failure === 'envoi') {
            throw new CourseAiException('Service injoignable.');
        }
        preg_match('/<ocr_text>\n(.*)\n<\/ocr_text>/s', $instruction, $text);
        preg_match_all('/^(ARTICLE NUMERO \d+) (\d+),(\d+) A$/m', $text[1], $items, \PREG_SET_ORDER);
        $total = preg_match('/^TOTAL A PAYER (\d+),(\d+)/m', $text[1], $found) === 1 ? (float) ($found[1] . '.' . $found[2]) : null;

        return ['json' => (string) json_encode([
            'store_name' => str_contains($text[1], 'EXEMPLE VILLE') ? 'EXEMPLE VILLE' : null, 'chain' => null, 'country' => null,
            'purchase_date' => str_contains($text[1], '07/11/2026') ? '2026-11-07' : null, 'total_to_pay' => $total,
            'lines' => array_map(static fn (array $item): array => ['label' => $item[1], 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => (float) ($item[2] . '.' . $item[3]), 'line_total' => (float) ($item[2] . '.' . $item[3]), 'discount' => 0, 'barcode' => null], $items),
            'payments' => $total !== null ? [['label' => 'CARTE BANCAIRE', 'kind' => 'card', 'amount' => $total]] : [], 'notes' => '',
        ]), 'model' => $model, 'stopReason' => $failure ?? 'end_turn', 'inputTokens' => 1000, 'outputTokens' => 1000];
    }
}
