<?php

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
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

/**
 * Ajoute au compte cree par prepare_e2e.php la liste de ShopListFixture, avec: un second magasin d'une meme enseigne, des
 * articles dont le prix a retenir depend de l'unite de la ligne, un type compare dans une autre unite que sa ligne, et
 * des lignes en deux parts, une prise et une a prendre. Tout est invente.
 */
final class E2eShopUnitsFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $encryption = self::getContainer()->get(BankEncryptionService::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        $fixture = new ShopListFixture($manager, $encryption, self::getContainer()->get(CourseCategorySeeder::class), $user);
        $second = (new CourseStore())->setUser($user)->setEncryptedName($encryption->encrypt('Lidl Autreville'))->setChain('Lidl')->setCountry('FR');
        $manager->persist($second);
        $group = static function (string $name, string $unit) use ($manager, $encryption, $user): CourseProductGroup {
            $group = (new CourseProductGroup())->setUser($user)->setEncryptedName($encryption->encrypt($name))->setCompare($unit, null);
            $manager->persist($group);

            return $group;
        };
        $line = static fn (CourseProductGroup $group, float $quantity, string $unit = CourseProduct::UNIT_PIECE): CourseShoppingListItem => (new CourseShoppingListItem())->setGroup($group)->setDesiredQuantity($quantity)->setUnit($unit);
        // [unite du prix ancien d'ici, unite du prix recent de l'autre magasin]: selon l'unite de la ligne, l'un ou l'autre
        // chiffre la quantite.
        foreach (['Comté' => ['kg', 'piece'], 'Gruyère' => ['piece', 'kg']] as $name => [$old, $recent]) {
            $type = $group($name, 'kg');
            $product = (new CourseProduct())->setUser($user)->setEncryptedName($encryption->encrypt($name . ' essai'))->setCategory($fixture->articles['pate']->getCategory())->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($type);
            $manager->persist($product);
            foreach ([[$fixture->stores['Lidl'], '-400 days', $old, 15.0], [$second, '-3 days', $recent, 3.5]] as [$store, $day, $unit, $price]) {
                $manager->persist((new CoursePriceObservation())->setUser($user)->setProduct($product)->setStore($store)->setSource(CoursePriceObservation::SOURCE_SHELF)->setObservedOn(new \DateTime($day))->setUnit($unit)->setUnitPrice($price));
            }
            $fixture->list->addItem($line($type, 2));
        }
        $syrup = $group('Sirop d\'érable', 'l');
        $manager->persist((new CourseProduct())->setUser($user)->setEncryptedName($encryption->encrypt('Sirop essai'))->setCategory($fixture->articles['pate']->getCategory())->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($syrup));
        $fixture->list->addItem($line($syrup, 1, CourseProduct::UNIT_KG));
        foreach (['Riz long', 'Semoule', 'Lentilles'] as $name) {
            $type = $group($name, 'kg');
            $fixture->list->addItem($line($type, 2)->setChecked(true));
            $fixture->list->addItem($line($type, 3));
        }
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eShopUnitsFixtureLoader::load();
