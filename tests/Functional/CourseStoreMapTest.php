<?php

namespace App\Tests\Functional;

use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Magasins rattaches a un magasin du secteur: icone de position et lien Google Maps (page Magasins, fiche du magasin,
 * mode magasin); « Rattacher » pour les autres.
 *
 * Tout est invente.
 */
final class CourseStoreMapTest extends WebTestCase
{
    private const MAP = 'https://www.google.com/maps/search/?api=1&query=47.123400,5.678900';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testLinkedStoreShowsThePinAndGoogleMapsAndUnlinkedOneOffersToLink(): void
    {
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $user = (new User())->setUsername('carte')->setPassword('test-password')->setEmail('carte@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $linked = (new CourseStore())->setUser($user)->setEncryptedName($encryption->encrypt('Lidl Exempleville') ?? '')->setChain('Lidl')->setCountry('FR')->setOsmRef('node/12345')->setPosition(47.1234, 5.6789)->setUsual(true);
        $plain = (new CourseStore())->setUser($user)->setEncryptedName($encryption->encrypt('Auchan Autreville') ?? '')->setChain('Auchan')->setCountry('FR')->setUsual(true);
        $this->entityManager->persist($linked);
        $this->entityManager->persist($plain);
        $this->entityManager->flush();
        $this->client->loginUser($user);

        // Page Magasins: une icone et un lien pour le magasin rattache, « Rattacher » pour l'autre seulement.
        $crawler = $this->client->request('GET', '/courses/stores');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('table .fa-location-dot'));
        self::assertSame('Rattaché à un magasin du secteur : position connue', $crawler->filter('table [role=img]')->attr('aria-label'));
        $maps = $crawler->filter('table a[aria-label="Voir sur Google Maps"]');
        self::assertCount(1, $maps);
        self::assertSame([self::MAP, '_blank', 'noopener noreferrer'], [$maps->attr('href'), $maps->attr('target'), $maps->attr('rel')]);
        $link = $crawler->filter('table a:contains("Rattacher")');
        self::assertCount(1, $link);
        self::assertSame('/courses/stores/nearby?magasin=' . $plain->getPublicId(), $link->attr('href'));
        self::assertStringNotContainsString('google.com/maps', $crawler->filter('table tr:contains("Auchan Autreville")')->html());

        // Fiche du magasin: icone a cote du titre et lien; rien pour l'autre.
        $crawler = $this->client->request('GET', '/courses/stores/' . $linked->getPublicId());
        self::assertCount(1, $crawler->filter('h1 .fa-location-dot'));
        self::assertSame(self::MAP, $crawler->filter('a[aria-label="Voir sur Google Maps"]')->attr('href'));
        $crawler = $this->client->request('GET', '/courses/stores/' . $plain->getPublicId());
        self::assertCount(0, $crawler->filter('.fa-location-dot'));
        self::assertCount(0, $crawler->filter('a[aria-label="Voir sur Google Maps"]'));

        // « Rattacher » ouvre les magasins du secteur en gardant le choix du magasin.
        $crawler = $this->client->request('GET', '/courses/stores/nearby', ['magasin' => $plain->getPublicId()]);
        self::assertSame($plain->getPublicId(), $crawler->filter('input[name=magasin]')->attr('value'));

        // Mode magasin: les donnees embarquees portent le rattachement et le lien.
        $crawler = $this->client->request('GET', '/courses');
        $config = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR);
        $stores = array_column($config['stores'], null, 'name');
        self::assertSame([true, self::MAP], [$stores['Lidl Exempleville']['linked'], $stores['Lidl Exempleville']['map']]);
        self::assertSame([false, null], [$stores['Auchan Autreville']['linked'], $stores['Auchan Autreville']['map']]);

        // Confidentialite: le service est dit.
        $this->client->request('GET', '/privacy-policy');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Google Maps : seulement quand vous cliquez sur « Voir sur Google Maps » ; ce qui part : la position du magasin.', (string) $this->client->getResponse()->getContent());
    }
}
