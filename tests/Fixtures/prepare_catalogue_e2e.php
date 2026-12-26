<?php

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Un compte de test a part (« e2e-catalogue ») avec un catalogue de plusieurs centaines d'articles inventes, dans la
 * base preparee par prepare_e2e.php (DATABASE_URL): les autres suites gardent leur compte.
 */
final class E2eCatalogueFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        if ($manager->getRepository(User::class)->findOneBy(['username' => 'e2e-catalogue']) === null) {
            $user = (new User())->setUsername('e2e-catalogue')->setEmail('e2e-catalogue@example.test')->setEmailVerified(true);
            $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
            $manager->persist($user);
            $manager->flush();
            (new CatalogueFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user, (int) (getenv('CATALOGUE_SIZE') ?: 540)))->addVariants();
        }
        self::ensureKernelShutdown();
    }
}

E2eCatalogueFixtureLoader::load();
