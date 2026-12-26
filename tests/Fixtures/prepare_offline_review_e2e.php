<?php

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Pour tests/e2e/courses-offline-review.spec.js: la liste de courses inventee du compte de test (prepare_e2e.php), et
 * un second compte, vide, qui se connecte sur le meme appareil (base donnee par DATABASE_URL).
 */
final class E2eOfflineReviewFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        (new ShopListFixture($manager, self::getContainer()->get(BankEncryptionService::class), self::getContainer()->get(CourseCategorySeeder::class), $user))->fill(40);
        if ($manager->getRepository(User::class)->findOneBy(['username' => 'e2e-voisin']) === null) {
            $other = (new User())->setUsername('e2e-voisin')->setEmail('e2e-voisin@example.test')->setEmailVerified(true);
            $other->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($other, 'e2e-password-voisin'));
            $manager->persist($other);
            $manager->flush();
        }
        self::ensureKernelShutdown();
    }
}

E2eOfflineReviewFixtureLoader::load();
