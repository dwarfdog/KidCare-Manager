<?php

use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\CourseProductMatcher;
use App\Service\Course\Recognition\CourseLineHinter;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Un compte de test a part (« e2e-relecture ») avec un catalogue invente de plus de 500 articles et un ticket de 60
 * lignes a relire, dans la base preparee par prepare_e2e.php (DATABASE_URL): les autres suites gardent leur compte.
 *
 * Ecrit sur la sortie les identifiants du ticket a relire et d'un ticket confirme (JSON).
 */
final class E2eReviewFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-relecture']);
        if ($user === null) {
            $user = (new User())->setUsername('e2e-relecture')->setEmail('e2e-relecture@example.test')->setEmailVerified(true);
            $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
            $manager->persist($user);
            $manager->flush();
            $fixture = new ReceiptReviewFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $user);
            $fixture->fill(520, 60);
            $fixture->matchLikeImport($container->get(CourseProductMatcher::class));
        }
        $receipts = $manager->getRepository(CourseReceipt::class);
        $pending = $receipts->findOneBy(['user' => $user, 'status' => CourseReceipt::STATUS_PENDING_REVIEW], ['id' => 'DESC']);
        // Le ticket a un texte lu (comme un ticket photographie): la relecture propose « Mal lu ? » et le reglage de la
        // lecture.
        if ($pending !== null && $pending->getEncryptedOcrRawText() === null) {
            $pending->setEncryptedOcrRawText($container->get(BankEncryptionService::class)->encrypt("KLC.Tomaten passiert 0,69\nKLC.Mandeln gemahl 1,79\nST YORRE EAU GAZEU.. 3,24\nTOTAL TTC EUR\nTicket client\nMerci de votre visite"));
            $manager->flush();
        }
        // Ce que Claude aurait propose pour le libelle allemand inconnu du ticket: aucune demande ne sort
        // (App\Tests\Support\FakeProductAiClient repond), la proposition est gardee comme apres une vraie demande.
        $hinter = $container->get(CourseLineHinter::class);
        FakeProductAiClient::$asker = static function (string $tool, string $instruction): array {
            preg_match('/Lines of the receipt to identify:\n(.+)$/s', $instruction, $found);

            return ['lines' => array_map(static fn (array $line): array => $line['label'] === 'Bio Dinkel Vollkornbrot'
                ? ['id' => $line['id'], 'type' => 'Pain complet', 'brand' => 'K-Bio', 'precision' => 'à l\'épeautre', 'content_quantity' => 500, 'content_unit' => 'g', 'unit_count' => 1, 'family' => 'Épicerie sucrée', 'confidence' => 'high']
                : ['id' => $line['id'], 'type' => null, 'brand' => null, 'precision' => null, 'content_quantity' => null, 'content_unit' => null, 'unit_count' => null, 'family' => null, 'confidence' => 'low'], json_decode($found[1] ?? '[]', true))];
        };
        if ($pending !== null && $hinter->pending($user, $pending) !== []) {
            $container->get(CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
            $manager->flush();
            $hinter->ask($user, $pending);
        }
        FakeProductAiClient::$asker = null;
        // Le premier ticket confirme du magasin de la relecture: deux lignes, dont la bouteille d'eau.
        $confirmed = null;
        foreach ($receipts->findBy(['user' => $user], ['id' => 'ASC']) as $receipt) {
            if ($receipt->isConfirmed() && count($receipt->getLines()) === 2 && $receipt->getStore()?->getId() === $pending?->getStore()?->getId()) {
                $confirmed = $receipt;
                break;
            }
        }
        // Un article archive, que la relecture refuse sur une ligne qui ne le portait pas.
        $encryption = $container->get(BankEncryptionService::class);
        $archived = null;
        foreach ($manager->getRepository(CourseProduct::class)->findBy(['user' => $user]) as $product) {
            if ($product->isArchived() && $encryption->decrypt($product->getEncryptedName()) === 'ANCIENNE FARINE') {
                $archived = $product;
            }
        }
        if ($archived === null) {
            $archived = (new CourseProduct())->setUser($user)->setEncryptedName($encryption->encrypt('ANCIENNE FARINE'))->setDefaultUnit(CourseProduct::UNIT_PIECE);
            $archived->archive();
            $manager->persist($archived);
            $manager->flush();
        }
        echo json_encode(['pending' => $pending?->getPublicId(), 'confirmed' => $confirmed?->getPublicId(), 'archived' => $archived->getPublicId()], JSON_THROW_ON_ERROR);
        self::ensureKernelShutdown();
    }
}

E2eReviewFixtureLoader::load();
