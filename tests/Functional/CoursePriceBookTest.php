<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CourseStoreManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use App\Tests\Support\Readable;

/**
 * Releve unique des prix: il suit seul les tickets et les offres, quel que soit le changement, et tous les ecrans y
 * lisent le meme dernier prix.
 *
 * Tout est invente: aucun extrait d'un vrai ticket.
 */
final class CoursePriceBookTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;
    private CoursePriceObservationWriter $writer;
    private CoursePriceBook $book;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $this->writer = static::getContainer()->get(CoursePriceObservationWriter::class);
        $this->book = static::getContainer()->get(CoursePriceBook::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testTheBookFollowsEveryChangeOfAReceiptOrAnOffer(): void
    {
        [$user, $category] = $this->fixture('releve');
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl');
        $auchan = $this->store($user, 'Auchan Exempleville', 'Auchan');
        $milk = $this->product($user, 'Lait', $category);
        $bread = $this->product($user, 'Pain', $category);
        $receipt = $this->receipt($user, $lidl, '2026-10-03', [['LAIT 1L', $milk, 1.00], ['PAIN', $bread, 1.20], ['SAC', null, 0.10]]);
        $this->entityManager->flush();

        // Deux articles rattaches a un produit: deux prix. La ligne sans produit n'est le prix de rien.
        self::assertSame([], $this->writer->drift());
        self::assertSame([['Lait', 'LAIT 1L', 1.0, '2026-10-03'], ['Pain', 'PAIN', 1.2, '2026-10-03']], $this->read($user));
        // Le prix au litre vient du libelle du ticket, calcule a la lecture.
        self::assertSame([1.0, 'l'], [$this->book->points($user)[0]['referencePrice'], $this->book->points($user)[0]['referenceUnit']]);

        // Correction d'une ligne d'un ticket confirme, rattachement de la ligne restee seule, remise.
        $lines = $receipt->getLines()->toArray();
        $lines[0]->setUnitPrice(1.10)->setLineTotal(1.10);
        $lines[1]->setDiscountAmount(0.20);
        $bag = $this->product($user, 'Sac', $category);
        $lines[2]->setProduct($bag);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame([['Lait', 'LAIT 1L', 1.1, '2026-10-03'], ['Pain', 'PAIN', 1.2, '2026-10-03'], ['Sac', 'SAC', 0.1, '2026-10-03']], $this->read($user));
        self::assertSame([true, 1.0], [$this->book->points($user)[1]['discounted'], $this->book->points($user)[1]['paidUnitPrice']]);

        // Changement de date et de magasin du ticket.
        $receipt->setPurchaseDate(new \DateTime('2026-10-05'))->setStore($auchan);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame(['2026-10-05', $auchan], [$this->book->points($user)[0]['date']->format('Y-m-d'), $this->book->points($user)[0]['store']]);

        // Une ligne supprimee, puis le ticket archive: ses prix sortent du releve.
        $receipt->removeLine($lines[2]);
        $this->entityManager->remove($lines[2]);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertCount(2, $this->book->points($user));
        $receipt->archive();
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame([], $this->book->points($user));

        // Un ticket en attente de relecture n'a pas de prix; confirme, il en a; supprime, il n'en a plus.
        $pending = (new CourseReceipt())->setUser($user)->setStore($lidl)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-10-10'))->setTotalAmount(0.95);
        $pending->addLine($this->line($user, 'LAIT 1L', $milk, 0.95));
        $this->entityManager->persist($pending);
        $this->entityManager->flush();
        self::assertSame([], $this->book->points($user));
        $pending->markConfirmed();
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame([['Lait', 'LAIT 1L', 0.95, '2026-10-10']], $this->read($user));
        $this->entityManager->remove($pending);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame([], $this->book->points($user));

        // Une offre saisie entre dans le releve, en sort quand elle est archivee.
        $offer = (new CourseOffer())->setUser($user)->setProduct($milk)->setStore($lidl)->setUnitPrice(0.79)->setUnit('piece')->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+3 days'));
        $this->entityManager->persist($offer);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame(['offer', 0.79], [$this->book->latest($user)['products'][(int) $milk->getId()][(int) $lidl->getId()]['source'], $this->book->latest($user)['products'][(int) $milk->getId()][(int) $lidl->getId()]['unitPrice']]);
        $offer->archive();
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertArrayNotHasKey((int) $milk->getId(), $this->book->latest($user)['products']);

        // Le controle voit un releve abime a la main, et la reparation le refait.
        $this->receipt($user, $lidl, '2026-10-12', [['LAIT 1L', $milk, 1.05]]);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement('UPDATE course_price_observation SET unit_price = 9.99');
        self::assertCount(1, $this->writer->drift());
        self::assertSame(['tickets' => 1, 'offers' => 0], $this->writer->rebuild());
        self::assertSame([], $this->writer->drift());
    }

    public function testMergingProductsOrShopsMovesTheirPrices(): void
    {
        [$user, $category] = $this->fixture('fusion');
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl');
        $twin = $this->store($user, 'LIDL EXEMPLEVILLE', 'Lidl');
        $milk = $this->product($user, 'Lait', $category);
        $double = $this->product($user, 'Lait demi-écrémé', $category);
        $this->receipt($user, $lidl, '2026-10-03', [['LAIT 1L', $milk, 1.00]]);
        $this->receipt($user, $twin, '2026-10-10', [['MILCH 1L', $double, 1.10]]);
        $public = (new CoursePriceObservation())->setUser($user)->setProduct($double)->setStore($twin)->setSource(CoursePriceObservation::SOURCE_PUBLIC)->setOrigin(CoursePriceObservation::ORIGIN_OPEN_PRICES, '42')->setUnitPrice(1.30)->setObservedOn(new \DateTime('2026-10-01'));
        $web = (new CoursePriceObservation())->setUser($user)->setProduct($double)->setStore($twin)->setSource(CoursePriceObservation::SOURCE_WEB)->setUnitPrice(1.15)->setObservedOn(new \DateTime('today'));
        $this->entityManager->persist($public);
        $this->entityManager->persist($web);
        $this->entityManager->flush();
        self::assertCount(1, $this->book->points($user, [$milk]));

        // Fusion des deux fiches: les achats et le prix du web suivent la fiche gardee; la copie des prix publics de
        // l'autre est laissee.
        static::getContainer()->get(CourseProductManager::class)->merge($user, $double, $milk);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame(['LAIT 1L', 'MILCH 1L'], array_column($this->book->points($user, [$milk]), 'label'));
        $sources = array_column($this->entityManager->getConnection()->fetchAllAssociative('SELECT source, product_id FROM course_price_observation ORDER BY source'), 'product_id', 'source');
        self::assertSame(['ticket' => (int) $milk->getId(), 'web' => (int) $milk->getId()], array_map('intval', $sources));

        // Fusion des deux magasins: tous les prix sont dans le magasin garde.
        static::getContainer()->get(CourseStoreManager::class)->merge($user, $twin, $lidl);
        $this->entityManager->flush();
        self::assertSame([], $this->writer->drift());
        self::assertSame([(int) $lidl->getId()], array_keys($this->book->latest($user)['products'][(int) $milk->getId()]));
        self::assertSame(['web', 1.15], [$this->book->latest($user)['products'][(int) $milk->getId()][(int) $lidl->getId()]['source'], $this->book->latest($user)['products'][(int) $milk->getId()][(int) $lidl->getId()]['unitPrice']]);
    }

    public function testEveryScreenReadsTheSameLatestPrice(): void
    {
        [$user, $category] = $this->fixture('memeprix');
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl');
        $milk = $this->product($user, 'Lait', $category)->setPackageQuantity(1)->setContentUnit('l');
        $day = static fn (int $ago): string => (new \DateTimeImmutable('today'))->modify('-' . $ago . ' days')->format('Y-m-d');
        $observe = function (string $source, float $price, string $date, bool $discounted = false) use ($user, $milk, $lidl): CoursePriceObservation {
            $observation = (new CoursePriceObservation())->setUser($user)->setProduct($milk)->setStore($lidl)->setSource($source)->setUnitPrice($price)->setDiscounted($discounted)->setObservedOn(new \DateTime($date));
            $this->entityManager->persist($observation);
            $this->entityManager->flush();

            return $observation;
        };
        $everywhere = function () use ($user, $milk, $lidl): array {
            $catalog = static::getContainer()->get(CourseCatalog::class);
            $catalog->reset();
            $shown = $catalog->entry($user, 'p' . $milk->getPublicId())['byStore'][(int) $lidl->getId()] ?? null;
            $card = static::getContainer()->get(CourseProductPriceAnalyticsService::class)->latestPricesByStore($user, $milk)[$lidl->getPublicId()] ?? null;
            // Le catalogue (et donc la liste de courses) et la fiche du produit disent la meme chose.
            self::assertSame($shown !== null ? [$shown['source'], $shown['unitPrice'], $shown['date']->format('Y-m-d')] : null, $card !== null ? [$card['source'], $card['unitPrice'], $card['date']->format('Y-m-d')] : null);
            // La page du magasin et la page du nom usuel aussi: le meme releve.
            $analytics = static::getContainer()->get(CourseProductPriceAnalyticsService::class);
            $onStorePage = array_values(array_filter($analytics->storeCatalog($user, $lidl), static fn (array $row): bool => $row['product'] === $milk))[0] ?? null;
            $onNamePage = $analytics->catalogue($user, [$milk])['ungrouped'][0]['chains'][0] ?? null;
            foreach ([$onStorePage, $onNamePage] as $other) {
                self::assertSame($shown !== null ? [$shown['source'], $shown['unitPrice'], $shown['date']->format('Y-m-d')] : null, $other !== null ? [$other['source'], $other['unitPrice'], $other['date']->format('Y-m-d')] : null);
            }

            return $shown !== null ? [$shown['source'], $shown['unitPrice']] : [];
        };

        $this->receipt($user, $lidl, $day(20), [['LAIT', $milk, 1.00]]);
        $this->entityManager->flush();
        self::assertSame(['ticket', 1.0], $everywhere());
        // Un releve public plus ancien ne passe pas devant le ticket; le meme jour non plus; plus recent, oui.
        $public = $observe(CoursePriceObservation::SOURCE_PUBLIC, 1.20, $day(30));
        self::assertSame(['ticket', 1.0], $everywhere());
        $public->setObservedOn(new \DateTime($day(20)));
        $this->entityManager->flush();
        self::assertSame(['ticket', 1.0], $everywhere());
        $public->setObservedOn(new \DateTime($day(10)));
        $this->entityManager->flush();
        self::assertSame(['public', 1.2], $everywhere());
        // Un releve public « en promotion » n'est pas un prix normal: il est ecarte.
        $public->setDiscounted(true);
        $this->entityManager->flush();
        self::assertSame(['ticket', 1.0], $everywhere());
        // Le web ne compte que le jour ou il a ete trouve; en attente ou refuse, il ne compte pas.
        $web = $observe(CoursePriceObservation::SOURCE_WEB, 1.05, $day(1));
        self::assertSame(['ticket', 1.0], $everywhere());
        $web->setObservedOn(new \DateTime($day(0)));
        $this->entityManager->flush();
        self::assertSame(['web', 1.05], $everywhere());
        foreach ([CoursePriceObservation::SOURCE_WEB_WAITING, CoursePriceObservation::SOURCE_WEB_REFUSED, CoursePriceObservation::SOURCE_WEB_NONE] as $notCounted) {
            $web->setSource($notCounted);
            $this->entityManager->flush();
            self::assertSame(['ticket', 1.0], $everywhere());
        }
        // Le meme jour, il passe devant un ticket; le lendemain, le ticket revient.
        $this->receipt($user, $lidl, $day(0), [['LAIT', $milk, 1.08]]);
        $web->setSource(CoursePriceObservation::SOURCE_WEB);
        $this->entityManager->flush();
        self::assertSame(['web', 1.05], $everywhere());
        $web->setObservedOn(new \DateTime($day(1)));
        $this->entityManager->flush();
        self::assertSame(['ticket', 1.08], $everywhere());
        // Une offre valable aujourd'hui passe devant tout; a venir ou finie, elle ne compte pas.
        $offer = (new CourseOffer())->setUser($user)->setProduct($milk)->setStore($lidl)->setUnitPrice(0.85)->setUnit('piece')->setStartsOn(new \DateTime($day(1)))->setEndsOn(new \DateTime($day(-2)));
        $this->entityManager->persist($offer);
        $this->entityManager->flush();
        self::assertSame(['offer', 0.85], $everywhere());
        // De plusieurs offres valables le meme jour, la moins chere compte, quel que soit l'ordre de saisie.
        $more = [];
        foreach ([0.95, 0.80, 0.90] as $price) {
            $more[] = $other = (new CourseOffer())->setUser($user)->setProduct($milk)->setStore($lidl)->setUnitPrice($price)->setUnit('piece')->setStartsOn(new \DateTime($day(1)))->setEndsOn(new \DateTime($day(-9)));
            $this->entityManager->persist($other);
        }
        $this->entityManager->flush();
        self::assertSame(['offer', 0.8], $everywhere());
        // Un bidon de 2 l a 1,50 € revient moins cher au litre que la brique d'un litre a 0,80 €.
        $more[0]->setUnitPrice(1.5)->setContent(2, 'l', 1);
        $this->entityManager->flush();
        self::assertSame(['offer', 1.5], $everywhere());
        foreach ($more as $other) {
            $other->archive();
        }
        $this->entityManager->flush();
        self::assertSame(['offer', 0.85], $everywhere());
        $offer->setStartsOn(new \DateTime($day(-1)));
        $this->entityManager->flush();
        self::assertSame(['ticket', 1.08], $everywhere());
        $offer->setStartsOn(new \DateTime($day(9)))->setEndsOn(new \DateTime($day(4)));
        $this->entityManager->flush();
        self::assertSame(['ticket', 1.08], $everywhere());
        self::assertNotNull($web->getId());

        // Corriger la contenance de la fiche corrige aussitot le prix au litre, sans rien reecrire dans le releve.
        self::assertSame(1.08, $this->book->latest($user, [$milk])['products'][(int) $milk->getId()][(int) $lidl->getId()]['referencePrice']);
        $milk->setPackageQuantity(2);
        $this->entityManager->flush();
        self::assertSame(0.54, $this->book->latest($user, [$milk])['products'][(int) $milk->getId()][(int) $lidl->getId()]['referencePrice']);
        self::assertSame([], $this->writer->drift());
    }

    /**
     * La page d'un magasin ne compare « ailleurs » que dans la meme unite (au kilo
     * d'abord, sinon a unite de vente egale, sinon rien, sans jamais meler les deux pour choisir le moins
     * cher), et le panier type se chiffre au dernier prix du releve, pas au dernier ticket.
     */
    public function testTheStorePageComparesInOneUnitOnlyAndTheBasketUsesTheLatestPrices(): void
    {
        [$user, $category] = $this->fixture('memeunite');
        $lidl = $this->store($user, 'Lidl Exempleville', 'Lidl');
        $kaufland = $this->store($user, 'Kaufland Exempelstadt', 'Kaufland');
        $auchan = $this->store($user, 'Auchan Exempleville', 'Auchan');
        $rice = $this->product($user, 'Riz', $category);
        $apples = $this->product($user, 'Pommes', $category);
        $day = static fn (int $ago): string => (new \DateTimeImmutable('today'))->modify('-' . $ago . ' days')->format('Y-m-d');
        // Le riz: 500 g chez Lidl (2,00 € le kilo), sans contenance lisible chez Kaufland, 1 kg chez Auchan.
        $this->receipt($user, $lidl, $day(12), [['RIZ 500G', $rice, 1.00], ['POMMES', $apples, 0.60]]);
        $this->receipt($user, $kaufland, $day(11), [['RIZ', $rice, 1.50]]);
        $this->receipt($user, $auchan, $day(10), [['RIZ 1KG', $rice, 1.80]]);
        // Depuis, le riz a ete vu en rayon a 1,40 € chez Kaufland; les pommes, au kilo chez Auchan.
        foreach ([[$rice, $kaufland, 1.40, CourseProduct::UNIT_PIECE], [$apples, $auchan, 2.50, CourseProduct::UNIT_KG]] as [$product, $store, $price, $unit]) {
            $this->entityManager->persist((new CoursePriceObservation())->setUser($user)->setProduct($product)->setStore($store)->setSource(CoursePriceObservation::SOURCE_SHELF)->setUnitPrice($price)->setUnit($unit)->setObservedOn(new \DateTime($day(2))));
        }
        $this->entityManager->flush();
        $analytics = static::getContainer()->get(CourseProductPriceAnalyticsService::class);
        $page = function (CourseStore $store) use ($analytics, $user): array {
            $rows = [];
            foreach ($analytics->storeCatalog($user, $store) as $row) {
                $rows[$row['name']] = [$row['source'], $row['unitPrice'], $row['purchases'], $row['elsewhere'] !== null ? [$row['elsewhere']['storeName'], $row['elsewhere']['price'], $row['elsewhere']['unit'], $row['elsewhere']['percent']] : null];
            }

            return $rows;
        };

        // Chez Lidl: le riz se compare au kilo, donc avec Auchan (1,80 € le kilo), jamais avec les 1,40 € la
        // piece de Kaufland. Les pommes, a la piece ici et au kilo ailleurs: rien.
        self::assertSame(['Pommes' => ['ticket', 0.6, 1, null], 'Riz' => ['ticket', 1.0, 1, ['Auchan Exempleville', 1.8, 'kg', 11.1]]], $page($lidl));
        // Chez Kaufland: pas de prix au kilo, la comparaison se fait a la piece; le prix vu en rayon est le dernier.
        self::assertSame(['Riz' => ['shelf', 1.4, 1, ['Lidl Exempleville', 1.0, 'piece', 40.0]]], $page($kaufland));
        // Chez Auchan: les pommes n'y ont jamais ete achetees, leur prix vu en rayon y figure quand meme.
        self::assertSame(['Pommes' => ['shelf', 2.5, 0, null], 'Riz' => ['ticket', 1.8, 1, ['Lidl Exempleville', 2.0, 'kg', -10.0]]], $page($auchan));

        // Le panier type: le riz seul (les pommes ne sont a la piece que dans un magasin), au dernier prix connu. 500 g
        // et 1 kg comptent pour 500 g; Kaufland, au contenu inconnu, ne s'y compare pas.
        $basket = $analytics->basketByStore($user);
        self::assertEquals(['Lidl Exempleville' => 1.0, 'Auchan Exempleville' => 0.9], array_column($basket['stores'], 'total', 'storeName'));
        self::assertSame(['Riz'], array_column($basket['products'], 'name'));
    }

    /**
     * @return list<array{0: string, 1: string, 2: float, 3: string}> produit, libelle, prix et date de chaque achat du releve
     */
    private function read(User $user): array
    {
        return array_map(fn (array $point): array => [$this->encryption->decrypt($point['product']->getEncryptedName()), $point['label'], $point['unitPrice'], $point['date']->format('Y-m-d')], $this->book->points($user));
    }

    /** @return array{0: User, 1: CourseCategory} */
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
        $category = Readable::one(static::getContainer()->get(CourseCategoryRepository::class), 'name', 'Épicerie salée', ['user' => $user]);
        self::assertNotNull($category);

        return [$user, $category];
    }

    private function store(User $user, string $name, string $chain): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain($chain)->setCountry('FR');
        $this->entityManager->persist($store);

        return $store;
    }

    private function product(User $user, string $name, CourseCategory $category): CourseProduct
    {
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->entityManager->persist($product);

        return $product;
    }

    private function line(User $user, string $label, ?CourseProduct $product, float $amount): CourseReceiptLine
    {
        return (new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($this->encryption->encrypt($label) ?? '')->setProduct($product)->setCategory($product?->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($amount)->setLineTotal($amount)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
    }

    /** @param list<array{0: string, 1: ?CourseProduct, 2: float}> $lines */
    private function receipt(User $user, CourseStore $store, string $date, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $product, $amount]) {
            $receipt->addLine($this->line($user, $label, $product, $amount));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);

        return $receipt;
    }
}
