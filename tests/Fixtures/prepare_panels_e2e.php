<?php

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\DealsFixture;
use App\Tests\Support\RebuyFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/** Achats, prix et offres inventes du compte de test cree par prepare_e2e.php, pour les blocs de « Mes courses ». */
final class E2ePanelsFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        $tools = [$manager, self::getContainer()->get(BankEncryptionService::class), self::getContainer()->get(CourseCategorySeeder::class), $user];
        new RebuyFixture(...$tools);
        // Une seconde offre, plus chere et plus longue, sur le meme article dans le meme magasin.
        (new DealsFixture(...$tools))->offer('juraflore', 'Auchan', -1, 12, 4.95);
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2ePanelsFixtureLoader::load();
