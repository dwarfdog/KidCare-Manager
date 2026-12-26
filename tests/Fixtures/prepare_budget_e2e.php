<?php

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\BudgetFixture;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Une liste, un salaire et des tickets sur quatre periodes de paie pour le compte de test cree par prepare_e2e.php;
 * aucun objectif: la suite le saisit.
 */
final class E2eBudgetFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $encryption = self::getContainer()->get(BankEncryptionService::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        new ShopListFixture($manager, $encryption, self::getContainer()->get(CourseCategorySeeder::class), $user);
        $fixture = new BudgetFixture($manager, $encryption, $user);
        $fixture->receipt(4, ['Épicerie salée' => 210, 'Boissons' => 62, 'Hygiène & Beauté' => 40]);
        $fixture->receipt(2, ['Boissons' => 84.10], false);
        foreach ([30, 60, 90] as $ago) {
            $fixture->receipt($ago, ['Épicerie salée' => 400, 'Boissons' => 60, 'Hygiène & Beauté' => 80]);
        }
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eBudgetFixtureLoader::load();
