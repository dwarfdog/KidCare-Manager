<?php

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use App\Tests\Support\DepositFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Un compte de test a part (« e2e-consignes »): le catalogue invente, des boissons et leurs consignes sur un ticket,
 * dans la base preparee par prepare_e2e.php (DATABASE_URL).
 *
 * Chaque appel rend les articles a leur etat de depart.
 */
final class E2eDepositsFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        if ($manager->getRepository(User::class)->findOneBy(['username' => 'e2e-consignes']) === null) {
            $user = (new User())->setUsername('e2e-consignes')->setEmail('e2e-consignes@example.test')->setEmailVerified(true);
            $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
            $manager->persist($user);
            $manager->flush();
            $encryption = $container->get(BankEncryptionService::class);
            new DepositFixture($manager, $encryption, $user, new CatalogueFixture($manager, $encryption, $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user));
        }
        $manager->getConnection()->executeStatement('UPDATE course_product SET deposit_amount = NULL, deposit_by_user = 0');
        self::ensureKernelShutdown();
    }
}

E2eDepositsFixtureLoader::load();
