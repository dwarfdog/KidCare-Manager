<?php

namespace App\Tests\Functional;

use App\Entity\CoursePriceObservation;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseDeals;
use App\Tests\Support\DealsFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** « Bonnes affaires »: offres et prix les plus bas des types habituels, tels que la page les recoit. */
final class CourseDealsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private DealsFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = (new User())->setUsername('affaires')->setPassword('test-password')->setEmail('affaires@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->flush();
        $this->fixture = new DealsFixture($this->manager, static::getContainer()->get(BankEncryptionService::class), static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        $this->client->loginUser($this->user);
    }

    public function testThePageCarriesOffersAndLowestPrices(): void
    {
        $crawler = $this->client->request('GET', '/courses');
        self::assertResponseIsSuccessful();
        $deals = json_decode($crawler->filter('#course-shop-config')->text(null, false), true, 512, JSON_THROW_ON_ERROR)['deals'];
        self::assertSame(30, $deals['recent']);
        $rows = array_column($deals['rows'], null, 'key');
        // Ni la moutarde (contenu inconnu), ni le sirop (un seul jour d'achat), ni les biscuits (magasin hors
        // habitudes, offre finie).
        self::assertEqualsCanonicalizing(array_map($this->key(...), ['Comté', 'Jus d\'orange', 'Lessive', 'Miel']), array_keys($rows));

        $comte = $rows[$this->key('Comté')];
        self::assertSame('votre dernier prix payé : 10,50 € / kg (Super U, ' . $this->day(-12, 'd/m/Y') . ')', $comte['last']);
        self::assertCount(1, $comte['deals']);
        self::assertSame(['8,90 € / kg au lieu de 10,50 € / kg (-15 %)', 'Auchan Exempleville', 'Juraflore · 500 g', 'autre marque que d\'habitude', 'pour 2 achetés', $this->day(-1), $this->day(5)], array_map(static fn (string $field): mixed => $comte['deals'][0][$field], ['saving', 'store', 'article', 'other', 'note', 'from', 'to']));

        // « Ajouter » vise l'article de l'affaire.
        self::assertSame(['article' => $this->fixture->articles['juraflore']->getPublicId(), 'unit' => 'piece'], $comte['deals'][0]['add']);

        $juice = $rows[$this->key('Jus d\'orange')];
        self::assertSame(['offer', '1,80 € / l au lieu de 2,00 € / l (-10 %)', ''], [$juice['deals'][0]['kind'], $juice['deals'][0]['saving'], $juice['deals'][0]['other']]);
        // De quoi dire « reste moins cher chez … »: les derniers prix connus dans les magasins d'habitude.
        self::assertContains('1,20 € / l', array_column($juice['prices'], 'text'));

        $soap = $rows[$this->key('Lessive')]['deals'];
        self::assertCount(1, $soap);
        self::assertSame(['record', '3,30 € / l au lieu de 4,20 € / l (-21 %)', 'shelf', $this->day(-5)], [$soap[0]['kind'], $soap[0]['saving'], $soap[0]['source'], $soap[0]['day']]);
        self::assertSame($this->fixture->articles['skip']->getPublicId(), $soap[0]['add']['article']);

        $honey = $rows[$this->key('Miel')];
        self::assertStringEndsWith('), prix normal : vous l\'aviez eu en promotion', $honey['last']);
        self::assertSame(['10,00 € / kg au lieu de 12,00 € / kg (-17 %)', $this->day(2)], [$honey['deals'][0]['saving'], $honey['deals'][0]['from']]);
    }

    public function testOnlyRecentPricesAndAcceptedWebPricesOfTheDayCount(): void
    {
        // Du web pour le miel, pas encore accepte: rien. Un releve public tres bas: rien non plus.
        $this->fixture->shelf('miel', 'Auchan', 60, 6.2);
        $this->fixture->observation('miel', 'Auchan', 0, 4.0, CoursePriceObservation::SOURCE_WEB_WAITING);
        $this->fixture->observation('miel', 'Super U', 1, 3.0, CoursePriceObservation::SOURCE_PUBLIC);
        self::assertSame(['offer'], $this->kinds('Miel'));
        // Accepte, mais trouve hier: il ne compte plus.
        $this->fixture->observation('miel', 'Auchan', 1, 4.0, CoursePriceObservation::SOURCE_WEB);
        self::assertSame(['offer'], $this->kinds('Miel'));
        $this->fixture->observation('miel', 'Auchan', 0, 4.0, CoursePriceObservation::SOURCE_WEB);
        self::assertSame(['offer', 'record'], $this->kinds('Miel'));
        // Un prix bas vu il y a plus de 30 jours n'est pas une affaire d'aujourd'hui.
        $this->fixture->shelf('andros', 'Auchan', 60, 1.0);
        self::assertSame(['offer'], $this->kinds('Jus d\'orange'));
    }

    /** @return list<string> */
    private function kinds(string $type): array
    {
        $this->manager->flush();
        static::getContainer()->get(CourseCatalog::class)->reset();
        $rows = array_column(static::getContainer()->get(CourseDeals::class)->forUser($this->user)['rows'], 'deals', 'key');

        return array_column($rows[$this->key($type)] ?? [], 'kind');
    }

    private function key(string $type): string
    {
        return 'g' . $this->fixture->types[$type]->getPublicId();
    }

    private function day(int $in, string $format = 'Y-m-d'): string
    {
        return (new \DateTimeImmutable('today'))->modify(sprintf('%+d days', $in))->format($format);
    }
}
