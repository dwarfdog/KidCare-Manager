<?php

namespace App\Tests\Functional;

use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Les deux prix de chaque ligne de la liste, dans l'etat JSON de l'ecran: celui de l'article tel que vendu et le meme
 * ramene a l'unite de mesure, avec l'article concerne et ce qui rend un prix ancien, promotionnel ou impossible a
 * ramener.
 *
 * Tout est invente.
 */
final class CourseShopListPricesTest extends WebTestCase
{
    /**
     * La copie de l'appareil porte aussi les prix d'apres la fin de l'offre: ceux que le serveur comptera ce jour-la.
     */
    public function testThePricesOfTheDayAfterAnOfferComeWithTheListAndThePriceBook(): void
    {
        [$client, $manager, $fixture] = $this->list();
        $lidl = $fixture->stores['Lidl']->getPublicId();
        $after = (new \DateTimeImmutable('+4 days'))->format('Y-m-d');
        $state = $this->state($client, $fixture);
        $milk = array_column($state['items'], null, 'name')['Lait demi-écrémé'];
        self::assertSame([4.74, 'offer'], [$milk['prices'][$lidl]['total'], $milk['prices'][$lidl]['src']]);
        self::assertSame([[$after, 5.7, 'ticket']], array_map(static fn (array $later): array => [$later['from'], $later['prices'][$lidl]['total'], $later['prices'][$lidl]['src']], $milk['later']));
        self::assertArrayNotHasKey('later', array_column($state['items'], null, 'name')['Beurre doux']);

        $client->request('GET', '/courses/shop/price-book');
        $entry = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['entries'][$milk['key']];
        self::assertSame([[$after, 0.95]], array_map(static fn (array $later): array => [$later['from'], $later['prices'][$lidl]['total']], $entry['later']));
        self::assertSame(0.79, $entry['prices'][$lidl]['total']);

        // Le jour venu, le serveur compte exactement ces prix-la.
        $manager->getConnection()->executeStatement("UPDATE course_price_observation SET observed_on = ?, valid_until = ? WHERE source = 'offer'", [(new \DateTimeImmutable('-9 days'))->format('Y-m-d'), (new \DateTimeImmutable('yesterday'))->format('Y-m-d')]);
        $then = array_column($this->state($client, $fixture)['items'], null, 'name')['Lait demi-écrémé'];
        self::assertSame($milk['later'][0]['prices'], $then['prices']);
        self::assertArrayNotHasKey('later', $then);
    }

    /**
     * Deux offres valables le meme jour: la moins chere compte, puis l'autre quand elle finit; l'appareil recoit la
     * meme suite.
     */
    public function testTheCheapestOfferCountsThenTheNextOne(): void
    {
        [$client, $manager, $fixture] = $this->list();
        $lidl = $fixture->stores['Lidl']->getPublicId();
        $known = $manager->getRepository(CourseOffer::class)->findOneBy([]) ?? throw new \LogicException('Offre absente.');
        $manager->persist((new CourseOffer())->setUser($known->getUser())->setProduct($known->getProduct())->setStore($known->getStore())->setUnitPrice(0.89)->setUnit($known->getUnit())->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+6 days')));
        $manager->flush();
        $day = static fn (string $when): string => (new \DateTimeImmutable($when))->format('Y-m-d');
        $milk = array_column($this->state($client, $fixture)['items'], null, 'name')['Lait demi-écrémé'];
        self::assertSame([4.74, 'offer'], [$milk['prices'][$lidl]['total'], $milk['prices'][$lidl]['src']]);
        self::assertSame([[$day('+4 days'), 5.34, 'offer'], [$day('+7 days'), 5.7, 'ticket']], array_map(static fn (array $later): array => [$later['from'], $later['prices'][$lidl]['total'], $later['prices'][$lidl]['src']], $milk['later']));
        $client->request('GET', '/courses/shop/price-book');
        $entry = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['entries'][$milk['key']];
        self::assertSame([0.79, 0.89, 0.95], [$entry['prices'][$lidl]['total'], ...array_map(static fn (array $later): float => $later['prices'][$lidl]['total'], $entry['later'])]);
    }

    /**
     * Une offre deja saisie qui commence plus tard: la copie de l'appareil porte ses prix, dans la liste et dans le
     * releve.
     */
    public function testAnOfferThatStartsLaterComesWithTheListAndThePriceBook(): void
    {
        [$client, $manager, $fixture] = $this->list();
        $lidl = $fixture->stores['Lidl']->getPublicId();
        $day = static fn (string $when): string => (new \DateTimeImmutable($when))->format('Y-m-d');
        $offer = static fn (CourseProduct $product, string $from, string $until, float $price): CourseOffer => (new CourseOffer())->setUser($product->getUser() ?? throw new \LogicException())->setProduct($product)->setStore($fixture->stores['Lidl'])->setUnitPrice($price)->setUnit('piece')->setStartsOn(new \DateTime($from))->setEndsOn(new \DateTime($until));
        // Un article jamais achete: la fiche n'a aucun prix avant l'offre, et n'en a plus apres.
        $rice = (new CourseProductGroup())->setUser($fixture->articles['butter']->getUser() ?? throw new \LogicException())->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Riz'))->setCompare('kg');
        $bag = (new CourseProduct())->setUser($rice->getUser() ?? throw new \LogicException())->setEncryptedName($rice->getEncryptedName())->setCategory($fixture->articles['butter']->getCategory())->setGroup($rice)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setPackageQuantity(1)->setContentUnit('kg');
        foreach ([$rice, $bag, $offer($fixture->articles['butter'], '+2 days', '+5 days', 0.5), $offer($bag, '+1 day', '+2 days', 1.2)] as $row) {
            $manager->persist($row);
        }
        $manager->flush();
        $state = $this->state($client, $fixture);
        $butter = array_column($state['items'], null, 'name')['Beurre doux'];
        self::assertSame([$day('+2 days'), $day('+6 days')], array_column($butter['later'], 'from'));
        self::assertSame(['offer', 0.5], [$butter['later'][0]['prices'][$lidl]['src'], $butter['later'][0]['prices'][$lidl]['unitPrice']]);
        // Apres l'offre: les prix d'aujourd'hui.
        self::assertSame([$butter['prices'], $butter['best']], [$butter['later'][1]['prices'], $butter['later'][1]['best']]);
        // Le lait ne porte que le jour ou ses propres prix changent, pas ceux des offres des autres.
        self::assertSame([$day('+4 days')], array_column(array_column($state['items'], null, 'name')['Lait demi-écrémé']['later'], 'from'));

        $client->request('GET', '/courses/shop/price-book');
        $entries = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['entries'];
        self::assertSame([$day('+2 days'), $day('+6 days')], array_column($entries[$butter['key']]['later'], 'from'));
        $new = $entries['g' . $rice->getPublicId()];
        self::assertSame([[], null], [$new['prices'], $new['best']]);
        self::assertSame([[$day('+1 day'), [1.2]], [$day('+3 days'), []]], array_map(static fn (array $later): array => [$later['from'], array_column($later['prices'], 'unitPrice')], $new['later']));
    }

    /** Beaucoup d'offres: chaque fiche ne porte que les jours ou ses prix changent, pas la fin de toutes les autres. */
    public function testThePriceBookDoesNotGrowWithTheOffersOfTheOtherCards(): void
    {
        [$client, $manager, $fixture] = $this->list();
        foreach (['combino', 'eggs6', 'pate', 'flour', 'coffee', 'butter'] as $index => $name) {
            $product = $fixture->articles[$name];
            $manager->persist((new CourseOffer())->setUser($product->getUser() ?? throw new \LogicException())->setProduct($product)->setStore($fixture->stores['Lidl'])->setUnitPrice(0.3)->setUnit('piece')->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+' . ($index + 5) . ' days')));
        }
        $manager->flush();
        $client->request('GET', '/courses/shop/price-book');
        $entries = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['entries'];
        $counts = array_map(static fn (array $entry): int => count($entry['later'] ?? []), $entries);
        self::assertSame(7, array_sum($counts));
        self::assertSame(1, max($counts));
    }

    /**
     * Un prix trop ancien ici, un prix recent dans un autre magasin de la meme enseigne: le recent est compte, et dit.
     */
    public function testARecentPriceOfTheSameChainReplacesOneTooOldAndIsNamed(): void
    {
        [$client, , $fixture] = $this->list();
        $receipt = function (string $name, string $chain, string $when, float $price) use ($fixture): string {
            // Relus a chaque fois: une requete de l'ecran change de gestionnaire d'entites.
            $manager = static::getContainer()->get(EntityManagerInterface::class);
            $user = $manager->getRepository(User::class)->findOneBy(['username' => 'prix']);
            $flour = $manager->getRepository(CourseProduct::class)->findOneBy(['publicId' => $fixture->articles['flour']->getPublicId()]);
            $encryption = static::getContainer()->get(BankEncryptionService::class);
            self::assertNotNull($user);
            self::assertNotNull($flour);
            $store = (new CourseStore())->setUser($user)->setEncryptedName((string) $encryption->encrypt($name))->setChain($chain)->setCountry('FR');
            $manager->persist($store);
            $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($when))->setTotalAmount($price);
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel((string) $encryption->encrypt('FARINE T55'))->setProduct($flour)->setCategory($flour->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
            $receipt->markConfirmed();
            $manager->persist($receipt);
            $manager->flush();

            return $store->getPublicId();
        };
        $lidl = $fixture->stores['Lidl']->getPublicId();
        $line = fn (): array => array_column($this->state($client, $fixture)['items'], null, 'name')['Farine'];

        // Une autre enseigne, et un prix trop ancien de la meme enseigne: rien n'est repris.
        $receipt('Norma Exempleville', 'Norma', '-5 days', 0.70);
        $receipt('Lidl Vieilleville', 'Lidl', '-380 days', 0.60);
        self::assertSame([false, 0.65, null], [isset($line()['prices'][$lidl]), $line()['olds'][$lidl]['unitPrice'], $line()['olds'][$lidl]['borrowed']]);

        $sister = $receipt('Lidl Autreville', 'Lidl', '-20 days', 0.72);
        $flourLine = $line();
        self::assertSame([0.72, 'Lidl Autreville', false], [$flourLine['prices'][$lidl]['total'], $flourLine['prices'][$lidl]['borrowed'], $flourLine['prices'][$lidl]['old']]);
        self::assertNull($flourLine['prices'][$sister]['borrowed']);
        self::assertArrayNotHasKey($lidl, $flourLine['olds']);
        // Le beurre a son propre prix recent chez Lidl: rien n'est repris.
        self::assertNull(array_column($this->state($client, $fixture)['items'], null, 'name')['Beurre doux']['prices'][$lidl]['borrowed']);
    }

    /** @return array{0: KernelBrowser, 1: EntityManagerInterface, 2: ShopListFixture} */
    private function list(): array
    {
        $client = static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $schema = new SchemaTool($manager);
        $schema->dropSchema($manager->getMetadataFactory()->getAllMetadata());
        $schema->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $user = (new User())->setUsername('prix')->setPassword('test-password')->setEmail('prix@example.test')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $fixture = new ShopListFixture($manager, static::getContainer()->get(BankEncryptionService::class), static::getContainer()->get(CourseCategorySeeder::class), $user);
        $client->loginUser($user);

        return [$client, $manager, $fixture];
    }

    /** @return array<string, mixed> */
    private function state(KernelBrowser $client, ShopListFixture $fixture): array
    {
        $client->request('GET', '/courses/shop/lists/' . $fixture->list->getPublicId() . '/state');
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testEveryLineCarriesTheArticlePriceAndTheMeasurePrice(): void
    {
        [$client, , $fixture] = $this->list();
        $lidl = $fixture->stores['Lidl']->getPublicId();
        $auchan = $fixture->stores['Auchan']->getPublicId();

        $state = $this->state($client, $fixture);
        self::assertSame((new \DateTimeImmutable())->format('d/m/Y'), $state['list']['created']);
        $lines = [];
        foreach ($state['items'] as $item) {
            $lines[$item['name'] . ($item['article'] !== null ? ' choisi' : '') . ($item['name'] === 'Pommes' ? ' ' . $item['unit'] : '')] = $item;
        }
        self::assertCount(11, $lines);
        $two = static fn (array $price): array => [$price['sold'], $price['unitText'], $price['article'], $price['total']];

        // Sans article choisi: le moins cher de chaque magasin, nomme. 2 x 0,89 € chez Lidl.
        self::assertSame(['0,89 €', '1,78 € / kg', 'Combino · 500 g', 1.78], $two($lines['Coquillettes']['prices'][$lidl]));
        self::assertSame(['2,10 €', '2,10 € / kg', 'Panzani · 1 kg', 4.2], $two($lines['Coquillettes']['prices'][$auchan]));
        // « Le moins cher » se dit a partir de deux articles aux prix comparables dans ce magasin: deux chez Lidl, un seul
        // chez Auchan ou une fois l'article choisi. La copie de l'appareil le dit de meme.
        self::assertSame([true, false, false, false], [$lines['Coquillettes']['prices'][$lidl]['cheapest'], $lines['Coquillettes']['prices'][$auchan]['cheapest'], $lines['Coquillettes choisi']['prices'][$lidl]['cheapest'], $lines['Lait demi-écrémé']['prices'][$lidl]['cheapest']]);
        $client->request('GET', '/courses/shop/price-book');
        $entries = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['entries'];
        self::assertSame([true, false], [$entries[$lines['Coquillettes']['key']]['prices'][$lidl]['cheapest'], $entries[$lines['Coquillettes']['key']]['prices'][$auchan]['cheapest']]);
        // Article choisi: ses prix a lui, meme la ou un autre article est moins cher.
        self::assertSame(['2,30 €', '2,30 € / kg', 'Panzani · 1 kg', 2.3], $two($lines['Coquillettes choisi']['prices'][$lidl]));
        self::assertSame($fixture->articles['panzani']->getPublicId(), $lines['Coquillettes choisi']['prices'][$lidl]['articleId']);
        // A l'unite comptee, le nombre d'unites tient lieu de contenu.
        self::assertSame(['1,80 €', '0,30 € / œuf', 'Ferme Test · 6 œufs', 1.8], $two($lines['Œufs']['prices'][$lidl]));

        // Contenu inconnu: le prix de l'article reste, le prix ramene n'est pas invente, et la raison est dite.
        $pate = $lines['Pâté de campagne']['prices'][$lidl];
        self::assertSame(['1,35 €', null, 'Maison Test', 1.35], $two($pate));
        self::assertSame('Prix / kg inconnu : contenu de l\'article à compléter', $pate['unitNote']);
        self::assertFalse($pate['comparable']);

        // Promotion en cours: c'est elle qui compte. Remise passee: le prix normal compte, le prix paye est rappele.
        $milk = $lines['Lait demi-écrémé']['prices'][$lidl];
        self::assertSame(['0,79 €', '0,79 € / l', 'Milbona · 1 l', 4.74], $two($milk));
        // La consigne est a cote: ni dans le total, ni dans le prix ramene; aucune pour un article qui n'en a pas.
        self::assertSame([0.25, 0.1, null], [$milk['deposit'], $lines['Beurre doux']['prices'][$lidl]['deposit'], $lines['Coquillettes']['prices'][$lidl]['deposit']]);
        self::assertSame('Promotion jusqu\'au ' . (new \DateTimeImmutable('+3 days'))->format('d/m/Y'), $milk['promo']);
        $butter = $lines['Beurre doux']['prices'][$lidl];
        // 500 g, soit deux plaquettes de 250 g a 2,40 €.
        self::assertSame(['2,40 €', '9,60 € / kg', 'Présage · 250 g', 4.8], $two($butter));
        self::assertStringContainsString('payé 1,80 €', $butter['promo']);

        // Prix ancien: montre avec ses deux prix, jamais compte.
        self::assertSame([], $lines['Farine']['prices']);
        self::assertSame(['0,65 €', '0,65 € / kg', true], [$lines['Farine']['olds'][$lidl]['sold'], $lines['Farine']['olds'][$lidl]['unitText'], $lines['Farine']['olds'][$lidl]['old']]);

        // Vendu au poids: 1,5 kg se chiffre; trois pommes, non, mais le prix connu et la raison sont rendus.
        self::assertSame([3.74, true], [$lines['Pommes kg']['prices'][$lidl]['total'], $lines['Pommes kg']['prices'][$lidl]['weighed']]);
        self::assertSame([], $lines['Pommes piece']['prices']);
        self::assertSame(['2,49 € / kg', null], [$lines['Pommes piece']['uncosted'][$lidl]['unitText'], $lines['Pommes piece']['uncosted'][$lidl]['total']]);
        self::assertStringContainsString('vendu au poids', $lines['Pommes piece']['uncosted'][$lidl]['reason']);

        // Texte libre: aucun prix, nulle part. Le total d'un magasin est la somme des lignes montrees.
        self::assertSame([true, [], []], [$lines['Bougies d\'anniversaire']['free'], $lines['Bougies d\'anniversaire']['prices'], $lines['Bougies d\'anniversaire']['uncosted']]);
        $sum = 0.0;
        foreach ($state['items'] as $item) {
            $sum += $item['prices'][$lidl]['total'] ?? 0.0;
        }
        self::assertEqualsWithDelta(array_column($state['single'], 'total', 'id')[$lidl], $sum, 0.001);

        // Un poids voulu, vendu en paquets de 250 g a 2,40 €: des paquets entiers, au-dessus. Le prix au kilo ne bouge
        // pas.
        $total = function (string $name, float $quantity, string $unit) use ($client, $fixture, $lines, $lidl): array {
            $client->request('GET', '/courses');
            $token = json_decode($client->getCrawler()->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
            $client->request('POST', '/courses/shop/lists/' . $fixture->list->getPublicId() . '/items/' . $lines[$name]['id'], server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: json_encode(['quantity' => $quantity, 'unit' => $unit], JSON_THROW_ON_ERROR));
            self::assertResponseIsSuccessful();
            $price = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], null, 'id')[$lines[$name]['id']]['prices'][$lidl];

            return [$price['total'], $price['unitText']];
        };
        self::assertSame([4.8, '9,60 € / kg'], $total('Beurre doux', 300, 'g'));
        self::assertSame([2.4, '9,60 € / kg'], $total('Beurre doux', 100, 'g'));
        self::assertSame([7.2, '9,60 € / kg'], $total('Beurre doux', 0.75, 'kg'));
        self::assertSame([7.2, '9,60 € / kg'], $total('Beurre doux', 0.751 - 0.001, 'kg'));
        self::assertSame([9.6, '9,60 € / kg'], $total('Beurre doux', 0.751, 'kg'));
        // Vendu au poids: toujours en proportion.
        self::assertSame([0.75, '2,49 € / kg'], $total('Pommes kg', 300, 'g'));
        // 350 g a 1,90 € le kilo font 66,5 centimes: un demi-centime compte pour un centime entier.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $apples = $manager->find(CourseProduct::class, $fixture->articles['apples']->getId());
        $manager->persist((new CourseOffer())->setUser($apples->getUser())->setProduct($apples)->setStore($manager->find(CourseStore::class, $fixture->stores['Lidl']->getId()))->setUnitPrice(1.90)->setUnit(CourseProduct::UNIT_KG)->setStartsOn(new \DateTime('today'))->setEndsOn(new \DateTime('+3 days')));
        $manager->flush();
        self::assertSame([0.67, '1,90 € / kg'], $total('Pommes kg', 350, 'g'));
    }
}
