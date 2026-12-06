<?php

namespace App\Tests\Functional;

use App\Entity\CareTemplate;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Service\CareManager;
use App\Service\MonthlyPaymentCalculator;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ecrans de la partie Nounou: ils s'affichent tous, portent les memes rubriques (barre laterale), et la liste des
 * paiements dit ce qui reste a payer.
 */
final class KidCareNavigationTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testEveryNannyScreenRendersWithTheSameTabs(): void
    {
        [$user, $anne, $paul] = $this->fixture();
        $this->client->loginUser($user);
        $paymentId = $this->entityManager->getRepository(\App\Entity\MonthlyPayment::class)->findOneBy(['user' => $user])->getPublicId();

        $pages = [
            '/care/planning', '/care/planning/' . $paul->getPublicId(), '/monthly-payment', '/monthly-payment/show/' . $paymentId,
            '/nanny', '/nanny/new', '/nanny/' . $anne->getPublicId() . '/edit', '/nanny/' . $anne->getPublicId() . '/rate/new',
            '/care-template', '/care-template/new', '/care/absences/' . $anne->getPublicId(), '/nanny/' . $anne->getPublicId() . '/documents',
            '/care/calendar/' . $anne->getPublicId(), '/reports/kidcare',
        ];
        foreach ($pages as $page) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            // Les rubriques sont dans la barre laterale, sous l'espace ouvert.
            $sidebar = $crawler->filter('nav[aria-label="Navigation principale"]');
            self::assertCount(1, $sidebar, $page . ' porte la barre laterale.');
            self::assertStringContainsString('Nounou', $sidebar->filter('a.app-nav-space.is-active')->text(), $page . ' appartient a l\'espace Nounou.');
            self::assertSame(['Planning', 'Paiements', 'Nounous', 'Modèles'], array_slice($sidebar->filter('a.app-nav-item .app-nav-label')->each(static fn ($a): string => trim($a->text())), 0, 4));
        }
    }

    public function testThePlanningOpensTheLastNannyAndOffersToSwitch(): void
    {
        [$user, $anne, $paul] = $this->fixture();
        $this->client->loginUser($user);

        // Sans nounou memorisee: la premiere par ordre alphabetique.
        $crawler = $this->client->request('GET', '/care/planning');
        self::assertSame('Anne Durand', $crawler->filter('select[aria-label="Changer de nounou"] option[selected]')->text());
        self::assertCount(2, $crawler->filter('select[aria-label="Changer de nounou"] option'));

        // Apres avoir ouvert un ecran de Paul, le planning et les outils le suivent.
        $this->client->request('GET', '/care/absences/' . $paul->getPublicId());
        $crawler = $this->client->request('GET', '/care/planning');
        self::assertSame('Paul Martin', $crawler->filter('select[aria-label="Changer de nounou"] option[selected]')->text());
        self::assertStringContainsString('/nanny/' . $paul->getPublicId() . '/documents', $crawler->filter('nav[aria-label="Navigation principale"]')->html());
    }

    public function testThePaymentListSaysWhatIsLeftToPayAndHidesNothing(): void
    {
        [$user] = $this->fixture();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/monthly-payment');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 mois terminé à solder', $crawler->filter('body')->text());
        self::assertStringContainsString('8,00', $crawler->filter('body')->text(), 'Deux heures a 4,00.');
        self::assertCount(1, $crawler->filter('tbody tr'));

        $crawler = $this->client->request('GET', '/monthly-payment?status=paid');
        self::assertCount(0, $crawler->filter('tbody tr'));
        self::assertStringContainsString('Aucun paiement pour ces filtres', $crawler->filter('body')->text());
    }

    public function testAnArchivedTemplateIsNoLongerListed(): void
    {
        [$user, $anne] = $this->fixture();
        $kept = (new CareTemplate())->setUser($user)->setNanny($anne)->setName('Semaine courte');
        $archived = (new CareTemplate())->setUser($user)->setNanny($anne)->setName('Ancien rythme');
        $archived->archive();
        $this->entityManager->persist($kept);
        $this->entityManager->persist($archived);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/care-template');
        self::assertStringContainsString('Semaine courte', $crawler->filter('body')->text());
        self::assertStringNotContainsString('Ancien rythme', $crawler->filter('body')->text());
    }

    /** @return array{User, Nanny, Nanny} */
    private function fixture(): array
    {
        $container = static::getContainer();
        $user = (new User())->setUsername('famille')->setPassword('test-password')->setEmail('famille@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $anne = (new Nanny())->setFirstname('Anne')->setLastname('Durand');
        $paul = (new Nanny())->setFirstname('Paul')->setLastname('Martin');
        foreach ([$anne, $paul] as $nanny) {
            $container->get(NannyManager::class)->createAndAttach($user, $nanny);
        }
        $this->entityManager->flush();
        $rate = (new NannyRate())->setUser($user)->setNanny($anne)->setHourlyRate(4.0)->setMealRate(2.0)->setEffectiveFrom(new \DateTime('2024-01-01'));
        $container->get(NannyRateManager::class)->add($user, $anne, $rate);
        // Une garde realisee le mois dernier: un paiement termine, pas encore paye.
        $day = (new \DateTimeImmutable('first day of last month'))->modify('+2 days');
        $segments = $container->get(CareManager::class)->create($user, $anne, new \DateTimeImmutable($day->format('Y-m-d') . ' 08:00'), new \DateTimeImmutable($day->format('Y-m-d') . ' 10:00'), 0);
        $container->get(MonthlyPaymentCalculator::class)->recalculate($user, $anne, $segments[0]->getMonth());
        $this->entityManager->flush();

        return [$user, $anne, $paul];
    }
}
