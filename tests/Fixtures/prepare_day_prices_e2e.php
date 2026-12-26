<?php

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseDayPriceResult;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Une liste inventee au compte de test (prepare_e2e.php), le mode avance coche, et le resultat d'une recherche des prix
 * du jour en attente de reponse.
 *
 * Aucune demande a Claude: les prix sont ecrits comme la recherche les ecrirait.
 */
final class E2eDayPricesFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        $fixture = new ShopListFixture($manager, self::getContainer()->get(BankEncryptionService::class), self::getContainer()->get(CourseCategorySeeder::class), $user);
        self::getContainer()->get(CourseSettingsRepository::class)->forUser($user)->setDayPricesEnabled(true)->setAiPlanChosen(5)->setAiPlanPaid(5);
        $results = self::getContainer()->get(CourseDayPriceResult::class);
        $search = $results->open($user, $fixture->list);
        $price = static fn (string $store, CourseProduct $of, bool $article, string $label, float $amount, string $confidence): CoursePriceObservation => (new CoursePriceObservation())
            ->setUser($user)->setStore($fixture->stores[$store])->setGroup($of->getGroup())->setProduct($article ? $of : null)->setSourceLabel($label)->setUnitPrice($amount)->setContent(500, 'g')
            ->setSourceUrl('https://www.' . strtolower($store) . '.example/' . $label)->setConfidence($confidence);
        $results->found($search, $price('Lidl', $fixture->articles['combino'], true, 'Combino Coquillettes', 1.50, 'high'), 'Prix du magasin de Villeneuve, le vôtre n\'est pas en ligne.');
        $results->missed($user, $search, $fixture->stores['Lidl'], $fixture->articles['milk']->getGroup(), null, 'L\'enseigne ne montre ses prix qu\'une fois un magasin choisi.');
        $results->found($search, $price('Auchan', $fixture->articles['combino'], false, 'Auchan Coquillettes', 0.70, 'medium'));
        $results->missed($user, $search, $fixture->stores['Auchan'], $fixture->articles['coffee']->getGroup(), null, '');
        $fixture->list->markPricesRefreshed('Prix du jour : 2 trouvés pour 4 recherches dans 2 magasins, coût 0,60 $.');
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eDayPricesFixtureLoader::load();
