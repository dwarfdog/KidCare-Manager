<?php

namespace App\Tests\Functional;

use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\Recognition\CourseLineHinter;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Long ticket relu par Claude dont une partie echoue: les lignes de la lecture precedente restent a leur place, et rien
 * de connu (total, date, paiement) n'est efface.
 *
 * Les tickets sont inventes et le client est simule: il rend les articles ecrits dans le texte recu.
 */
final class CourseReceiptAssemblyTest extends KernelTestCase
{
    private EntityManagerInterface $manager;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('partie')->setEmail('partie@example.test')->setPassword('x');
        $this->manager->persist($this->user);
        $this->manager->flush();
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15)->setAiAutoEnabled(true);
        $this->manager->flush();
        FakeReceiptAiClient::$response = [];
        FakeReceiptAiClient::$calls = [];
    }

    protected function tearDown(): void
    {
        FakeReceiptAiClient::$response = FakeReceiptAiClient::$reply = null;
        parent::tearDown();
    }

    /**
     * @dataProvider failures
     *
     * @param int $first premiere ligne de la partie qui echoue
     */
    public function testAFailedPartKeepsTheLinesOfThePreviousReading(int $count, int $part, int $parts, int $first, int $last): void
    {
        $receipt = $this->receipt($count);
        $this->answer($part);
        static::getContainer()->get(CourseReceiptImportService::class)->rereadWithAi($this->user, $receipt, null, '', '');
        $this->manager->flush();

        self::assertCount($parts, FakeReceiptAiClient::$calls);
        $expected = array_map(static fn (int $rank): string => self::label($rank, $rank < $first || $rank > $last), range(1, $count));
        self::assertSame($expected, $this->labels($receipt));
        self::assertSame([self::total($count), '2026-11-07'], [$receipt->getDetectedTotal(), $receipt->getPurchaseDate()?->format('Y-m-d')]);
        self::assertSame(self::total($count), $receipt->getLinesPaidSum());
        self::assertSame([self::total($count)], array_column($receipt->getDetectedPayments(), 'amount'));
        $notes = implode("\n", $receipt->getReadingNotes());
        self::assertStringContainsString(sprintf(
            'la partie %d sur %d du ticket n\'a pas été lue (Service injoignable). %d lignes de la lecture précédente y sont gardées : de la ligne %d (« %s ») à la ligne %d (« %s »)',
            $part, $parts, $last - $first + 1, $first, self::label($first, false), $last, self::label($last, false),
        ), $notes);
        self::assertStringContainsString('payées une seconde fois', $notes);
        self::assertStringNotContainsString('Ajoutez-les à la main', $notes);
        self::assertSame($part === $parts, str_contains($notes, 'Claude n\'a pas lu le total'));
        self::assertSame($part === 1, str_contains($notes, 'la date (07/11/2026)'));
    }

    /** @return iterable<string, array{int, int, int, int, int}> */
    public static function failures(): iterable
    {
        yield '150 lignes, premiere partie' => [150, 1, 2, 1, 70];
        yield '150 lignes, derniere partie' => [150, 2, 2, 71, 150];
        yield '300 lignes, premiere partie' => [300, 1, 4, 1, 70];
        yield '300 lignes, partie du milieu' => [300, 3, 4, 141, 210];
        yield '300 lignes, derniere partie' => [300, 4, 4, 211, 300];
    }

    /** Lignes precedentes qui ne ressemblent pas au texte du ticket: rien ne change, et la raison est dite. */
    public function testAReadingThatCannotBePlacedIsLeftUntouched(): void
    {
        $receipt = $this->receipt(150);
        foreach ($receipt->getLines() as $index => $line) {
            $line->setEncryptedRawLabel($this->secret('@@ ' . str_repeat(chr(65 + $index % 26), 12)));
        }
        $before = $this->labels($receipt);
        $this->answer(1);
        try {
            static::getContainer()->get(CourseReceiptImportService::class)->rereadWithAi($this->user, $receipt, null, '', '');
            self::fail('Des lignes impossibles à replacer ne sont pas mélangées.');
        } catch (CourseAiException $exception) {
            self::assertStringContainsString('elle n\'a pas changé', $exception->getMessage());
            self::assertStringContainsString('payé de nouveau', $exception->getMessage());
        }
        self::assertSame($before, $this->labels($receipt));
    }

    /** Ticket lu en une demande, sans total ni date: ceux deja connus restent. */
    public function testAnUnreadTotalOrDateNeverErasesTheKnownOne(): void
    {
        $receipt = $this->receipt(10);
        FakeReceiptAiClient::$reply = fn (string $instruction): array => ['total_to_pay' => null, 'purchase_date' => null, 'payments' => [], 'store_name' => null] + self::read($instruction);
        static::getContainer()->get(CourseReceiptImportService::class)->rereadWithAi($this->user, $receipt, null, '', '');
        self::assertSame([18.0, 18.0, '2026-11-07'], [$receipt->getDetectedTotal(), $receipt->getTotalAmount(), $receipt->getPurchaseDate()?->format('Y-m-d')]);
        self::assertSame([18.0], array_column($receipt->getDetectedPayments(), 'amount'));
        self::assertSame('EXEMPLE VILLE', static::getContainer()->get(BankEncryptionService::class)->decrypt($receipt->getEncryptedStoreNameGuess()));
        self::assertSame(array_map(static fn (int $rank): string => self::label($rank, true), range(1, 10)), $this->labels($receipt));
        self::assertSame(1, preg_match('/^Claude n\'a pas lu le total \(18,00.€\), les paiements et la date \(07\/11\/2026\) : la lecture précédente est gardée pour cela\.$/mu', implode("\n", $receipt->getReadingNotes())));
    }

    /** La lecture faite d'office a l'arrivee du ticket est reunie de la meme facon avant d'etre comparee. */
    public function testTheAutomaticReadingIsAssembledToo(): void
    {
        $receipt = $this->receipt(300);
        $text = $this->text(300);
        // Lecture locale: une ligne de la derniere partie manque, le total n'est pas atteint; Claude lit cette partie.
        $lines = array_map(static fn (int $rank): CourseParsedLine => new CourseParsedLine(self::label($rank, false), 1.0, 'piece', self::price($rank), self::price($rank)), array_diff(range(1, 300), [290]));
        $local = new CourseParsedReceipt('EXEMPLE VILLE', new \DateTimeImmutable('2026-11-07'), self::total(300), array_values($lines));
        $this->answer(2);
        $read = (new \ReflectionMethod(CourseReceiptImportService::class, 'withAiReading'))->invoke(static::getContainer()->get(CourseReceiptImportService::class), $receipt, $local, $text, '', '', '', 'auto');
        self::assertCount(300, $read->lines);
        self::assertTrue($read->balanced());
        self::assertStringContainsString('de la ligne 71', implode("\n", $read->warnings));
    }

    /** Le client simule rend chaque partie, sauf celle de ce rang. */
    /** Facture dont le moyen de paiement est imprime au-dessus des articles: les articles partent, et reviennent. */
    public function testTheItemsPrintedUnderThePaymentMethodAreReadByClaude(): void
    {
        $receipt = $this->invoice(['LAMPE BUREAU 24,90', 'ABAT JOUR 12,50', 'AMPOULE LED 6,60'], 48.0);
        FakeReceiptAiClient::$reply = self::readInvoice(...);
        static::getContainer()->get(CourseReceiptImportService::class)->rereadWithAi($this->user, $receipt, null, '', '');
        $this->manager->flush();

        self::assertSame(['Livraison', 'Lampe Bureau', 'Abat Jour', 'Ampoule Led'], $this->labels($receipt));
        self::assertSame(48.0, $receipt->getLinesPaidSum());
        self::assertStringNotContainsString('pas été montré', implode("\n", $receipt->getReadingNotes()));
        $hinter = static::getContainer()->get(CourseLineHinter::class);
        self::assertSame(0, $hinter->heldBack($receipt));
        // La demande sur les lignes non reconnues les porte aussi.
        FakeProductAiClient::$asked = [];
        FakeProductAiClient::$asker = static fn (): ?array => null;
        try {
            $hinter->ask($this->user, $receipt);
            $asked = implode("\n", array_column(FakeProductAiClient::$asked, 'instruction'));
        } finally {
            FakeProductAiClient::$asker = null;
            FakeProductAiClient::$asked = [];
        }
        foreach (['Lampe Bureau', 'Abat Jour', 'Ampoule Led'] as $label) {
            self::assertStringContainsStringIgnoringCase($label, $asked);
        }
    }

    /** Une ligne a montant retiree du texte envoye garde la lecture precedente, a sa place, et une remarque le dit. */
    public function testALineClaudeWasNotShownKeepsThePreviousReading(): void
    {
        $receipt = $this->invoice(['LAMPE BUREAU 24,90', 'AMPOULE LED 6,60'], 43.5, 'JETON TERMINAL-ID 8,00');
        FakeReceiptAiClient::$reply = self::readInvoice(...);
        $service = static::getContainer()->get(CourseReceiptImportService::class);
        foreach ([1, 2] as $time) {
            $service->rereadWithAi($this->user, $receipt, null, '', '');
            $this->manager->flush();

            self::assertStringNotContainsString('JETON', FakeReceiptAiClient::$calls[0]['instruction'] ?? json_encode(FakeReceiptAiClient::$calls[0]));
            self::assertCount(4, $this->labels($receipt), 'lecture ' . $time);
            self::assertSame('JETON TERMINAL-ID', $this->labels($receipt)[1]);
            self::assertSame(43.5, $receipt->getLinesPaidSum());
            self::assertStringContainsString('1 ligne à montant n\'a pas été montrée à Claude', implode("\n", $receipt->getReadingNotes()));
        }
    }

    /** Le prix d'une ligne non montree est parfois seul sur la ligne du dessous: elle est gardee et dite de la meme facon. */
    public function testALineWithItsPriceBelowIsCountedToo(): void
    {
        $receipt = $this->invoice(['LAMPE BUREAU 24,90', 'AMPOULE LED 6,60'], 43.5, 'JETON TERMINAL-ID 8,00');
        $text = static::getContainer()->get(BankEncryptionService::class)->decrypt((string) $receipt->getEncryptedOcrRawText());
        $receipt->setEncryptedOcrRawText($this->secret(str_replace('JETON TERMINAL-ID 8,00', "JETON TERMINAL-ID\n8,00", $text)));
        $this->manager->flush();
        FakeReceiptAiClient::$reply = self::readInvoice(...);
        static::getContainer()->get(CourseReceiptImportService::class)->rereadWithAi($this->user, $receipt, null, '', '');
        $this->manager->flush();

        self::assertStringNotContainsString('JETON', (string) json_encode(FakeReceiptAiClient::$calls[0]));
        self::assertContains('JETON TERMINAL-ID', $this->labels($receipt));
        self::assertStringContainsString('1 ligne à montant n\'a pas été montrée à Claude', implode("\n", $receipt->getReadingNotes()));
    }

    /** @return array<string, mixed> */
    private static function readInvoice(string $instruction): array
    {
        preg_match('/<ocr_text>\n(.*)\n<\/ocr_text>/s', $instruction, $text);
        preg_match_all('/^((?:LIVRAISON|LAMPE|ABAT|AMPOULE|JETON)[A-Z -]*) (\d+),(\d+)$/m', $text[1] ?? '', $items, \PREG_SET_ORDER);

        return [
            'store_name' => 'BOUTIQUE EXEMPLE', 'chain' => null, 'country' => null, 'purchase_date' => '2026-11-12', 'total_to_pay' => str_contains($text[1] ?? '', 'Total TTC') ? (float) str_replace(',', '.', (string) preg_replace('/.*Total TTC (\S+).*/s', '$1', $text[1])) : null,
            'lines' => array_map(static fn (array $item): array => ['label' => mb_convert_case($item[1], MB_CASE_TITLE), 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => (float) ($item[2] . '.' . $item[3]), 'line_total' => (float) ($item[2] . '.' . $item[3]), 'discount' => 0, 'barcode' => null], $items),
            'payments' => [], 'notes' => '',
        ];
    }

    /** @param list<string> $items */
    private function invoice(array $items, float $total, ?string $first = null): CourseReceipt
    {
        $priced = ['LIVRAISON 4,00', ...($first !== null ? [$first] : []), ...$items];
        $text = ['BOUTIQUE EXEMPLE', 'FACTURE 2026-11', '12/11/2026', ...array_slice($priced, 0, $first !== null ? 2 : 1), 'Mode de paiement', 'CARTE BANCAIRE', 'Designation Montant', ...$items,
            'Total TTC ' . number_format($total, 2, ',', ''), 'TVA 20% 8,00', 'Merci de votre achat'];
        $receipt = (new CourseReceipt())->setUser($this->user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-11-12'))->setTotalAmount($total)->setDetectedTotal($total)->setEncryptedStoreNameGuess($this->secret('BOUTIQUE EXEMPLE'))
            ->setEncryptedOcrRawText($this->secret(implode("\n", $text)));
        foreach ($priced as $line) {
            $price = (float) str_replace(',', '.', (string) strrchr($line, ' '));
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret(substr($line, 0, (int) strrpos($line, ' '))))->setQuantity(1)->setUnit('piece')->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_LOW));
        }
        $this->manager->persist($receipt);
        $this->manager->flush();

        return $receipt;
    }

    private function answer(int $failed): void
    {
        FakeReceiptAiClient::$reply = static function (string $instruction) use ($failed): array {
            if (str_contains($instruction, sprintf('This is part %d of ', $failed))) {
                throw new CourseAiException('Service injoignable.');
            }

            return self::read($instruction);
        };
    }

    /** @return array<string, mixed> */
    private static function read(string $instruction): array
    {
        preg_match('/<ocr_text>\n(.*)\n<\/ocr_text>/s', $instruction, $text);
        preg_match_all('/^(ARTICLE NUMERO \d+) (\d),(\d+) A$/m', $text[1] ?? '', $items, \PREG_SET_ORDER);
        $total = preg_match('/^TOTAL A PAYER (\d+),(\d+)/m', $text[1] ?? '', $found) === 1 ? (float) ($found[1] . '.' . $found[2]) : null;

        return [
            'store_name' => str_contains($text[1] ?? '', 'EXEMPLE VILLE') ? 'EXEMPLE VILLE' : null, 'chain' => null, 'country' => null,
            'purchase_date' => str_contains($text[1] ?? '', '07/11/2026') ? '2026-11-07' : null, 'total_to_pay' => $total,
            'lines' => array_map(static fn (array $item): array => ['label' => str_replace('ARTICLE', 'Article', $item[1]), 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => (float) ($item[2] . '.' . $item[3]), 'line_total' => (float) ($item[2] . '.' . $item[3]), 'discount' => 0, 'barcode' => null], $items),
            'payments' => $total !== null ? [['label' => 'CARTE BANCAIRE', 'kind' => 'card', 'amount' => $total]] : [], 'notes' => '',
        ];
    }

    /** Libelle lu par Claude, ou par l'application (un article sur sept y est mal lu). */
    private static function label(int $rank, bool $claude): string
    {
        return $claude ? sprintf('Article NUMERO %04d', $rank) : sprintf($rank % 7 === 0 ? 'ART1CLE NUMER0 %04d' : 'ARTICLE NUMERO %04d', $rank);
    }

    /** Les articles valent 2,35 et 1,25, tour a tour. */
    private static function price(int $rank): float
    {
        return $rank % 2 === 0 ? 1.25 : 2.35;
    }

    private static function total(int $count): float
    {
        return round(array_sum(array_map(self::price(...), range(1, $count))), 2);
    }

    private function text(int $count): string
    {
        $total = number_format(self::total($count), 2, ',', '');

        return implode("\n", ['EXEMPLE VILLE', '07/11/2026 10:12', ...array_map(static fn (int $rank): string => sprintf('ARTICLE NUMERO %04d %s A', $rank, number_format(self::price($rank), 2, ',', '')), range(1, $count)),
            'TOTAL A PAYER ' . $total . ' EUR', 'CARTE BANCAIRE ' . $total, 'Montant TVA 0,57', 'Merci de votre visite']);
    }

    private function receipt(int $count): CourseReceipt
    {
        $total = self::total($count);
        $receipt = (new CourseReceipt())->setUser($this->user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-11-07'))->setTotalAmount($total)->setDetectedTotal($total)->setEncryptedStoreNameGuess($this->secret('EXEMPLE VILLE'))
            ->setDetectedPayments([['label' => 'CB', 'amount' => $total, 'kind' => 'card']])->setEncryptedOcrRawText($this->secret($this->text($count)));
        foreach (range(1, $count) as $rank) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret(self::label($rank, false)))->setQuantity(1)->setUnit('piece')->setUnitPrice(self::price($rank))->setLineTotal(self::price($rank))->setConfidence(CourseReceiptLine::CONFIDENCE_LOW));
        }
        $this->manager->persist($receipt);
        $this->manager->flush();

        return $receipt;
    }

    /** @return list<string> */
    private function labels(CourseReceipt $receipt): array
    {
        $encryption = static::getContainer()->get(BankEncryptionService::class);

        return array_values(array_map(static fn (CourseReceiptLine $line): string => $encryption->decrypt($line->getEncryptedRawLabel()), $receipt->getLines()->toArray()));
    }

    private function secret(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }
}
