<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Tests\Support\FakeOpenServicesHttpClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Magasins du secteur »: la session ne garde que la derniere recherche, chiffree, dix minutes.
 *
 * Tout est invente.
 */
final class CourseNearbySessionTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $schema = new SchemaTool($manager);
        $schema->dropSchema($manager->getMetadataFactory()->getAllMetadata());
        $schema->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $user = (new User())->setUsername('secteur')->setEmail('secteur@example.test')->setEmailVerified(true)->setPassword('x');
        $manager->persist($user);
        $manager->flush();
        $this->client->loginUser($user);
        FakeOpenServicesHttpClient::$requests = [];
        FakeOpenServicesHttpClient::$responses = ['overpass-api.de' => ['elements' => [['type' => 'node', 'id' => 42, 'lat' => 48.801, 'lon' => 7.701, 'tags' => ['name' => 'Magasin Zorblax', 'shop' => 'supermarket']]]]];
    }

    public function testOnlyTheLastSearchIsKeptEncryptedAndItLeavesTheSessionAfterTenMinutes(): void
    {
        $token = $this->client->request('GET', '/courses/stores/nearby')->filter('form[method="get"] input[name="_token"]')->attr('value');
        // Une entree en clair d'un ancien format, laissee par une session encore ouverte.
        $this->change(static fn ($session) => $session->set('courses_nearby_' . md5('x'), ['at' => time(), 'shops' => [['name' => 'Magasin Zorblax']]]));

        $search = fn (int $radius) => $this->client->request('GET', '/courses/stores/nearby', ['lat' => '48.8', 'lon' => '7.7', 'label' => 'Exempleville', 'radius' => (string) $radius, '_token' => $token]);
        foreach ([5, 6, 7] as $radius) {
            self::assertStringContainsString('Magasin Zorblax', $search($radius)->filter('main')->text());
        }
        self::assertCount(3, FakeOpenServicesHttpClient::$requests);
        $kept = $this->kept();
        self::assertCount(1, $kept);
        self::assertStringNotContainsString('Zorblax', serialize($kept));
        self::assertStringNotContainsString('48.8', serialize($kept));

        // Revenir sur la derniere recherche ne la refait pas.
        self::assertStringContainsString('Magasin Zorblax', $search(7)->filter('main')->text());
        self::assertCount(3, FakeOpenServicesHttpClient::$requests);

        // Dix minutes plus tard, ouvrir la page suffit a l'effacer.
        $this->change(static function ($session) use ($kept): void {
            $session->set((string) array_key_first($kept), ['at' => time() - 601] + current($kept));
        });
        $this->client->request('GET', '/courses/stores/nearby');
        self::assertSame([], $this->kept());
    }

    /** @return array<string, mixed> */
    private function kept(): array
    {
        return array_filter($this->client->getRequest()->getSession()->all(), static fn (string $name): bool => str_starts_with($name, 'courses_nearby'), ARRAY_FILTER_USE_KEY);
    }

    private function change(callable $change): void
    {
        $session = $this->client->getRequest()->getSession();
        $change($session);
        $session->save();
    }
}
