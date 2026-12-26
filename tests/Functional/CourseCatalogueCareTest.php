<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseAiChange;
use App\Entity\CourseCategory;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\CourseOffer;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiJournal;
use App\Service\Course\Ai\CourseCatalogueTidier;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CoursePriceSurveyBuilder;
use App\Service\Course\CourseShelfPrices;
use App\Tests\Support\FakeOpenServicesHttpClient;
use App\Tests\Support\FakeProductAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Tests\Support\Readable;

/**
 * Catalogue: les saisies manuelles sont conservees, et chaque chiffre dit ce qu'il est: « Vendu », contenus, fusions,
 * lignes de liste, courbe d'un type, noms qui se confondent.
 *
 * Tout est invente.
 */
final class CourseCatalogueCareTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        FakeOpenServicesHttpClient::$responses = [];
        FakeOpenServicesHttpClient::$requests = [];
        $this->client = static::createClient();
        // Un seul noyau pour tout le test: les services appeles directement et les pages partagent la meme base
        // ouverte.
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    /**
     * Le premier prix saisi d'un article jamais achete dit comment il se vend; ensuite, plus rien ne change tout seul.
     */
    public function testSoldByFollowsTheFirstPriceEntered(): void
    {
        [$user, $category, $store] = $this->start('vendu');
        $shelf = static::getContainer()->get(CourseShelfPrices::class);
        $pack = fn (string $name): CourseProduct => $this->product($user, $name, $category, null)->setDefaultUnit('kg')->setPackageQuantity(250)->setContentUnit('g');
        [$seen, $promo, $offered, $kept] = [$pack('SEEN'), $pack('PROMO'), $pack('OFFERED'), $pack('KEPT')];
        $loose = $this->product($user, 'LOOSE', $category, null);
        $bought = $pack('BOUGHT');
        $this->receipt($user, $store, '2026-12-01', [['BOUGHT', $bought, 2.5]]);
        $this->entityManager->flush();

        $shelf->record($user, $seen, $store, 2.5, 'piece', false);
        $shelf->record($user, $promo, $store, 2.1, 'piece', true);
        $shelf->record($user, $loose, $store, 3.9, 'kg', false);
        $shelf->record($user, $kept, $store, 9.9, 'kg', false);
        $shelf->record($user, $bought, $store, 2.6, 'piece', false);
        $this->client->loginUser($user);
        $this->offer($offered, $store, '2,50');
        $sold = fn (CourseProduct ...$all): array => array_map(fn (CourseProduct $one): ?string => $this->entityManager->getRepository(CourseProduct::class)->find($one->getId())?->getDefaultUnit(), $all);
        self::assertSame(['piece', 'piece', 'piece', 'kg', 'kg', 'kg'], $sold($seen, $promo, $offered, $loose, $kept, $bought));

        // Le choix fait ensuite sur la fiche n'est pas modifie par le prix suivant.
        [$user, $seen] = [$this->entityManager->getRepository(User::class)->find($user->getId()), $this->entityManager->getRepository(CourseProduct::class)->find($seen->getId())];
        self::assertTrue($user !== null && $seen !== null);
        $seen->setDefaultUnit('kg');
        $shelf->record($user, $seen, $this->store($user, 'Netto Exempleville', 'Netto', 'DE'), 2.7, 'piece', false);
        self::assertSame('kg', $seen->getDefaultUnit());
    }

    /** Releve Excel et fiche: un paquet au contenu connu se releve a la piece, meme si « Vendu » dit « au poids ». */
    public function testAPackIsSurveyedByThePiece(): void
    {
        [$user, $category, $store] = $this->start('paquet');
        $type = $this->group($user, 'Beurre doux');
        $this->product($user, 'BEURRE 250G', $category, $type)->setDefaultUnit('kg')->setPackageQuantity(250)->setContentUnit('g');
        $this->entityManager->flush();
        $builder = static::getContainer()->get(CoursePriceSurveyBuilder::class);
        $sheet = $builder->build($user, $builder->select($user, CoursePriceSurveyBuilder::SCOPE_ALL), [$store->getPublicId()])->getActiveSheet();
        $texts = [];
        foreach ($sheet->toArray() as $row) {
            array_push($texts, ...array_map('strval', array_filter($row, 'is_scalar')));
        }
        self::assertContains('la pièce', $texts);
        self::assertNotContains(\App\Service\Course\CoursePriceSurveyFormat::unitText('kg'), $texts);

        $this->client->loginUser($user);
        $selected = $this->client->request('GET', '/courses/card/g' . $type->getPublicId())->filter('select[name="unit"] option[selected]')->each(static fn ($node): string => (string) $node->attr('value'));
        self::assertContains('piece', $selected);
        self::assertNotContains('kg', $selected);
    }

    /** Un champ vide a la main le reste: Claude ne le remplit pas. */
    public function testAFieldTheUserEmptiedIsNotFilledAgain(): void
    {
        [$user, $category] = $this->start('vide');
        $type = $this->group($user, 'Confiture');
        $jam = $this->product($user, 'CONFITURE', $category, $type)->setPackageQuantity(370)->setContentUnit('g')->setEncryptedBrand($this->encryption->encrypt('Inventée'))->setEncryptedPrecision($this->encryption->encrypt('abricot'));
        $other = $this->product($user, 'CONFITURE B', $category, $type);
        $this->entityManager->flush();
        $manager = static::getContainer()->get(CourseProductManager::class);
        $manager->applyContent($jam, null, null, null);
        $manager->applyBrand($jam, '');
        static::getContainer()->get(\App\Service\Course\CourseArticles::class)->setPrecision($jam, '');
        $this->entityManager->flush();

        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            $sent = json_decode(substr($instruction, (int) strpos($instruction, "Articles:\n") + 10), true, 512, JSON_THROW_ON_ERROR);

            return [
                'types' => [['name' => 'Confiture', 'subcategory' => 'Pâtes, Riz & Féculents', 'compare_unit' => 'kg', 'unit_label' => null]],
                'articles' => array_map(static fn (array $one): array => ['id' => $one['id'], 'type' => 'Confiture', 'precision' => 'fraise', 'brand' => 'Marque lue', 'content_quantity' => 370, 'content_unit' => 'g', 'unit_count' => null, 'confidence' => 'high'], $sent),
            ];
        };
        static::getContainer()->get(CourseCatalogueTidier::class)->tidy($user);
        $this->entityManager->clear();
        [$jam, $other] = array_map(fn (CourseProduct $one): ?CourseProduct => $this->entityManager->getRepository(CourseProduct::class)->find($one->getId()), [$jam, $other]);
        self::assertSame([null, null, null, null], [$jam?->getEncryptedBrand(), $jam?->getEncryptedPrecision(), $jam?->getPackageQuantity(), $jam?->getProposedContent()]);
        self::assertNotNull($other?->getEncryptedBrand());
    }

    /** Fusion: « 6 unites » d'un pack ne se pose pas sur une bouteille de 1,15 l, ni l'inverse. */
    public function testMergingNeverMixesTwoContents(): void
    {
        [$user, $category] = $this->start('fusion');
        $manager = static::getContainer()->get(CourseProductManager::class);
        $water = fn (string $name, ?float $litres, ?float $count): CourseProduct => $this->product($user, $name, $category, null)->setPackageQuantity($litres)->setContentUnit($litres !== null ? 'l' : null)->setUnitCount($count);
        $merge = function (CourseProduct $source, CourseProduct $target) use ($user, $manager): array {
            $this->entityManager->flush();
            $manager->merge($user, $source, $target);

            return [$target->getPackageQuantity() !== null ? (float) $target->getPackageQuantity() : null, $target->getUnitCount()];
        };
        self::assertSame([1.15, null], $merge($water('PACK A', 6.9, 6), $water('BOTTLE A', 1.15, null)));
        self::assertSame([null, 6.0], $merge($water('BOTTLE B', 1.15, null), $water('PACK B', null, 6)));
        self::assertSame([6.9, 6.0], $merge($water('PACK C', 6.9, 6), $water('PACK D', 6.9, null)));
        self::assertSame([6.9, 6.0], $merge($water('PACK E', 6.9, 6), $water('EMPTY', null, null)));
    }

    /** Deux lignes de liste de deux articles fusionnes n'en font plus qu'une; archiver rend la ligne au type. */
    public function testListLinesFollowAMergeAndAnArchive(): void
    {
        [$user, $category] = $this->start('lignes');
        $type = $this->group($user, 'Farine');
        [$a, $b, $c] = array_map(fn (string $name): CourseProduct => $this->product($user, $name, $category, $type), ['FARINE A', 'FARINE B', 'FARINE C']);
        [$open, $old] = [(new CourseShoppingList())->setUser($user)->setName('Samedi'), (new CourseShoppingList())->setUser($user)->setName('Passée')->archive()];
        foreach ([[$open, $a], [$open, $b], [$old, $c]] as [$list, $product]) {
            $list->addItem((new CourseShoppingListItem())->setGroup($type)->setProduct($product)->setDesiredQuantity(1)->setUnit('piece'));
            $this->entityManager->persist($list);
        }
        $this->entityManager->flush();
        $manager = static::getContainer()->get(CourseProductManager::class);
        $manager->merge($user, $a, $b);
        $this->entityManager->flush();
        $items = fn (CourseShoppingList $list): array => $this->entityManager->getRepository(CourseShoppingListItem::class)->findBy(['shoppingList' => $list]);
        self::assertCount(1, $items($open));
        self::assertSame(2.0, (float) $items($open)[0]->getDesiredQuantity());

        $manager->archive($user, $b);
        $manager->archive($user, $c);
        $this->entityManager->flush();
        self::assertNull($items($open)[0]->getProduct());
        self::assertSame($c, $items($old)[0]->getProduct(), 'une liste archivee ne change pas');
    }

    /** Le journal ne dit « accepté » que de ce qui a ete demande. */
    public function testTheJournalOnlySaysAcceptedForWhatWasAsked(): void
    {
        [$user, $category] = $this->start('journal');
        $product = $this->product($user, 'SEL', $category, $this->group($user, 'Sel'));
        $this->entityManager->flush();
        $write = fn (array $state): string => (string) $this->encryption->encrypt(json_encode($state, JSON_THROW_ON_ERROR));
        foreach ([[], ['signature' => 'move|x']] as $more) {
            $this->entityManager->persist((new CourseAiChange())->setUser($user)->setProduct($product)->setKind('move')->setStatus(CourseAiChange::STATUS_APPLIED)
                ->setEncryptedBefore($write(['group' => null, 'name' => 'Avant']))->setEncryptedAfter($write(['group' => $product->getGroup()?->getPublicId(), 'name' => 'Sel', 'created' => false] + $more)));
        }
        $this->entityManager->flush();
        $accepted = [];
        foreach (static::getContainer()->get(CourseAiJournal::class)->history($user) as $batch) {
            array_push($accepted, ...array_column($batch['changes'], 'accepted'));
        }
        self::assertEqualsCanonicalizing([true, false], $accepted);
    }

    /** Prix d'une offre et contenu: un texte qui n'est pas un nombre est refuse, jamais coupe. */
    public function testAPriceThatIsNotANumberIsRefused(): void
    {
        [$user, $category, $store] = $this->start('prix');
        $product = $this->product($user, 'HUILE', $category, null);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        foreach (['12.345,60', '2,5abc', '1e300', '0', '-3'] as $wrong) {
            $this->offer($product, $store, $wrong);
        }
        self::assertSame(0, $this->entityManager->getRepository(CourseOffer::class)->count([]));
        $this->offer($product, $store, '2,50');
        self::assertSame(1, $this->entityManager->getRepository(CourseOffer::class)->count([]));
        self::assertSame([null, null, 1234.5], [CourseShelfPrices::price('12.345,60'), CourseShelfPrices::price('2,5abc'), CourseShelfPrices::price('1 234,50')]);
    }

    /** Une proposition egale a ce qui est enregistre n'est ni gardee ni montree. */
    public function testAProposalEqualToTheRecordedContentIsDropped(): void
    {
        $product = (new CourseProduct())->setPackageQuantity(1000)->setContentUnit('g')->setUnitCount(6);
        self::assertNull($product->proposeContent(1, 'kg')->getProposedContent());
        self::assertNull($product->proposeCount(6)->getProposedCount());
        self::assertSame(['quantity' => 1.5, 'unit' => 'kg'], $product->proposeContent(1.5, 'kg')->getProposedContent());
        self::assertSame(5.0, $product->proposeCount(5)->getProposedCount());
    }

    /**
     * « Comparer » un type suit l'unite de comparaison du type; un achat sans contenu reste hors de la courbe, et c'est
     * dit.
     */
    public function testTheCurveOfATypeFollowsItsComparisonUnit(): void
    {
        [$user, $category, $store] = $this->start('courbe');
        $type = $this->group($user, 'Œufs')->setCompare('unit', 'œuf');
        $ten = $this->product($user, 'EIER 10ER', $category, $type)->setUnitCount(10)->setPackageQuantity(530)->setContentUnit('g');
        $unknown = $this->product($user, 'EIER', $category, $type);
        $this->receipt($user, $store, '2026-12-01', [['EIER 10ER', $ten, 3.0], ['EIER', $unknown, 2.0]]);
        $this->entityManager->flush();
        $entry = static::getContainer()->get(CourseCatalog::class)->entry($user, 'g' . $type->getPublicId());
        self::assertNotNull($entry);
        $chart = static::getContainer()->get(CourseProductPriceAnalyticsService::class)->evolutionByChain($user, [$ten, $unknown], $entry);
        $plotted = array_merge(...array_column($chart['series'], 'points'));
        self::assertSame('œuf', $chart['unitLabel']);
        self::assertContains(0.3, array_column($plotted, 'y'));
        self::assertSame(2, count($plotted) + $chart['skipped']);
        $this->client->loginUser($user);
        $this->client->request('GET', '/courses/analytics?group=' . $type->getPublicId());
        self::assertResponseIsSuccessful();
    }

    /** Deux articles au meme nom dans un type: chacun dit ce qui le distingue, partout. */
    public function testTwoArticlesWithTheSameNameAreToldApart(): void
    {
        [$user, $category, $store] = $this->start('jumeaux');
        $type = $this->group($user, 'Beurre demi-sel');
        [$first, $second] = array_map(fn (string $name): CourseProduct => $this->product($user, $name, $category, $type)->setPackageQuantity(250)->setContentUnit('g')->setEncryptedPrecision($this->encryption->encrypt('doux')), ['BEURRE UN', 'BEURRE DEUX']);
        $this->receipt($user, $store, '2026-12-01', [['BEURRE UN', $first, 2.0]]);
        $this->receipt($user, $this->store($user, 'Netto Exempleville', 'Netto', 'DE'), '2026-12-02', [['BEURRE DEUX', $second, 2.0]]);
        $this->entityManager->flush();
        $entry = static::getContainer()->get(CourseCatalog::class)->entry($user, 'g' . $type->getPublicId());
        $labels = array_column($entry['articles'] ?? [], 'label');
        self::assertCount(2, array_unique($labels));
        self::assertStringContainsString('Lidl', implode('|', $labels));
        self::assertStringContainsString('Netto', implode('|', $labels));
    }

    /** Open Food Facts: le contenu lu se montre a cote des champs, une fois, et rien n'est enregistre. */
    public function testOpenFoodFactsContentIsOnlySuggested(): void
    {
        [$user, $category] = $this->start('off');
        $product = $this->product($user, 'EAU', $category, null)->setBarcode('4006381333931');
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $edit = '/courses/products/' . $product->getPublicId() . '/edit';
        $ask = function (string $quantity) use ($edit): string {
            FakeOpenServicesHttpClient::$responses = ['openfoodfacts.org/api/v2/product' => ['status' => 1, 'product' => ['product_name' => 'Eau inventée', 'quantity' => $quantity]]];
            $form = $this->client->request('GET', $edit)->filter('form[action$="/enrich"]')->form();
            $this->client->submit($form);

            return $this->client->followRedirect()->html();
        };
        self::assertStringContainsString('Lu dans Open Food Facts', $ask('1,5 L'));
        self::assertNull($this->entityManager->getRepository(CourseProduct::class)->find($product->getId())?->getPackageQuantity());
        self::assertStringNotContainsString('Lu dans Open Food Facts', $this->client->request('GET', $edit)->html());
        // « 6 bouteilles de 1,5 L » ne se devine pas.
        $html = $ask('6 bouteilles de 1,5 L');
        self::assertStringNotContainsString('Lu dans Open Food Facts', $html);
        self::assertStringContainsString('indiquez vous-m', $html);
    }

    /** « Articles à compléter » sans rien a completer: le script de recherche trouve son champ. */
    public function testTheEmptyPageKeepsTheSearchTarget(): void
    {
        [$user] = $this->start('rien');
        $this->client->loginUser($user);
        self::assertCount(1, $this->client->request('GET', '/courses/complete')->filter('[data-row-search-target="input"]'));
    }

    /**
     * L'ouvrier remet les services a zero entre deux travaux et Doctrine oublie tout: aucun service ne rend une entite
     * d'avant.
     */
    public function testTwoJobsInARowNeverShareEntities(): void
    {
        [$user, $category, $store] = $this->start('ouvrier');
        $ids = [];
        foreach (['RIZ UN', 'RIZ DEUX', 'RIZ TROIS'] as $name) {
            $product = $this->product($user, $name, $category, null);
            $this->receipt($user, $store, '2026-12-01', [[$name, $product, 2.0]]);
            $this->entityManager->flush();
            $ids[] = $product->getId();
        }
        $userId = $user->getId();
        $resetter = static::getContainer()->get('services_resetter');
        foreach ($ids as $id) {
            $resetter->reset();
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            self::assertFalse($manager->contains($user));
            $user = $manager->find(User::class, $userId);
            $product = $manager->find(CourseProduct::class, $id);
            self::assertTrue($user !== null && $product !== null);
            static::getContainer()->get(\App\Service\Course\CourseProductOrganizer::class)->assign($user, $product, 'Riz', true);
            $suggested = static::getContainer()->get(\App\Service\Course\CourseCategorySuggester::class)->suggest($user, 'RIZ LONG');
            self::assertTrue($suggested === null || $manager->contains($suggested));
            foreach (static::getContainer()->get(CourseCatalog::class)->build($user)['entries'] as $entry) {
                self::assertTrue($manager->contains($entry['articles'][0]['product']));
            }
            $manager->flush();
        }
        self::assertSame(1, $this->entityManager->getRepository(CourseProductGroup::class)->count([]));
    }

    /** Une famille sans icone s'enregistre, avec l'icone de depart. */
    public function testAFamilyIsSavedWithoutAnIcon(): void
    {
        [$user, $category] = $this->start('icone');
        $this->client->loginUser($user);
        $form = $this->client->request('GET', '/courses/categories/' . $category->getPublicId() . '/edit')->filter('form[name="course_category"]')->form();
        $form['course_category[icon]'] = '';
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/categories');
        self::assertSame('shopping-basket', $this->entityManager->getRepository(CourseCategory::class)->find($category->getId())?->getIcon());
    }

    /**
     * Fusion: la fiche gardee sans type prend celui de l'autre (et sa famille), sauf si le type lui a ete retire a la
     * main; la precision suit.
     */
    public function testAMergeKeepsTheTypeAndThePrecisionOfTheOtherCard(): void
    {
        [$user, $category] = $this->start('fusion-type');
        $dairy = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Crèmerie & Produits laitiers', ['user' => $user]);
        self::assertNotNull($dairy);
        $manager = static::getContainer()->get(CourseProductManager::class);
        $milk = $this->group($user, 'Lait');
        $this->product($user, 'LAIT C', $dairy, $milk);
        $source = $this->product($user, 'LAIT A', $dairy, $milk)->setGroupByUser(true)->setEncryptedPrecision($this->encryption->encrypt('demi-écrémé'))->setPrecisionByUser(true);
        $target = $this->product($user, 'LAIT B', $category, null);
        $this->entityManager->flush();
        $manager->merge($user, $source, $target);
        self::assertSame([$milk, true, $dairy, 'demi-écrémé', true], [$target->getGroup(), $target->isGroupByUser(), $target->getCategory(), $this->encryption->decrypt($target->getEncryptedPrecision()), $target->isPrecisionByUser()]);

        // Type retire et precision videe a la main sur la fiche gardee: rien ne lui est redonne.
        $other = $this->product($user, 'LAIT D', $dairy, $milk)->setEncryptedPrecision($this->encryption->encrypt('entier'));
        $mine = $this->product($user, 'LAIT E', $category, null)->setGroupByUser(true)->setPrecisionByUser(true);
        $this->entityManager->flush();
        $manager->merge($user, $other, $mine);
        self::assertSame([null, $category, null], [$mine->getGroup(), $mine->getCategory(), $mine->getEncryptedPrecision()]);
    }

    /** Un article ou un magasin archive entre-temps ne recoit plus d'offre, de consigne ni de contenu. */
    public function testAnArchivedCardOrShopIsRefused(): void
    {
        [$user, $category, $store] = $this->start('archive');
        $live = $this->product($user, 'VIVANT', $category, null);
        $gone = $this->product($user, 'ARCHIVE', $category, null)->setBarcode('3017620422003');
        $gone->archive();
        $closed = $this->store($user, 'Netto Exempleville', 'Netto', 'DE');
        $closed->archive();
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $offers = fn (): int => $this->entityManager->getRepository(CourseOffer::class)->count([]);
        $this->offer($gone, $store, '2,50');
        $this->offer($live, $closed, '2,50');
        self::assertSame(0, $offers());
        $this->offer($live, $store, '2,50');
        self::assertSame(1, $offers());

        $this->client->request('GET', '/courses/products/' . $gone->getPublicId() . '/barcode');
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], FakeOpenServicesHttpClient::$requests);
    }

    /**
     * Une offre identique (article, magasin, prix, dates et note) n'est pas enregistree deux fois, et l'ecran le dit.
     */
    public function testAnIdenticalOfferIsNotRecordedTwice(): void
    {
        [$user, $category, $store] = $this->start('doublon');
        $product = $this->product($user, 'PROMO', $category, null);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $offers = fn (): int => $this->entityManager->getRepository(CourseOffer::class)->count([]);
        $this->offer($product, $store, '2,50');
        $said = fn (): string => (string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes');
        self::assertStringContainsString('success', $said());
        $this->offer($product, $store, '2,50');
        self::assertSame(['info' => [CourseShelfPrices::ALREADY]], json_decode($said(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(1, $offers());

        // La meme promotion vue en rayon porte la note « Vu en rayon »: une autre offre, puis la meme regle, dite dans
        // la reponse.
        $token = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(null, false), true, 512, JSON_THROW_ON_ERROR)['token'];
        $see = function (string $price) use ($token, $product, $store): string {
            $this->client->request('POST', '/courses/products/' . $product->getPublicId() . '/shelf-price', ['_token' => $token, 'store' => $store->getPublicId(), 'price' => $price, 'unit' => 'piece', 'promo' => '1', 'until' => date('Y-m-d')]);
            self::assertResponseIsSuccessful();

            return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['message'];
        };
        self::assertStringStartsWith('Promotion enregistrée', $see('2,50'));
        self::assertSame(2, $offers());
        self::assertSame(CourseShelfPrices::ALREADY, $see('2,50'));
        self::assertSame(2, $offers());
        // Un autre prix est une autre offre: les deux restent enregistrees.
        self::assertStringStartsWith('Promotion enregistrée', $see('2,40'));
        self::assertSame(3, $offers());
        // Un contenu propre a l'offre en fait une autre offre; une offre retiree peut etre saisie de nouveau.
        $shelf = static::getContainer()->get(CourseShelfPrices::class);
        $today = new \DateTimeImmutable('today');
        [$user, $product, $store] = [$this->entityManager->find(User::class, $user->getId()), $this->entityManager->find(CourseProduct::class, $product->getId()), $this->entityManager->find(CourseStore::class, $store->getId())];
        self::assertTrue($user !== null && $product !== null && $store !== null);
        $big = ['quantity' => 500.0, 'unit' => 'g', 'count' => 1.0];
        self::assertFalse($shelf->record($user, $product, $store, 2.4, 'piece', true, $today, null, $big)['known']);
        self::assertTrue($shelf->record($user, $product, $store, 2.4, 'piece', true, $today, null, $big)['known']);
        foreach ($this->entityManager->getRepository(CourseOffer::class)->findAll() as $offer) {
            $offer->archive();
        }
        $this->entityManager->flush();
        self::assertFalse($shelf->record($user, $product, $store, 2.4, 'piece', true, $today, null, $big)['known']);
    }

    /**
     * Les mots cherches ne partent vers Open Food Facts que depuis le bouton de la page (jeton); un code, que depuis le
     * lecteur.
     */
    public function testALinkAloneNeverAsksOpenFoodFacts(): void
    {
        [$user, $category] = $this->start('jeton');
        $product = $this->product($user, 'CONFITURE', $category, null);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $url = '/courses/products/' . $product->getPublicId() . '/barcode';
        $crawler = $this->client->request('GET', $url, ['q' => 'confiture abricot']);
        self::assertResponseIsSuccessful();
        self::assertSame([], FakeOpenServicesHttpClient::$requests);
        self::assertStringContainsString('Lancez la recherche avec le bouton', (string) json_encode(json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE));
        $this->client->submit($crawler->selectButton('Chercher')->form());
        self::assertResponseIsSuccessful();
        $asked = count(FakeOpenServicesHttpClient::$requests);
        self::assertGreaterThan(0, $asked);

        $this->client->request('GET', '/courses/barcode/3017620422003');
        self::assertResponseStatusCodeSame(403);
        self::assertCount($asked, FakeOpenServicesHttpClient::$requests);
    }

    /**
     * « Articles dont le prix a monté ou baissé »: les plus grands ecarts d'abord, hausses et baisses ensemble, sans
     * les prix inchanges.
     */
    public function testPriceChangesListRisesAndFallsButNotUnchangedPrices(): void
    {
        [$user, $category, $store] = $this->start('ecarts');
        foreach (['HAUSSE' => [1.0, 1.2], 'BAISSE' => [2.0, 1.0], 'EGAL' => [3.0, 3.0], 'PETITE' => [1.0, 1.05]] as $name => [$first, $last]) {
            $product = $this->product($user, $name, $category, null);
            $this->receipt($user, $store, '2026-11-01', [[$name, $product, $first]]);
            $this->receipt($user, $store, '2026-12-01', [[$name, $product, $last]]);
        }
        $this->entityManager->flush();
        $changes = static::getContainer()->get(\App\Service\Course\CourseProductPriceAnalyticsService::class)->priceChanges($user);
        self::assertSame([['BAISSE', -50.0], ['HAUSSE', 20.0], ['PETITE', 5.0]], array_map(static fn (array $row): array => [$row['name'], $row['percent']], $changes));
        $this->client->loginUser($user);
        $text = (string) preg_replace('/[ \t\r\n]+/', ' ', $this->client->request('GET', '/courses/analytics')->filter('main')->text());
        self::assertStringContainsString('Articles dont le prix a monté ou baissé', $text);
        self::assertStringContainsString('Ne sont pas listés : un article dont le prix n\'a pas changé', $text);
        self::assertStringContainsString('Comparer des types de produit', $text);
    }

    /** La fiche dit de chaque prix d'achat ce qu'il est: le prix normal, et le prix paye en promotion. */
    public function testTheCardNamesTheNormalPriceAndThePaidPrice(): void
    {
        [$user, $category, $store] = $this->start('promotion');
        $product = $this->product($user, 'BISCUITS', $category, null);
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('-3 days'))->setTotalAmount(1.19);
        $line = fn (string $label): CourseReceiptLine => (new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setCategory($category)->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
        $receipt->addLine($line('BISCUITS')->setProduct($product)->setUnitPrice(1.99)->setLineTotal(1.99)->setDiscountAmount(0.80));
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/card/p' . $product->getPublicId());
        $table = $crawler->filter('table[data-controller="table-sort"]')->last();
        self::assertStringContainsString('Prix normal', $table->filter('thead')->text());
        $cell = (string) preg_replace('/[ \t\r\n]+/', ' ', $table->filter('tbody')->text());
        self::assertStringContainsString('1,99 €payé 1,19 € en promotion', str_replace('€ payé', '€payé', $cell));
        self::assertStringNotContainsString('(promo)', $cell);
    }

    /** Le code-barres passe d'une fiche a l'autre: les prix publics relus suivent, au lieu de rester sur l'ancienne. */
    public function testPublicPricesFollowTheBarcode(): void
    {
        [$user, $category] = $this->start('prix-publics');
        $a = $this->product($user, 'FICHE A', $category, null)->setBarcode('3017620422003');
        $b = $this->product($user, 'FICHE B', $category, null);
        $this->entityManager->flush();
        FakeOpenServicesHttpClient::$responses = ['3017620422003' => ['items' => [['id' => 77, 'price' => 2.5, 'currency' => 'EUR', 'date' => date('Y-m-d'), 'price_is_discounted' => false, 'location' => ['osm_id' => 5, 'osm_type' => 'NODE', 'osm_name' => 'Magasin', 'osm_address_city' => 'Exempleville', 'osm_address_country_code' => 'FR']]]]];
        $service = static::getContainer()->get(\App\Service\Course\External\CourseExternalPriceService::class);
        self::assertSame(1, $service->refreshPrices($user, $a)['total']);
        $a->setBarcode(null);
        $b->setBarcode('3017620422003');
        $this->entityManager->flush();
        self::assertSame(1, $service->refreshPrices($user, $b)['total']);
        $prices = static::getContainer()->get(\App\Repository\CoursePriceObservationRepository::class);
        self::assertSame([0, 1], [count($prices->findPublicForProduct($user, $a)), count($prices->findPublicForProduct($user, $b))]);
    }

    /** Un prix rendu par la recherche generale et par celle d'un magasin relie n'est enregistre qu'une fois. */
    public function testAPublicPriceFoundTwiceIsRecordedOnce(): void
    {
        [$user, $category, $store] = $this->start('prix-double');
        $store->setOsmRef('node/5');
        $product = $this->product($user, 'FICHE', $category, null)->setBarcode('3017620422003');
        $this->entityManager->flush();
        FakeOpenServicesHttpClient::$responses = ['3017620422003' => ['items' => [['id' => 77, 'price' => 2.5, 'currency' => 'EUR', 'date' => date('Y-m-d'), 'price_is_discounted' => false, 'location' => ['osm_id' => 5, 'osm_type' => 'NODE', 'osm_name' => 'Magasin', 'osm_address_city' => 'Exempleville', 'osm_address_country_code' => 'FR']]]]];
        $service = static::getContainer()->get(\App\Service\Course\External\CourseExternalPriceService::class);
        self::assertSame(['stores' => 1, 'added' => 1, 'total' => 1], $service->refreshPrices($user, $product));
        self::assertSame(['stores' => 1, 'added' => 0, 'total' => 1], $service->refreshPrices($user, $product));
    }

    /** Un autre code-barres designe un autre produit: les prix publics de l'ancien code ne restent pas sur la fiche. */
    public function testPublicPricesOfAFormerBarcodeLeaveTheArticle(): void
    {
        [$user, $category] = $this->start('ancien-code');
        $product = $this->product($user, 'FICHE', $category, null)->setBarcode('3017620422003');
        $this->entityManager->flush();
        $answer = static fn (int $id, float $price): array => ['items' => [['id' => $id, 'price' => $price, 'currency' => 'EUR', 'date' => date('Y-m-d'), 'price_is_discounted' => false, 'location' => ['osm_id' => 5, 'osm_type' => 'NODE', 'osm_name' => 'Magasin', 'osm_address_city' => 'Exempleville', 'osm_address_country_code' => 'FR']]]];
        FakeOpenServicesHttpClient::$responses = ['3017620422003' => $answer(77, 2.1), '4006381333931' => $answer(78, 9.9)];
        $service = static::getContainer()->get(\App\Service\Course\External\CourseExternalPriceService::class);
        $prices = fn (): array => array_map(static fn (\App\Entity\CoursePriceObservation $price): float => (float) $price->getUnitPrice(), static::getContainer()->get(\App\Repository\CoursePriceObservationRepository::class)->findPublicForProduct($user, $product));
        $service->refreshPrices($user, $product);
        // Le meme code, ecrit avec un zero devant: ses prix restent.
        $product->setBarcode('03017620422003');
        $this->entityManager->flush();
        self::assertSame([2.1], $prices());
        $product->setBarcode('4006381333931');
        $this->entityManager->flush();
        self::assertSame([], $prices());
        $service->refreshPrices($user, $product);
        self::assertSame([9.9], $prices());
        $product->setBarcode(null);
        $this->entityManager->flush();
        self::assertSame([], $prices());
    }

    private function offer(CourseProduct $product, CourseStore $store, string $price): void
    {
        $token = $this->client->request('GET', '/courses/offers')->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/courses/offers', ['_token' => $token, 'product' => $product->getPublicId(), 'store' => $store->getPublicId(), 'unitPrice' => $price, 'unit' => 'piece', 'startsOn' => date('Y-m-d'), 'endsOn' => date('Y-m-d')]);
    }

    /** @param list<array{string, CourseProduct, float}> $lines */
    private function receipt(User $user, CourseStore $store, string $date, array $lines): void
    {
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $product, $amount]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($amount)->setLineTotal($amount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);
    }

    private function start(string $username): array
    {
        [$user] = $this->fixture($username);
        $category = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        self::assertNotNull($category);

        return [$user, $category, $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR')];
    }

    private function fixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$user, $account, $food] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();

        return [$user, $account];
    }

    private function store(User $user, string $name, string $chain, string $country): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain($chain)->setCountry($country);
        $this->entityManager->persist($store);

        return $store;
    }

    private function group(User $user, string $name): CourseProductGroup
    {
        $group = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '');
        $this->entityManager->persist($group);

        return $group;
    }

    private function product(User $user, string $name, CourseCategory $category, ?CourseProductGroup $group): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group);
        $this->entityManager->persist($product);

        return $product;
    }
}
