<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseAiUsage;
use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiClientInterface;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\CourseContentParser;
use App\Service\Course\CourseUnits;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Retrait des lignes personnelles avant un envoi a l'exterieur, lecture par Claude (le service
 * exterieur est remplace par une reponse connue), contenance et prix ramene au kilo ou au litre.
 */
final class CourseAiAndContentTest extends TestCase
{
    public function testPersonalLinesAreRemovedAndTheRestIsKept(): void
    {
        $text = implode("\n", [
            'AUCHAN',
            'Vous avez été accueilli par PRENOM',
            'Le 05 septembre 2026 à 12:57:38',
            'Hôte(sse) : 0471',
            '*MIMOLETTE EXTRA VI.. 3,99',
            'Total 3,99 €',
            'Reçu CARTE BANCAIRE 3,99',
            'Numéro compte WAAOH !: 00000000',
            'Mme Prénom NOM	Facture éditée le :',
            '10 RUE DE L\'EXEMPLE	30/11/2026',
            '99000 EXEMPLEVILLE FRA	27/10/2026',
            'CARTE BANCAIRE',
            'BANQUE EXEMPLE',
            'a0000000031010',
            'LE 05-09-26 A 12-57-40',
            'No AUTO: 000000',
            'TICKET CLIENT',
            'A CONSERVER',
            'MERCI DE VOTRE VISITE',
            'PAN ############0000',
        ]);
        $clean = (new CourseReceiptRedactor())->clean($text);

        foreach (['PRENOM', 'Hôte', 'Prénom NOM', 'RUE DE L', 'EXEMPLEVILLE', 'BANQUE EXEMPLE', 'a0000000031010', 'No AUTO', '############0000'] as $personal) {
            self::assertStringNotContainsString($personal, $clean);
        }
        // Les articles, le total, le paiement et la date restent; le numero de fidelite aussi (choix de l'utilisateur).
        foreach (['MIMOLETTE', 'Total 3,99', 'Reçu CARTE BANCAIRE 3,99', 'Le 05 septembre 2026', 'WAAOH', 'MERCI DE VOTRE VISITE'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
        // La date de commande posee a cote de l'adresse du client est gardee seule.
        self::assertStringContainsString('[date] 27/10/2026', $clean);
    }

    /** Decision du 04/12/2026: « Client : nom » (avec l'adresse qui suit) et les IBAN sont retires eux aussi. */
    public function testACustomerNamedAfterTheWordClientAndAnIbanAreRemoved(): void
    {
        $clean = (new CourseReceiptRedactor())->clean(implode("\n", [
            'MAGASIN EXEMPLE',
            'Client : Jean DUPONT',
            '12 RUE DES LILAS',
            '67000 EXEMPLEVILLE',
            'PAIN DE MIE 1,20',
            'Client : fidélité 0,50',
            'Clients servis : 2',
            'LR06 PILE ALCALINE 3,49',
            'Virement sur IBAN ci-dessous',
            'FR76 3000 6000 0112 3456 7890 189',
            'DE89370400440532013000',
            'Total 4,19 €',
        ]));

        foreach (['DUPONT', 'LILAS', 'EXEMPLEVILLE', 'IBAN', 'FR76', 'DE8937'] as $personal) {
            self::assertStringNotContainsString($personal, $clean);
        }
        // Une ligne qui finit par un prix reste une ligne d'article, et un libelle qui a la forme d'un IBAN
        // sans en avoir les chiffres (« LR06 PILE ALCALINE ») n'est pas pris pour un IBAN.
        foreach (['MAGASIN EXEMPLE', 'PAIN DE MIE 1,20', 'Client : fidélité 0,50', 'Clients servis : 2', 'LR06 PILE ALCALINE 3,49', 'Total 4,19'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
    }

    public function testClaudeReadingBecomesAParsedReceiptAndTheCallIsCounted(): void
    {
        $response = [
            'store_name' => 'Auchan Exempleville', 'chain' => 'Auchan', 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 8.84,
            'lines' => [
                ['label' => 'CAROLA BLEUE EAU M', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 2.75, 'line_total' => 2.75, 'discount' => 0, 'barcode' => null],
                ['label' => 'SODASTREAM LI', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 5.99, 'line_total' => 5.99, 'discount' => 1.0, 'barcode' => '3661234567890'],
                ['label' => 'Consigne', 'kind' => 'deposit', 'quantity' => 2, 'unit' => 'piece', 'unit_price' => null, 'line_total' => 0.5, 'discount' => 0, 'barcode' => null],
                ['label' => 'Arrondi', 'kind' => 'adjustment', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => null, 'line_total' => 0.6, 'discount' => 0, 'barcode' => null],
            ],
            'payments' => [['label' => 'CARTE BANCAIRE', 'kind' => 'card', 'amount' => 8.84]],
            'notes' => 'Une ligne masquée ignorée.',
        ];
        $client = new class($response) implements CourseAiClientInterface {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            /** @param array<string, mixed> $response */
            public function __construct(private readonly array $response, public string $stopReason = 'end_turn')
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(string $model, string $system, string $instruction, array $images, array $schema): array
            {
                $this->calls[] = ['model' => $model, 'instruction' => $instruction, 'images' => count($images), 'schema' => $schema];

                return ['json' => json_encode($this->response) ?: null, 'model' => $model, 'stopReason' => $this->stopReason, 'inputTokens' => 7000, 'outputTokens' => 1200];
            }
        };
        /** @var list<CourseAiUsage> $usages */
        $usages = [];
        $reader = $this->reader($client, $usages, true);
        $user = new User();

        $receipt = $reader->read($user, null, "AUCHAN\nVous avez été accueilli par PRENOM\n*CAROLA BLEUE EAU M.. 2,75", null, '', '', CourseAiUsage::TRIGGER_AUTO);

        self::assertSame(['claude:claude-opus-5-5', 'Auchan Exempleville', '2026-11-07', 8.84, true], [$receipt->format, $receipt->storeNameGuess, $receipt->date?->format('Y-m-d'), $receipt->total, $receipt->balanced()]);
        self::assertSame([5.99, 1.0, '3661234567890'], [$receipt->lines[1]->lineTotal, $receipt->lines[1]->discount, $receipt->lines[1]->barcode]);
        self::assertSame([CourseReceiptLine::KIND_DEPOSIT, CourseReceiptLine::KIND_ADJUSTMENT], [$receipt->lines[2]->kind, $receipt->lines[3]->kind]);
        self::assertSame(CourseParsedPayment::KIND_CARD, $receipt->payments[0]->kind);
        self::assertSame(['Remarque de Claude : Une ligne masquée ignorée.'], $receipt->warnings);
        // Le texte envoye ne porte pas le nom du caissier.
        self::assertStringNotContainsString('PRENOM', $client->calls[0]['instruction']);
        self::assertStringContainsString('CAROLA BLEUE', $client->calls[0]['instruction']);
        // 7000 jetons a 4 $ et 1200 a 20 $ par million: 0,052 $.
        self::assertSame([CourseAiUsage::STATUS_OK, 7000, 1200, 0.052, CourseAiUsage::TRIGGER_AUTO], [$usages[0]->getStatus(), $usages[0]->getInputTokens(), $usages[0]->getOutputTokens(), $usages[0]->getEstimatedCost(), $usages[0]->getTrigger()]);
        $reader->markAdopted();
        self::assertTrue($usages[0]->isAdopted());

        // Lecture automatique: tant que le budget du compte est ouvert, plus du tout quand il est ferme ou epuise.
        self::assertTrue($reader->canReadAutomatically($user));
        self::assertFalse($this->reader($client, $usages, false)->canReadAutomatically($user));

        // Un refus est compte et signale, la lecture locale est alors gardee par l'appelant.
        $client->stopReason = 'refusal';
        try {
            $reader->read($user, null, 'texte', null, '', '', CourseAiUsage::TRIGGER_MANUAL);
            self::fail('Un refus doit lever une erreur lisible.');
        } catch (CourseAiException $exception) {
            self::assertStringContainsString('décliné', $exception->getMessage());
        }
        self::assertSame(CourseAiUsage::STATUS_REFUSED, $usages[1]->getStatus());
    }

    public function testContentIsReadFromALabelAndAPriceIsBroughtBackToTheKilo(): void
    {
        self::assertSame(['quantity' => 250.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('PRESIDENT EMMENTAL PLAQUE 250G'));
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('Pomme de terre 1,5kg'));
        self::assertSame(['quantity' => 700.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('SIROP MENTHE 70CL'));
        self::assertSame(['quantity' => 6.9, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('EAU MINER.GAZ 6X1.15L'));
        self::assertSame(['quantity' => 2000.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('Yaourt nature 16x125g'));
        self::assertSame(['quantity' => 10.0, 'unit' => CourseProduct::UNIT_PIECE], CourseContentParser::parse('KNACKS U X10'));
        // La contenance puis le nombre: le total est leur produit, pour les volumes comme pour les poids.
        self::assertSame(['quantity' => 1980.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('COCA 33CL X6'));
        self::assertSame(['quantity' => 1980.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('COCA 6*33CL'));
        self::assertSame(['quantity' => 500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('YAOURT NATURE 125G X4'));
        self::assertSame(['quantity' => 9.0, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('EAU 1,5 L x 6'));
        // Le nombre puis le poids: le poids ecrit est deja celui du lot.
        self::assertSame(['quantity' => 900.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('PRINCE CHOCOLAT LU X3 900G'));
        self::assertSame(['quantity' => 350.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('KNACKS U X10 350G'));
        self::assertSame(['quantity' => 420.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('MAIS DOUX U BOITE 3 X 1/4 420G'));
        self::assertSame(['quantity' => 500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('FARINE 500G XTRA FINE'));
        self::assertNull(CourseContentParser::parse('LAITUE ICEBERG'));
        // En grammes et en millilitres, un point suivi de trois chiffres separe les milliers.
        self::assertSame(['quantity' => 1000.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('FARINE T55 1.000 G'));
        self::assertSame(['quantity' => 1500.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('EAU 1.500ML'));
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('POMMES 1.500 KG'));
        self::assertSame(['quantity' => 1.25, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('COLA 1.25L'));
        self::assertSame(['quantity' => 0.5, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('SAFRAN 0.500 G'));

        // Une remise plus grande que la ligne ne donne jamais un prix paye negatif.
        self::assertSame(0.0, \App\Service\Course\CoursePriceObservationWriter::ticketPrice(1, '1.00', '1.00', '1.50')['paid'] ?? null);
        self::assertSame(0.0, \App\Service\Course\CoursePriceObservationWriter::ticketPrice(1, '1.00', '1.00', '1.50')['paidUnitPrice'] ?? null);
        self::assertSame(['quantity' => 2.0, 'unitPrice' => 1.5, 'paidUnitPrice' => 1.25, 'discounted' => true, 'total' => 3.0, 'paid' => 2.5], \App\Service\Course\CoursePriceObservationWriter::ticketPrice(2, '1.50', '3.00', '0.50'));

        // 1,49 le paquet de 350 g: 4,2571 le kilo.
        self::assertSame(['price' => 4.2571, 'unit' => CourseProduct::UNIT_KG], CourseUnits::reference(1.49, CourseProduct::UNIT_PIECE, ['quantity' => 350.0, 'unit' => CourseProduct::UNIT_G]));
        self::assertSame(['price' => 12.95, 'unit' => CourseProduct::UNIT_KG], CourseUnits::reference(12.95, CourseProduct::UNIT_KG, null));
        self::assertSame(['price' => 4.5714, 'unit' => CourseProduct::UNIT_L], CourseUnits::reference(3.2, CourseProduct::UNIT_PIECE, ['quantity' => 700.0, 'unit' => CourseProduct::UNIT_ML]));
        // Sans contenance, ou pour un lot de pieces, un prix a la piece ne se ramene pas au kilo.
        self::assertNull(CourseUnits::reference(1.49, CourseProduct::UNIT_PIECE, null));
        self::assertNull(CourseUnits::reference(1.49, CourseProduct::UNIT_PIECE, ['quantity' => 10.0, 'unit' => CourseProduct::UNIT_PIECE]));
        self::assertSame(['250 g', 'lot de 10', ''], [CourseUnits::content(250, CourseProduct::UNIT_G), CourseUnits::content(10, CourseProduct::UNIT_PIECE), CourseUnits::content(null, null)]);
    }

    /**
     * @param list<CourseAiUsage> $usages appels enregistres, remplis au fil des lectures
     */
    private function reader(CourseAiClientInterface $client, array &$usages, bool $budgetOpen): CourseAiReader
    {
        $settingsRepository = $this->createMock(CourseSettingsRepository::class);
        $settingsRepository->method('forUser')->willReturn(new CourseSettings());
        $usageRepository = $this->createMock(CourseAiUsageRepository::class);
        $usageRepository->method('monthSummary')->willReturn(['calls' => 0, 'auto' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0]);
        // Le budget est simule: la reservation rend la ligne de suivi que la lecture remplit.
        $budget = $this->createMock(CourseAiBudget::class);
        $budget->method('isOpen')->willReturn($budgetOpen);
        $budget->method('reserve')->willReturnCallback(static function (User $user, string $model, string $purpose, string $trigger) use (&$usages): CourseAiUsage {
            $usage = (new CourseAiUsage())->setUser($user)->setModel($model)->setPurpose($purpose)->setTrigger($trigger)->setStatus(CourseAiUsage::STATUS_RESERVED);
            $usages[] = $usage;

            return $usage;
        });
        $redactor = new CourseReceiptRedactor();
        $image = new ImageTextExtractor('tesseract', 'fra');

        return new CourseAiReader($client, $redactor, new CourseReceiptImageMasker($image, new PdfTextExtractor($image, ''), $redactor), $settingsRepository, $usageRepository, $budget);
    }
}
