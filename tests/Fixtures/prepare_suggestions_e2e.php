<?php

use App\Entity\CourseProduct;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\ReceiptReviewFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Un compte de test a part (« e2e-rapprochements ») avec quatre « Rapprochements proposés » en attente, dans la base
 * preparee par prepare_e2e.php (DATABASE_URL).
 *
 * Relance, il remet les quatre paires en attente et les contenus des fiches comme au depart: chaque test repart du meme
 * etat. Ecrit sur la sortie les identifiants des paires (JSON).
 */
final class E2eSuggestionsFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $encryption = $container->get(BankEncryptionService::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-rapprochements']);
        if ($user === null) {
            $user = (new User())->setUsername('e2e-rapprochements')->setEmail('e2e-rapprochements@example.test')->setEmailVerified(true);
            $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
            $manager->persist($user);
            $manager->flush();
            $fixture = new ReceiptReviewFixture($manager, $encryption, $container->get(CourseCategorySeeder::class), $user);
            [$sweet, $home] = [$fixture->category('Épicerie sucrée'), $fixture->category('Entretien & Maison')];
            [$chocolate, $softener] = [$fixture->type('Chocolat en tablette', 'kg'), $fixture->type('Adoucissant', 'l')];
            $fixture->articles += [
                'milka2' => $fixture->article('MILKA RIZ 2X100G', $sweet, $chocolate, 'Milka', 'au lait, riz croustillant', 2, 100, 'g'),
                'milka100' => $fixture->article('MILKA RIZ CROUST', $sweet, $chocolate, 'Milka', 'au lait, riz croustillant', 100),
                'milkaLait' => $fixture->article('MILKA LAIT 100G', $sweet, $chocolate, 'Milka', 'au lait', null, 100, 'g'),
                'milkaBig' => $fixture->article('MILKA LAIT 300G', $sweet, $chocolate, 'Milka', 'au lait', null, 300, 'g'),
                'lenorA' => $fixture->article('LENOR JASMIN', $home, $softener, 'Lenor', 'jasmin et rose', null, 1.491, 'l'),
                'lenorC' => $fixture->article('LENOR ADOUCISSANT', $home, $softener, 'Lenor'),
            ];
            $fixture->receipt('auchan', new \DateTime('-9 days'), [['MILKA RIZ 2X100G', 'milka2', 2.49], ['MILKA LAIT 100G', 'milkaLait', 1.15]]);
            $fixture->receipt('kehl', new \DateTime('-5 days'), [['MILKA RIZ CROUST', 'milka100', 1.29], ['LENOR JASMIN', 'lenorA', 3.95]]);
            $manager->flush();
        }
        $articles = $container->get(CourseArticles::class);
        $byName = [];
        foreach ($manager->getRepository(CourseProduct::class)->findBy(['user' => $user]) as $product) {
            $byName[$articles->name($product)] = $product;
        }
        // Meme depart a chaque fois: aucune fiche archivee, le « 100 pièces » a corriger, la proposition de Claude en
        // attente.
        foreach ($byName as $product) {
            if ($product->isArchived()) {
                $product->restore();
            }
        }
        $byName['MILKA RIZ CROUST']->setUnitCount(100)->setPackageQuantity(null)->setContentUnit(null);
        $byName['MILKA RIZ 2X100G']->setUnitCount(2)->setPackageQuantity(200)->setContentUnit('g');
        $byName['LENOR ADOUCISSANT']->setUnitCount(null)->setPackageQuantity(null)->setContentUnit(null)->proposeContent(1.491, 'l');
        $manager->createQuery(sprintf('DELETE FROM %s s WHERE s.user = :user', CourseProductMergeSuggestion::class))->setParameter('user', $user)->execute();
        $ids = [];
        foreach (['twin' => ['GT YORRE EAU GAZEU..', 'ST YORRE EAU GAZEU..'], 'lenor' => ['LENOR ADOUCISSANT', 'LENOR JASMIN'], 'milka' => ['MILKA RIZ 2X100G', 'MILKA RIZ CROUST'], 'sizes' => ['MILKA LAIT 300G', 'MILKA LAIT 100G']] as $key => [$source, $target]) {
            $suggestion = (new CourseProductMergeSuggestion())->setUser($user)->setProduct($byName[$source])->setTarget($byName[$target])->setEncryptedReason($encryption->encrypt('Même type de produit et même marque.') ?? '');
            $manager->persist($suggestion);
            $ids[$key] = $suggestion->getPublicId();
        }
        $manager->flush();
        echo json_encode($ids, JSON_THROW_ON_ERROR);
        self::ensureKernelShutdown();
    }
}

E2eSuggestionsFixtureLoader::load();
