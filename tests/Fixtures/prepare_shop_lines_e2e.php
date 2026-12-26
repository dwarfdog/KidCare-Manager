<?php

use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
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
 * La liste inventee de ShopListFixture au compte de test, et un second Lidl qui a un prix recent de la farine: chez le
 * premier, elle n'a qu'un prix trop ancien (tests/e2e/shop-lines.spec.js).
 *
 * Avec l'argument « offre-a-venir »: une promotion sur le beurre doux, du surlendemain a dans cinq jours
 * (tests/e2e/shop-lost-answers.spec.js).
 */
final class E2eShopLinesFixtureLoader extends KernelTestCase
{
    public static function load(bool $coming): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        $encryption = self::getContainer()->get(BankEncryptionService::class);
        $fixture = new ShopListFixture($manager, $encryption, self::getContainer()->get(CourseCategorySeeder::class), $user);
        $flour = $fixture->articles['flour'];
        if ($coming) {
            $manager->persist((new CourseOffer())->setUser($user)->setProduct($fixture->articles['butter'])->setStore($fixture->stores['Lidl'])->setUnitPrice(0.5)->setUnit(CourseProduct::UNIT_PIECE)->setStartsOn(new \DateTime('+2 days'))->setEndsOn(new \DateTime('+5 days')));
        }
        $store = (new CourseStore())->setUser($user)->setEncryptedName((string) $encryption->encrypt('Lidl Autreville'))->setChain('Lidl')->setCountry('FR');
        $manager->persist($store);
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('-20 days'))->setTotalAmount(0.72);
        $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel((string) $encryption->encrypt('FARINE T55'))->setProduct($flour)->setCategory($flour->getCategory())->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(0.72)->setLineTotal(0.72)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $receipt->markConfirmed();
        $manager->persist($receipt);
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eShopLinesFixtureLoader::load(in_array('offre-a-venir', $argv, true));
