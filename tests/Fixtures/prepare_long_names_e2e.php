<?php

use App\Entity\BankAccount;
use App\Entity\BankAlertSetting;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/** Compte invente e2e-longs: noms longs et grands montants, pour les ecrans etroits (tests/e2e/long-names.spec.js). */
final class E2eLongNamesFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        if ($manager->getRepository(User::class)->findOneBy(['username' => 'e2e-longs']) !== null) {
            self::ensureKernelShutdown();

            return;
        }
        $encrypt = static fn (string $text): string => (string) $container->get(BankEncryptionService::class)->encrypt($text);
        $user = (new User())->setUsername('e2e-longs')->setEmail('e2e-longs@example.test')->setEmailVerified(true);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
        $account = (new BankAccount())->setUser($user)->setEncryptedName($encrypt('Compte joint de la banque coopérative régionale'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(1234567.89);
        $category = (new BankCategory())->setUser($user)->setName('Assurances habitation, automobile et responsabilité civile')->setType(BankCategory::TYPE_EXPENSE);
        $rule = (new BankRecurringRule())->setUser($user)->setAccount($account)->setCategory($category)->setEncryptedLabel($encrypt('Prélèvement assurance habitation et responsabilité civile'))
            ->setSignedAmount(-12345.67)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('-2 months'))->setActive(true);
        $income = (new BankRecurringRule())->setUser($user)->setAccount($account)->setEncryptedLabel($encrypt('Rémunération'))
            ->setSignedAmount(23456.78)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('-2 months'))->setActive(true);
        foreach ([$user, $account, $category, $rule, $income] as $entity) {
            $manager->persist($entity);
        }
        // Assez d'operations pour que la page defile sous sa barre de totaux.
        $older = array_map(static fn (int $index): array => ['-' . (60 + $index) . ' days', -12], range(1, 30));
        foreach ([['-1 day', -23456.78], ['today', 34567.89], ...$older] as [$day, $amount]) {
            $manager->persist((new BankTransaction())->setUser($user)->setAccount($account)->setCategory($category)->setDate(new \DateTimeImmutable($day))
                ->setEncryptedLabel($encrypt('Virement de la caisse complémentaire interprofessionnelle'))
                ->setSignedAmount(abs($amount), $amount < 0 ? BankTransaction::TYPE_EXPENSE : BankTransaction::TYPE_INCOME)->setStatus(BankTransaction::STATUS_REAL));
        }
        $manager->flush();
        $manager->persist((new BankAlertSetting())->setUser($user)->setTarget(BankAlertSetting::TARGET_RECURRING, $rule->getPublicId())->setActive(true)->setDelayDays(3));
        $done = (new CourseShoppingList())->setUser($user)->setName('Courses du grand week-end à la montagne');
        $done->markCompleted();
        $manager->persist($done);
        $manager->persist((new CourseShoppingList())->setUser($user)->setName('Marché'));
        $store = (new CourseStore())->setUser($user)->setEncryptedName($encrypt('Supermarché coopératif de Niederbronn-les-Bains'));
        $manager->persist($store);
        for ($index = 0; $index < 12; ++$index) {
            $receipt = (new CourseReceipt())->setUser($user)->setStore($index % 2 === 0 ? $store : null)->setPurchaseDate(new \DateTime('-' . $index . ' days'))->setTotalAmount(12.5)->setStatus(CourseReceipt::STATUS_CONFIRMED);
            $manager->persist($receipt);
        }
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eLongNamesFixtureLoader::load();
