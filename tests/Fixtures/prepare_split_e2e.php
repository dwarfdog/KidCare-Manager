<?php

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductOrganizer;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use App\Tests\Support\Readable;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * La liste inventee de ShopListFixture, avec trois lignes dont le type a ete reparti entre deux autres (compte
 * e2e-parent).
 */
final class E2eSplitFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $encryption = self::getContainer()->get(BankEncryptionService::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        $fixture = new ShopListFixture($manager, $encryption, self::getContainer()->get(CourseCategorySeeder::class), $user);
        $category = Readable::one($manager->getRepository(CourseCategory::class), 'name', 'Épicerie salée', ['user' => $user]);
        $organizer = self::getContainer()->get(CourseProductOrganizer::class);
        foreach (['Haricots' => ['Haricots verts', 'Haricots rouges'], 'Lentilles' => ['Lentilles vertes', 'Lentilles corail'], 'Riz' => ['Riz long', 'Riz rond']] as $old => $types) {
            $group = (new CourseProductGroup())->setUser($user)->setEncryptedName((string) $encryption->encrypt($old));
            $manager->persist($group);
            $products = [];
            foreach ([0, 1, 2, 3] as $index) {
                $products[$index] = (new CourseProduct())->setUser($user)->setEncryptedName((string) $encryption->encrypt(mb_strtoupper($old) . ' ' . $index))->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group);
                $manager->persist($products[$index]);
            }
            $fixture->list->addItem((new CourseShoppingListItem())->setGroup($group)->setDesiredQuantity(2)->setUnit(CourseProduct::UNIT_PIECE));
            $manager->flush();
            foreach ($products as $index => $product) {
                $organizer->assign($user, $product, $types[intdiv($index, 2)], true);
            }
            $manager->flush();
        }
        self::ensureKernelShutdown();
    }
}

E2eSplitFixtureLoader::load();
