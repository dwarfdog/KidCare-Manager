<?php

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/** Ajoute une liste de courses inventee au compte de test cree par prepare_e2e.php (base donnee par DATABASE_URL). */
final class E2eShopFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        (new ShopListFixture($manager, self::getContainer()->get(BankEncryptionService::class), self::getContainer()->get(CourseCategorySeeder::class), $user))->fill(40);
        self::ensureKernelShutdown();
    }
}

E2eShopFixtureLoader::load();
