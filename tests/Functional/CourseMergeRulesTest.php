<?php

namespace App\Tests\Functional;

use App\Entity\CourseAiChange;
use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Repository\CourseOfferRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CoursePriceAlerts;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseStoreManager;
use App\Service\Course\CourseSuggestionView;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Reunion de deux articles (contenus, offres, prix vus en rayon, reponses deja donnees), offres identiques, nom des
 * articles a l'ecran, contenus d'une autre famille que la comparaison, et lignes de liste d'un type qui perd son
 * dernier article.
 */
final class CourseMergeRulesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private ReceiptReviewFixture $f;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = $this->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('reunions')->setPassword('test-password')->setEmail('reunions@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->f = new ReceiptReviewFixture($this->manager, $this->get(BankEncryptionService::class), $this->get(CourseCategorySeeder::class), $this->user);
        $this->client->loginUser($this->user);
    }

    public function testPurchasesTakenOverKeepTheirContentAndTheirPricePerKilo(): void
    {
        $type = $this->f->type('Chips', 'kg');
        $small = $this->article('small', 'CHIPS NATURE', $type, 150, 'g');
        $big = $this->article('big', 'CHIPS NATURE MAXI', $type, 300, 'g');
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['CHIPS NATURE', 'small', 1.50], ['CHIPS NATURE 135G', 'small', 1.35]]);
        $this->f->receipt('auchan', new \DateTime('-5 days'), [['CHIPS NATURE MAXI', 'big', 2.40]]);
        $offer = $this->offer($small, 1.20);
        $this->get(CourseShelfPrices::class)->recordMany($this->user, [['product' => $small, 'store' => $this->f->stores['kehl'], 'price' => 1.65, 'unit' => 'piece', 'on' => new \DateTimeImmutable('-1 day')]]);
        $this->manager->flush();
        $perKilo = function (CourseProduct ...$products): array {
            $prices = array_map(static fn (array $point): float => round((float) $point['referencePrice'], 2), $this->get(CoursePriceBook::class)->points($this->user, $products));
            sort($prices);

            return $prices;
        };
        self::assertSame([8.0, 10.0, 10.0], $perKilo($small, $big));

        $this->get(CourseProductManager::class)->merge($this->user, $small, $big);
        $this->fresh();

        self::assertSame([8.0, 10.0, 10.0], $perKilo($this->product($big)), 'Les prix au kilo des achats repris ne changent pas.');
        self::assertSame([300.0, 'g'], [$this->product($big)->getPackageQuantity(), $this->product($big)->getContentUnit()]);
        $contents = [];
        foreach ($this->manager->getRepository(CourseReceiptLine::class)->findBy(['product' => $big->getId()]) as $line) {
            $contents[(string) $this->get(BankEncryptionService::class)->decrypt($line->getEncryptedRawLabel())] = $line->getKeptQuantity() !== null ? (float) $line->getKeptQuantity() . ' ' . $line->getKeptUnit() : null;
            self::assertNull($line->getContentQuantity(), 'Le contenu saisi sur la ligne reste vide.');
        }
        ksort($contents);
        self::assertSame(['CHIPS NATURE' => '150 g', 'CHIPS NATURE 135G' => null, 'CHIPS NATURE MAXI' => null], $contents, 'Le contenu lu dans un libelle vaut deja pour sa ligne.');
        self::assertSame(['quantity' => 150.0, 'unit' => 'g'], $this->manager->find(CourseOffer::class, $offer->getId())->getContent());
        $shelf = $this->manager->getRepository(CoursePriceObservation::class)->findOneBy(['product' => $big->getId(), 'source' => CoursePriceObservation::SOURCE_SHELF]);
        self::assertSame(['quantity' => 150.0, 'unit' => 'g'], $shelf->getContent());
        self::assertSame([], $this->get(CoursePriceObservationWriter::class)->drift((int) $this->user->getId()), 'Le releve des prix concorde avec les tickets et les offres.');
    }

    public function testPurchasesTakenOverKeepTheirNumberOfUnitsAndTheirPricePerUnit(): void
    {
        $type = $this->f->type('Œufs', 'unit', 'œuf');
        $six = $this->article('six', 'OEUFS PLEIN AIR', $type, 60, 'g', 6);
        $twelve = $this->article('twelve', 'OEUFS PLEIN AIR BOITE', $type, 60, 'g', 12);
        $bought = $this->f->receipt('auchan', new \DateTime('-9 days'), [['OEUFS PLEIN AIR', 'six', 1.80], ['OEUFS PLEIN AIR X10', 'six', 2.50]]);
        $this->f->receipt('auchan', new \DateTime('-5 days'), [['OEUFS PLEIN AIR BOITE', 'twelve', 3.00]]);
        $offer = $this->offer($six, 1.50);
        $yesterday = new \DateTimeImmutable('-1 day');
        $this->get(CourseShelfPrices::class)->recordMany($this->user, [['product' => $six, 'store' => $this->f->stores['kehl'], 'price' => 1.92, 'unit' => 'piece', 'on' => $yesterday]]);
        $this->manager->flush();
        $perUnit = function (CourseProduct ...$products): array {
            $prices = array_map(static fn (array $point): float => round($point['unitPrice'] / (float) $point['count'], 4), $this->get(CoursePriceBook::class)->points($this->user, $products));
            sort($prices);

            return $prices;
        };
        self::assertSame([0.25, 0.25, 0.3], $before = $perUnit($six, $twelve));

        $confirm = $this->client->request('GET', '/courses/products/' . $six->getPublicId() . '/edit?fusion=' . $twelve->getPublicId())->filter('[data-suggestion-confirm]')->text();
        self::assertStringContainsString('Les achats repris gardent « 360 g » : leur prix au kilo ne change pas. Ils gardent aussi leur nombre d\'unités (6) : leur prix à l\'unité ne change pas.', $confirm);

        $this->get(CourseProductManager::class)->merge($this->user, $six, $twelve);
        $this->fresh();
        $kept = $this->product($twelve);
        self::assertSame(12.0, $kept->getUnitCount());
        self::assertSame($before, $perUnit($kept), 'Les prix a l\'unite des achats repris ne changent pas.');
        $counts = function () use ($kept): array {
            $counts = [];
            foreach ($this->manager->getRepository(CourseReceiptLine::class)->findBy(['product' => $kept->getId()]) as $line) {
                $counts[(string) $this->get(BankEncryptionService::class)->decrypt($line->getEncryptedRawLabel())] = $line->getUnitCount();
            }
            ksort($counts);

            return $counts;
        };
        self::assertSame($expected = ['OEUFS PLEIN AIR' => 6.0, 'OEUFS PLEIN AIR BOITE' => null, 'OEUFS PLEIN AIR X10' => null], $counts(), 'Le nombre lu dans un libelle vaut deja pour sa ligne.');
        self::assertSame(6.0, $this->manager->find(CourseOffer::class, $offer->getId())->getUnitCount());
        self::assertSame(6.0, $this->manager->getRepository(CoursePriceObservation::class)->findOneBy(['product' => $kept->getId(), 'source' => CoursePriceObservation::SOURCE_SHELF])->getUnitCount());
        $drift = fn (): array => $this->get(CoursePriceObservationWriter::class)->drift((int) $this->user->getId());
        self::assertSame([], $drift());

        // La page du ticket dit ce nombre, et calcule le prix de la ligne avec lui.
        $url = '/courses/receipts/' . $bought->getPublicId();
        $page = $this->client->request('GET', $url)->filter('main')->text();
        self::assertStringContainsString('Nombre d\'unités de cet achat : 6', $page);
        self::assertStringContainsString('0,30 € / œuf', $page);

        // Le ticket corrige sans toucher a cette ligne: ses lignes sont refaites, le nombre reste.
        $lines = array_map(static fn (string $label, string $price, string $content): array => ['rawLabel' => $label, 'kind' => 'product', 'product' => $kept->getPublicId(), 'category' => $kept->getCategory()->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => $price, 'lineTotal' => $price, 'contentQuantity' => $content, 'contentUnit' => 'g'], ['OEUFS PLEIN AIR', 'OEUFS PLEIN AIR X10'], ['1.80', '2.50'], ['360', '360']);
        $token = $this->client->request('GET', $url . '/edit')->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', $url . '/edit', ['_token' => $token, 'purchaseDate' => (new \DateTime('-9 days'))->format('Y-m-d'), 'store' => $this->f->stores['auchan']->getPublicId(), 'newStoreName' => '', 'lines' => $lines, 'totalToPay' => '4.30', 'payments' => [['kind' => 'card', 'amount' => '4.30', 'account' => $this->f->account->getPublicId(), 'operation' => 'new']]]);
        self::assertResponseRedirects($url);
        $this->manager->clear();
        self::assertSame($expected, $counts());
        self::assertSame([], $drift());

        // Contenu retire de la ligne: le nombre d'unites garde part avec lui.
        $line = null;
        foreach ($this->manager->getRepository(CourseReceiptLine::class)->findBy(['product' => $kept->getId()]) as $one) {
            $line = $one->getUnitCount() !== null ? $one : $line;
        }
        $this->get(CourseReceiptReviewService::class)->setLineContent($line->getUser(), $line, null, null);
        self::assertNull($line->getUnitCount());
        $line->setUnitCount(6)->setProduct(null);
        self::assertNull($line->getUnitCount(), 'Un autre article: ce nombre ne decrit plus son paquet.');
    }

    public function testEveryTicketLabelFindsItsType(): void
    {
        $type = $this->f->type('Pâtes', 'kg');
        $long = 'PATES ' . str_repeat('TRES ', 12) . 'LONGUES ZZQX';
        for ($i = 0; $i < 21; ++$i) {
            $this->article('pasta' . $i, 'PATES CARTE ' . $i, $type, 500, 'g', null, 'Marque' . $i);
            $this->f->receipt('auchan', new \DateTime('-' . (5 + $i) . ' days'), [['TICKET PATES ' . $i, 'pasta' . $i, 1.0]]);
        }
        for ($i = 0; $i < 8; ++$i) {
            $this->f->receipt('kehl', new \DateTime('-' . (5 + $i) . ' days'), [[$i === 7 ? $long : 'AUTRE LIBELLE ' . $i, 'pasta20', 1.0]]);
        }
        $this->manager->flush();
        $this->get(CourseCatalog::class)->reset();
        $item = array_column($this->get(CourseCatalog::class)->clientData($this->user)['items'], null, 'name')['Pâtes'];
        $written = [...array_map(static fn (int $i): string => 'TICKET PATES ' . $i, range(0, 20)), ...array_map(static fn (int $i): string => 'AUTRE LIBELLE ' . $i, range(0, 6)), $long];
        self::assertSame([], array_values(array_diff($written, $item['aliases'])));
        $articles = array_column($this->get(\App\Service\Course\CourseArticlePicker::class)->data($this->user)['articles'], null, 'ticket');
        self::assertCount(9, $articles['PATES CARTE 20']['labels']);
        self::assertContains($long, array_column($articles['PATES CARTE 20']['labels'], 'l'));
    }

    public function testUndoingAFillLeavesTheContentTypedOnTheMergedCard(): void
    {
        $type = $this->f->type('Farine de blé', 'kg');
        $typed = $this->article('typed', 'FARINE T45', $type, 500, 'g')->setContentSource('user');
        $filled = $this->article('filled', 'FARINE BLE T45', $type, 500, 'g');
        $filled->setPackageQuantity(null)->setContentUnit(null);
        $this->manager->flush();
        $journal = $this->get(CourseAiJournal::class);
        $journal->begin('test');
        $before = $journal->snapshot($filled);
        $filled->setPackageQuantity(500)->setContentUnit('g')->setContentSource('claude');
        $journal->filled($this->user, $filled, $before);
        $this->manager->flush();

        $this->get(CourseProductManager::class)->merge($this->user, $typed, $filled);
        $this->fresh();
        $kept = $this->product($filled);
        self::assertSame('user', $kept->getContentSource());
        $journal = $this->get(CourseAiJournal::class);
        $journal->undo($this->user, $this->manager->getRepository(CourseAiChange::class)->findOneBy(['product' => $kept]));
        self::assertSame([500.0, 'g'], [$kept->getPackageQuantity(), $kept->getContentUnit()]);
    }

    public function testAKeptContentFollowsASecondMergeAndNeverAnotherArticle(): void
    {
        $type = $this->f->type('Sodas', 'l');
        $pack = $this->article('pack', 'SODA LOT', $type, 9, 'l');
        $bottle = $this->article('bottle', 'SODA', $type, 1.5, 'l');
        $twin = $this->article('twin', 'SODA BIS', $type, 1, 'l');
        $can = $this->article('can', 'SODA CANETTE', $type, 0.5, 'l');
        $receipt = $this->f->receipt('auchan', new \DateTime('-9 days'), [['SODA LOT', 'pack', 3.0]]);
        $this->manager->flush();
        $merger = $this->get(CourseProductManager::class);
        $line = fn (): CourseReceiptLine => $this->manager->getRepository(CourseReceiptLine::class)->findOneBy(['receipt' => $receipt->getId()]);
        $kept = fn (): array => [$line()->getKeptQuantity() !== null ? (float) $line()->getKeptQuantity() : null, $line()->getKeptUnit(), $line()->getContentQuantity()];
        $perLitre = fn (CourseProduct $product): float => round((float) $this->get(CoursePriceBook::class)->points($this->user, [$this->product($product)])[0]['referencePrice'], 2);

        $merger->merge($this->user, $pack, $bottle);
        $this->fresh();
        self::assertSame([9.0, 'l', null], $kept());
        $page = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId())->filter('main');
        self::assertStringContainsString('Contenu gardé de la fiche réunie : 9 l', $page->text());

        $merger->merge($this->user, $this->product($bottle), $this->product($twin));
        $this->fresh();
        self::assertSame([9.0, 'l', null], $kept(), 'Une seconde reunion garde le premier contenu.');
        self::assertSame(0.33, $perLitre($twin));

        // La ligne passe a un autre article: son paquet n'est plus celui des fiches reunies.
        $this->get(CourseReceiptReviewService::class)->reassignLineProduct($this->user, $line(), $this->product($can));
        $this->fresh();
        self::assertSame([null, null, null], $kept());
        self::assertSame(6.0, $perLitre($can));
        self::assertSame([], $this->get(CoursePriceObservationWriter::class)->drift((int) $this->user->getId()));
    }

    public function testACountTypedOnALineKeepsThePricePerKiloAfterAMerge(): void
    {
        $type = $this->f->type('Jambon', 'kg');
        $small = $this->article('small', 'JAMBON', $type, 100, 'g');
        $big = $this->article('big', 'JAMBON MAXI', $type, 200, 'g');
        $receipt = $this->f->receipt('auchan', new \DateTime('-9 days'), [['JAMBON', 'small', 2.2]]);
        $receipt->getLines()->first()->setContent(3, 'piece');
        $this->manager->flush();
        $this->get(CoursePriceObservationWriter::class)->rebuild((int) $this->user->getId());
        $perKilo = fn (CourseProduct $product): ?float => $this->get(CoursePriceBook::class)->points($this->user, [$this->product($product)])[0]['referencePrice'];
        self::assertSame(22.0, $perKilo($small));

        $this->get(CourseProductManager::class)->merge($this->user, $small, $big);
        $this->fresh();
        self::assertSame(22.0, $perKilo($big));
        $line = $this->manager->getRepository(CourseReceiptLine::class)->findOneBy(['product' => $big->getId()]);
        self::assertSame([3.0, 'piece', 100.0, 'g'], [(float) $line->getContentQuantity(), $line->getContentUnit(), (float) $line->getKeptQuantity(), $line->getKeptUnit()]);
    }

    /** @return array<string, array{?float, ?float, string}> */
    public static function unknownCounts(): array
    {
        return [
            'fiche reprise sans nombre' => [null, 4.0, 'Les achats repris, au nombre d\'unités inconnu, gardent « 1 unité »'],
            'fiche gardee sans nombre' => [4.0, null, 'Les achats déjà faits de la fiche gardée, au nombre d\'unités inconnu, gardent « 1 unité »'],
        ];
    }

    /** @dataProvider unknownCounts */
    public function testAnUnknownNumberOfUnitsStaysOneUnitInBothDirections(?float $sourceCount, ?float $targetCount, string $said): void
    {
        $type = $this->f->type('Savons', 'unit');
        $source = $this->article('source', 'SAVON A', $type, 100, 'g', $sourceCount);
        $target = $this->article('target', 'SAVON B', $type, 100, 'g', $targetCount);
        foreach ([$source, $target] as $article) {
            $article->setPackageQuantity(null)->setContentUnit(null);
        }
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['SAVON A', 'source', 2.0], ['SAVON B', 'target', 3.0]]);
        $this->manager->flush();
        $values = function (CourseProduct ...$products): array {
            $prices = array_map(static fn (array $point): float => round($point['unitPrice'] / (float) ($point['count'] ?? 1), 4), $this->get(CoursePriceBook::class)->points($this->user, $products));
            sort($prices);

            return $prices;
        };
        $before = $values($this->product($source), $this->product($target));
        $page = $this->client->request('GET', '/courses/products/' . $source->getPublicId() . '/edit?fusion=' . $target->getPublicId())->text();
        self::assertStringContainsString($said, $page);

        $this->get(CourseProductManager::class)->merge($this->user, $this->product($source), $this->product($target));
        $this->fresh();
        self::assertSame(4.0, $this->product($target)->getUnitCount());
        self::assertSame($before, $values($this->product($target)), $said);
    }

    /** @return array<string, array{?float}> */
    public static function targetCounts(): array
    {
        return ['fiche gardee au nombre connu' => [12.0], 'fiche gardee sans nombre' => [null]];
    }

    /** @dataProvider targetCounts */
    public function testAnUnknownNumberOfNamedUnitsStaysOneUnitWhenTheContentsDiffer(?float $targetCount): void
    {
        $type = $this->f->type('Compotes', 'unit', 'gourde');
        $source = $this->article('source', 'COMPOTE SEULE', $type, 90, 'g');
        $target = $this->article('target', 'COMPOTE PACK', $type, 90, 'g', 12)->setUnitCount($targetCount);
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['COMPOTE SEULE', 'source', 0.6]]);
        $this->manager->flush();
        self::assertStringContainsString('Les achats repris, au nombre d\'unités inconnu, gardent « 1 unité » : leur prix à l\'unité est calculé avec ce nombre.', $this->get(CourseSuggestionView::class)->contents($source, $target)['kept']);

        $this->get(CourseProductManager::class)->merge($this->user, $source, $target);
        $this->fresh();
        // Le nombre donne ensuite a la fiche gardee ne change pas les achats repris.
        $this->product($target)->setUnitCount(12);
        $this->fresh();
        $point = $this->get(CoursePriceBook::class)->points($this->user, [$this->product($target)])[0];
        self::assertSame([1.0, 90.0], [$point['count'], $point['content']['quantity']]);
    }

    /** @return array<string, array{string, float, ?float}> */
    public static function weighedTypes(): array
    {
        return ['meme contenu, nombre connu' => ['kg', 100.0, 4.0], 'contenus differents, nombre connu' => ['kg', 400.0, 4.0], 'contenus differents, nombre inconnu' => ['kg', 400.0, null], 'au litre' => ['l', 100.0, 6.0]];
    }

    /** @dataProvider weighedTypes */
    public function testAnUnknownNumberOfUnitsStaysOneUnitInATypeComparedByWeightOrVolume(string $unit, float $content, ?float $targetCount): void
    {
        $measure = $unit === 'kg' ? 'g' : 'ml';
        $type = $this->f->type('Desserts', $unit);
        $source = $this->article('source', 'DESSERT SEUL', $type, 100, $measure);
        $target = $this->article('target', 'DESSERT PACK', $type, 100, $measure)->setPackageQuantity($content)->setUnitCount($targetCount);
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['DESSERT SEUL', 'source', 0.6]]);
        $this->manager->flush();
        self::assertStringContainsString('Les achats repris, au nombre d\'unités inconnu, gardent « 1 unité » : leur prix au kilo ou au litre ne dépend pas de ce nombre.', $this->get(CourseSuggestionView::class)->contents($source, $target)['kept'] ?? '');

        $this->get(CourseProductManager::class)->merge($this->user, $source, $target);
        $this->fresh();
        $this->product($target)->setUnitCount(12);
        $this->fresh();
        $point = $this->get(CoursePriceBook::class)->points($this->user, [$this->product($target)])[0];
        self::assertSame([1.0, 6.0], [$point['count'], round($point['referencePrice'], 4)]);
    }

    public function testLinesStillToReviewKeepTheContentOfTheirFormerCard(): void
    {
        $type = $this->f->type('Compotes', 'unit', 'gourde');
        $source = $this->article('source', 'COMPOTE 4', $type, 90, 'g', 4);
        $target = $this->article('target', 'COMPOTE 12', $type, 90, 'g', 12);
        $receipt = $this->f->receipt('auchan', new \DateTime('-2 days'), [['COMPOTE 4', 'source', 1.6]])->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['COMPOTE 12', 'target', 4.8]]);
        $this->manager->flush();

        $this->get(CourseProductManager::class)->merge($this->user, $source, $target);
        $this->fresh();
        $line = $this->manager->getRepository(CourseReceiptLine::class)->findOneBy(['receipt' => $receipt->getId()]);
        self::assertSame([360.0, 'g', 4.0], [$line->getKeptQuantity(), $line->getKeptUnit(), $line->getUnitCount()]);

        $page = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review');
        self::assertSame('Contenu gardé de la fiche réunie : 360 g. Nombre d\'unités de cet achat : 4. Un contenu saisi ci-dessus passe devant ; choisir un autre article l\'efface.', trim($page->filter('[data-kept-content]')->text()));

        // L'alerte de prix compte les 4 gourdes gardees; un nombre saisi passe devant.
        $ask = function (array $more) use ($receipt, $target): array {
            $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/price-check?' . http_build_query($more + ['product' => $target->getPublicId(), 'unitPrice' => '1.60', 'unit' => 'piece', 'label' => 'COMPOTE 4']));

            return json_decode((string) $this->client->getResponse()->getContent(), true);
        };
        self::assertEquals([false, 1.0, 'gourde'], [$ask([])['alert'], $ask([])['ratio'], $ask([])['unit']]);
        self::assertEquals([true, 4.0], [$ask(['contentQuantity' => '1', 'contentUnit' => 'piece'])['alert'], $ask(['contentQuantity' => '1', 'contentUnit' => 'piece'])['ratio']]);
    }

    public function testUndoingTheContentOfTheKeptCardLeavesThePurchasesTheirs(): void
    {
        $type = $this->f->type('Chips', 'kg');
        $source = $this->article('source', 'CHIPS A', $type, 75, 'g', 2);
        $target = $this->article('target', 'CHIPS B', $type, 75, 'g')->setPackageQuantity(null)->setContentUnit(null);
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['CHIPS A', 'source', 1.5]]);
        $this->manager->flush();
        $journal = $this->get(CourseAiJournal::class);
        $journal->begin('test');
        $before = $journal->snapshot($target);
        $target->setPackageQuantity(150)->setContentUnit('g')->setUnitCount(2)->setContentSource('claude');
        $journal->filled($this->user, $target, $before);
        $this->manager->flush();

        $this->get(CourseProductManager::class)->merge($this->user, $source, $target);
        $this->fresh();
        $this->get(CourseAiJournal::class)->undo($this->user, $this->manager->getRepository(CourseAiChange::class)->findOneBy(['product' => $target->getId()]));
        $this->fresh();
        $kept = $this->product($target);
        self::assertSame([null, null], [$kept->getPackageQuantity(), $kept->getUnitCount()]);
        $point = $this->get(CoursePriceBook::class)->points($this->user, [$kept])[0];
        self::assertSame([150.0, 2.0, 10.0], [$point['content']['quantity'] ?? null, $point['count'], round((float) $point['referencePrice'], 2)]);
    }

    public function testShelfPricesOfTheSameDayStayWhenOnlyTheirNumberOfUnitsDiffers(): void
    {
        $type = $this->f->type('Savon', 'unit', 'savon');
        [$pair, $single] = [$this->article('pair', 'SAVON DUO', $type, 100, 'g', 2), $this->article('single', 'SAVON', $type, 200, 'g')];
        $single->setUnitCount(1);
        $this->manager->flush();
        $seen = fn (CourseProduct $product, float $price): array => ['product' => $product, 'store' => $this->f->stores['kehl'], 'price' => $price, 'unit' => 'piece', 'on' => new \DateTimeImmutable('-1 day')];
        $this->get(CourseShelfPrices::class)->recordMany($this->user, [$seen($pair, 1.80), $seen($single, 1.20)]);

        $this->get(CourseProductManager::class)->merge($this->user, $pair, $single);
        $this->fresh();

        $counts = array_map(static fn (CoursePriceObservation $price): ?float => $price->getUnitCount(), $this->manager->getRepository(CoursePriceObservation::class)->findBy(['product' => $single->getId(), 'source' => CoursePriceObservation::SOURCE_SHELF], ['id' => 'ASC']));
        self::assertSame([2.0, null], $counts);
    }

    public function testMergingEqualContentsWritesNothingOnThePurchasesAndKeepsWhoChoseTheContent(): void
    {
        $type = $this->f->type('Farine de blé', 'kg');
        $grams = $this->article('grams', 'FARINE T45', $type, 500, 'g', 2)->setPackageQuantity(500)->setContentSource('user');
        $kilos = $this->article('kilos', 'FARINE BLE T45', $type, 0.5, 'kg')->setContentSource('claude');
        $this->f->receipt('auchan', new \DateTime('-9 days'), [['FARINE T45', 'grams', 0.80]]);
        $this->manager->flush();

        $this->get(CourseProductManager::class)->merge($this->user, $grams, $kilos);
        $this->fresh();

        $kept = $this->product($kilos);
        self::assertSame([0.5, 'kg', 2.0, 'user'], [$kept->getPackageQuantity(), $kept->getContentUnit(), $kept->getUnitCount(), $kept->getContentSource()], '500 g et 0,5 kg sont le meme contenu : le nombre d\'unites et son origine suivent.');
        $line = $this->manager->getRepository(CourseReceiptLine::class)->findOneBy(['product' => $kept]);
        self::assertSame([null, null], [$line->getContentQuantity(), $line->getKeptQuantity()]);
    }

    public function testTheDirectMergeAsksToConfirmTwoDifferentContents(): void
    {
        $type = $this->f->type('Chips', 'kg');
        $small = $this->article('small', 'CHIPS NATURE', $type, 150, 'g');
        $big = $this->article('big', 'CHIPS NATURE MAXI', $type, 300, 'g');
        $other = $this->article('other', 'CHIPS NATURE BIS', $type, 300, 'g');
        $this->manager->flush();
        $edit = '/courses/products/' . $small->getPublicId() . '/edit';
        $crawler = $this->client->request('GET', $edit);
        self::assertCount(0, $crawler->filter('[data-suggestion-confirm]'));
        $form = $crawler->filter('#merge-form')->form(['target' => $big->getPublicId()]);

        $this->client->submit($form);
        $target = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringContainsString('fusion=' . $big->getPublicId(), $target);
        $crawler = $this->client->followRedirect();
        self::assertFalse($this->product($small)->isArchived(), 'Sans confirmation, rien n\'est reuni.');
        self::assertStringContainsString('(« 150 g » et « 300 g ») : cochez la case', implode(' ', json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true)['error'] ?? []));
        self::assertSame($big->getPublicId(), $crawler->filter('#merge-target option[selected]')->attr('value'));
        $confirm = $crawler->filter('[data-suggestion-confirm]');
        self::assertStringContainsString('« 150 g » (fiche reprise) et « 300 g » (fiche gardée). La fiche gardée conserve « 300 g ». Les achats repris gardent « 150 g » : leur prix au kilo ne change pas.', $confirm->text());

        // La confirmation vaut pour l'article montre, pas pour un autre choisi ensuite.
        $token = $crawler->filter('#merge-form input[name="_token"]')->attr('value');
        $url = '/courses/products/' . $small->getPublicId() . '/merge';
        $this->client->request('POST', $url, ['_token' => $token, 'target' => $other->getPublicId(), 'confirm_contents' => $big->getPublicId()]);
        self::assertFalse($this->product($small)->isArchived());
        $this->client->request('POST', $url, ['_token' => $token, 'target' => $big->getPublicId(), 'confirm_contents' => $confirm->filter('input')->attr('value')]);
        self::assertTrue($this->product($small)->isArchived());

        // Contenus egaux: aucune question.
        $this->client->request('POST', '/courses/products/' . $other->getPublicId() . '/merge', ['_token' => $this->client->request('GET', '/courses/products/' . $other->getPublicId() . '/edit')->filter('#merge-form input[name="_token"]')->attr('value'), 'target' => $big->getPublicId()]);
        self::assertTrue($this->product($other)->isArchived());
    }

    public function testTwoArticlesAnsweredAsDistinctNeverEndInTheSameCard(): void
    {
        $type = $this->f->type('Chocolat en tablette', 'kg');
        $articles = [];
        foreach (['kept' => 3, 'one' => 2, 'two' => 1] as $key => $bought) {
            $articles[$key] = $this->article($key, 'CHOCOLAT ' . strtoupper($key), $type, 100, 'g', null, 'Milka', 'au lait')->markResearched('claude', 'high', null);
            for ($i = 0; $i < $bought; ++$i) {
                $this->f->receipt('auchan', new \DateTime('-' . (10 + $i) . ' days'), [['CHOCOLAT ' . strtoupper($key) . ' ' . $i, $key, 1.0]]);
            }
        }
        $answer = (new CourseProductMergeSuggestion())->setUser($this->user)->setProduct($articles['one'])->setTarget($articles['two'])->setEncryptedReason((string) $this->get(BankEncryptionService::class)->encrypt('test'));
        $answer->close(CourseProductMergeSuggestion::STATUS_FORMAT);
        $this->manager->persist($answer);
        $this->manager->flush();

        $this->get(CourseProductOrganizer::class)->organize($this->user);
        $this->fresh();

        self::assertTrue($this->product($articles['one'])->isArchived());
        self::assertFalse($this->product($articles['two'])->isArchived(), 'Reuni a la meme fiche, il rejoindrait celui dont il est distinct.');
    }

    public function testOffersDifferByTheirNoteAndTheirContentIsComparedConverted(): void
    {
        $product = $this->article('flour', 'FARINE T45', $this->f->type('Farine de blé', 'kg'), 500, 'g');
        $this->manager->flush();
        $shelf = $this->get(CourseShelfPrices::class);
        self::assertTrue($shelf->addOffer($this->draft($product, 1.0)));
        self::assertFalse($shelf->addOffer($this->draft($product, 1.0)->setContent(0.5, 'kg', null)), 'Le contenu de l\'article, en kilos.');
        self::assertFalse($shelf->addOffer($this->draft($product, 1.0)->setContent(500, 'g', null)));
        self::assertTrue($shelf->addOffer($this->draft($product, 1.0)->setNote('avec la carte')), 'Une autre note: une seconde offre.');
        self::assertFalse($shelf->addOffer($this->draft($product, 1.0)->setNote('avec la carte')));
        self::assertTrue($shelf->addOffer($this->draft($product, 1.0)->setContent(1, 'kg', null)));
        self::assertStringContainsString('même note', CourseShelfPrices::ALREADY);
    }

    public function testMergedArticlesAndMergedShopsLeaveNoRepeatedOfferNorShelfPrice(): void
    {
        $type = $this->f->type('Farine de blé', 'kg');
        [$one, $two] = [$this->article('one', 'FARINE T45', $type, 500, 'g'), $this->article('two', 'FARINE BLE T45', $type, 500, 'g')];
        $twin = (new CourseStore())->setUser($this->user)->setEncryptedName((string) $this->get(BankEncryptionService::class)->encrypt('Kaufland Kehl Bis'))->setChain('Kaufland')->setCountry('DE');
        $this->manager->persist($twin);
        foreach ([$one, $two] as $product) {
            $this->offer($product, 1.0);
        }
        $this->manager->persist($this->draft($two, 1.0)->setStore($twin));
        $this->manager->flush();
        $yesterday = new \DateTimeImmutable('-1 day');
        $seen = fn (CourseProduct $product, CourseStore $store, float $price, string $at): array => ['product' => $product, 'store' => $store, 'price' => $price, 'unit' => 'piece', 'on' => $yesterday, 'at' => $yesterday->modify($at)];
        $kehl = $this->f->stores['kehl'];
        $this->get(CourseShelfPrices::class)->recordMany($this->user, [$seen($one, $kehl, 1.10, '10:00'), $seen($two, $kehl, 1.30, '09:00'), $seen($two, $twin, 1.40, '11:00')]);
        $prices = fn (): array => array_map(static fn (CoursePriceObservation $price): float => $price->getUnitPrice(), $this->manager->getRepository(CoursePriceObservation::class)->findBy(['product' => $two->getId(), 'source' => CoursePriceObservation::SOURCE_SHELF], ['id' => 'ASC']));

        $this->get(CourseProductManager::class)->merge($this->user, $one, $two);
        $this->fresh();
        self::assertSame(2, $this->get(CourseOfferRepository::class)->count(['product' => $two->getId(), 'archivedAt' => null]), 'Une offre par magasin.');
        self::assertSame([1.10, 1.40], $prices(), 'Le dernier prix enregistre du jour reste.');

        $this->get(CourseStoreManager::class)->merge($this->user, $this->manager->find(CourseStore::class, $twin->getId()), $this->manager->find(CourseStore::class, $kehl->getId()));
        $this->manager->flush();
        $this->fresh();
        self::assertSame(1, $this->get(CourseOfferRepository::class)->count(['product' => $two->getId(), 'archivedAt' => null]));
        self::assertSame([1.40], $prices());
        self::assertSame([], $this->get(CoursePriceObservationWriter::class)->drift((int) $this->user->getId()));
    }

    public function testClassifyingTwoArticlesOfOneTypeMovesTheReceiptsOfBoth(): void
    {
        $type = $this->f->type('Lingettes', 'unit', 'lingette');
        $others = $this->f->category('Autres');
        foreach (['wipesA' => 'LINGETTES A', 'wipesB' => 'LINGETTES B'] as $key => $label) {
            $this->f->articles[$key] = $this->f->article($label, $others, $type);
        }
        $this->f->receipt('auchan', new \DateTime('-3 days'), [['LINGETTES A', 'wipesA', 2.0], ['LINGETTES B', 'wipesB', 3.0]]);
        $this->manager->flush();
        $home = $this->f->category('Entretien & Maison');

        $crawler = $this->client->request('GET', '/courses/products/classify');
        $form = $crawler->selectButton('Enregistrer les familles choisies')->form();
        $form['category[' . $this->f->articles['wipesA']->getPublicId() . ']'] = $form['category[' . $this->f->articles['wipesB']->getPublicId() . ']'] = (string) $crawler->filter('#classify-' . $this->f->articles['wipesA']->getPublicId() . ' option')->reduce(static fn (Crawler $option): bool => trim($option->text()) === 'Entretien & Maison')->attr('value');
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->fresh();

        foreach (['wipesA', 'wipesB'] as $key) {
            $product = $this->product($this->f->articles[$key]);
            self::assertSame($home->getId(), $product->getCategory()?->getId());
            self::assertSame($home->getId(), $this->manager->getRepository(CourseReceiptLine::class)->findOneBy(['product' => $product])->getCategory()?->getId(), 'La ligne du ticket de ' . $key . ' suit.');
        }
    }

    public function testATypeLosingItsLastArticleLeavesItsNameOnTheLists(): void
    {
        foreach (['archive', 'remove'] as $gesture) {
            $type = $this->f->type('Boudoirs ' . $gesture, 'kg');
            $product = $this->article($gesture, 'BOUDOIRS ' . $gesture, $type, 200, 'g');
            $list = (new CourseShoppingList())->setUser($this->user)->setName('Samedi');
            $list->addItem($item = (new CourseShoppingListItem())->setGroup($type)->setDesiredQuantity(1)->setUnit('piece'));
            $this->manager->persist($list);
            $this->manager->flush();
            $this->get(CourseProductManager::class)->{$gesture}($this->user, $product);
            $this->manager->flush();
            $this->manager->refresh($item);
            self::assertNull($item->getGroup(), $gesture);
            self::assertSame('Boudoirs ' . $gesture, $this->get(BankEncryptionService::class)->decrypt((string) $item->getEncryptedLabel()));
        }
    }

    public function testAShrunkPackIsSeenAcrossUnitsAndNamedLikeEverywhere(): void
    {
        $type = $this->f->type('Adoucissant', 'l');
        $this->article('lenor', 'LENOR LQD JASMIN', $type, 1, 'l', null, 'Lenor', 'jasmin et rose');
        foreach ([[60, '1L', 3.0], [40, '1L', 3.0], [20, '900ML', 3.0], [5, '900ML', 3.6]] as [$days, $size, $price]) {
            $this->f->receipt('auchan', new \DateTime('-' . $days . ' days'), [['LENOR LQD JASMIN J' . $days . ' ' . $size, 'lenor', $price]]);
        }
        $this->manager->flush();
        $alerts = array_column($this->get(CoursePriceAlerts::class)->forUser($this->user), null, 'kind');
        // Le dernier achat se compare a celui d'avant: meme contenu. Sans lui, 900 ml suivent 1 l.
        self::assertArrayNotHasKey('shrink', $alerts);
        $this->f->receipt('auchan', new \DateTime('-2 days'), [['LENOR LQD JASMIN 0.8L', 'lenor', 3.6]]);
        $this->manager->flush();
        $this->get(CoursePriceBook::class)->reset();
        $this->get(CourseCatalog::class)->reset();
        $alerts = array_column($this->get(CoursePriceAlerts::class)->forUser($this->user), null, 'kind');
        self::assertSame('Lenor · jasmin et rose · 1 l', $alerts['shrink']['name'] ?? null);
        self::assertSame(11.1, $alerts['shrink']['percent']);
        self::assertSame('LENOR LQD JASMIN', $alerts['shrink']['cardName']);

        // Le meme nom sur la liste des changements de prix, les offres et le panier.
        $names = array_column($this->get(CourseProductPriceAnalyticsService::class)->storeCatalog($this->user, $this->f->stores['auchan']), 'name');
        self::assertContains('Lenor · jasmin et rose · 1 l', $names);
        $this->offer($this->f->articles['lenor'], 2.5);
        $this->manager->flush();
        $offers = $this->client->request('GET', '/courses/offers');
        self::assertStringContainsString('Lenor · jasmin et rose · 1 l', $offers->filter('.card')->last()->text());
        // Le libelle de la fiche reste montre, sous le nom seulement: ligne de l'offre et choix de l'article.
        self::assertSame('Lenor · jasmin et rose · 1 l', $offers->filter('.card')->last()->filter('a[data-card-url]')->text());
        self::assertSame('Libellé : LENOR LQD JASMIN', $offers->filter('.card')->last()->filter('[data-card-name]')->text());
        $option = $offers->filter('#offer-product option[value="' . $this->f->articles['lenor']->getPublicId() . '"]');
        self::assertSame(['Lenor · jasmin et rose · 1 l', 'LENOR LQD JASMIN'], [$option->text(), $option->attr('data-note')]);
        self::assertStringContainsString('LENOR LQD JASMIN', (string) $option->attr('data-search'));
    }

    public function testAKnownContentOfTheOtherFamilyIsNotSaidMissing(): void
    {
        $type = $this->f->type('Crème liquide', 'l');
        $cream = $this->article('cream', 'CREME LIQUIDE', $type, 630, 'g');
        $this->f->receipt('auchan', new \DateTime('-3 days'), [['CREME LIQUIDE', 'cream', 2.0]]);
        $this->manager->flush();
        $entry = $this->get(CourseCatalog::class)->entry($this->user, 'g' . $type->getPublicId());
        self::assertSame('La fiche de l\'article indique un poids (630 g) : la comparaison est au litre.', $entry['articles'][0]['reason']);
        $card = $this->client->request('GET', '/courses/card/g' . $type->getPublicId())->text();
        self::assertStringContainsString('contenu en poids, comparaison au litre', $card);
        self::assertStringNotContainsString('contenu du paquet à compléter', $card);
        self::assertStringContainsString('la comparaison est au litre', $this->client->request('GET', '/courses/complete')->text());
        $this->product($cream)->setPackageQuantity(null)->setContentUnit(null);
        $this->manager->flush();
        $this->get(CourseCatalog::class)->reset();
        self::assertStringContainsString('contenu du paquet à compléter', $this->client->request('GET', '/courses/card/g' . $type->getPublicId())->text());
    }

    public function testAnArticleKeepsWhoChoseTheUnitOfTheTypeItLeaves(): void
    {
        $organizer = $this->get(CourseProductOrganizer::class);
        foreach ([false, true] as $byUser) {
            $name = $byUser ? 'Riz' : 'Semoule';
            $product = $this->article($name, strtoupper($name), $this->f->type($name, 'kg')->setCompareByUser($byUser), 500, 'g');
            $this->manager->flush();
            $organizer->assign($this->user, $product, '');
            $this->manager->flush();
            self::assertSame(['kg', $byUser], [$product->getCompareUnit(), $product->isCompareByUser()]);
            $type = $organizer->assign($this->user, $product, $name . ' nouveau');
            self::assertSame(['kg', $byUser], [$type->getCompareUnit(), $type->isCompareByUser()], $name);
        }
        // Une unite posee par un traitement automatique ne remplace pas celle, automatique aussi, du type rejoint.
        $product = $this->article('oil', 'HUILE', $this->f->type('Huile', 'kg'), 1, 'l');
        $this->manager->flush();
        $organizer->assign($this->user, $product, '');
        $product->setGroup($litre = $this->f->type('Huile d\'olive', 'l'));
        self::assertSame(['l', false], [$litre->getCompareUnit(), $litre->isCompareByUser()]);
    }

    public function testUndoingAFillNeverBringsBackASubcategoryOfAnotherFamily(): void
    {
        $flour = $this->article('flour', 'FARINE T45', $this->f->type('Farine de blé', 'kg'), 500, 'g');
        $subs = [];
        foreach (['Farines', 'Pains'] as $name) {
            $this->manager->persist($subs[] = (new CourseSubcategory())->setUser($this->user)->setCategory($flour->getCategory())->setName($name));
        }
        $flour->setSubcategory($subs[0]);
        $this->manager->flush();
        $journal = $this->get(CourseAiJournal::class);
        $journal->begin('test');
        $before = $journal->snapshot($flour);
        $flour->setSubcategory($subs[1]);
        $journal->filled($this->user, $flour, $before);
        $flour->setCategory($this->f->category('Boissons'));
        $this->manager->flush();
        $journal->undo($this->user, $this->manager->getRepository(CourseAiChange::class)->findOneBy(['product' => $flour]));
        self::assertNull($flour->getSubcategory());
    }

    private function article(string $key, string $label, \App\Entity\CourseProductGroup $type, float $each, string $unit, ?float $count = null, ?string $brand = null, ?string $precision = null): CourseProduct
    {
        return $this->f->articles[$key] = $this->f->article($label, $this->f->category('Épicerie salée'), $type, $brand, $precision, $count, $each, $unit);
    }

    private function draft(CourseProduct $product, float $price): CourseOffer
    {
        return (new CourseOffer())->setUser($this->user)->setProduct($product)->setStore($this->f->stores['kehl'])->setUnitPrice($price)->setUnit('piece')->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+5 days'));
    }

    private function offer(CourseProduct $product, float $price): CourseOffer
    {
        $this->manager->persist($offer = $this->draft($product, $price));

        return $offer;
    }

    private function product(CourseProduct $product): CourseProduct
    {
        $found = $this->manager->find(CourseProduct::class, $product->getId());
        $this->manager->refresh($found);

        return $found;
    }

    private function fresh(): void
    {
        $this->manager->flush();
        $this->manager->clear();
        $this->user = $this->manager->find(User::class, $this->user->getId());
        $this->get(CourseCatalog::class)->reset();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function get(string $class): object
    {
        return static::getContainer()->get($class);
    }
}
