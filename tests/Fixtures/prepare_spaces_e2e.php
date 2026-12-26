<?php

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankBudget;
use App\Entity\BankCategory;
use App\Entity\BankGoal;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\CareSlotPreset;
use App\Entity\CareTemplate;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Security\SecondStep;
use App\Service\BankEncryptionService;
use App\Service\CareManager;
use App\Service\MonthlyPaymentCalculator;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Accueil, Banque et Nounou avec de quoi remplir leurs ecrans, tout invente (tests/e2e/touch-targets.spec.js): compte
 * e2e-espaces, et e2e-double dont la seconde etape de connexion est active.
 */
final class E2eSpacesFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $encrypt = static fn (string $text): string => (string) $container->get(BankEncryptionService::class)->encrypt($text);
        $users = [];
        foreach (['e2e-espaces', 'e2e-double'] as $name) {
            if ($manager->getRepository(User::class)->findOneBy(['username' => $name]) !== null) {
                self::ensureKernelShutdown();

                return;
            }
            $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setEmailVerified(true);
            $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'e2e-password'));
            $manager->persist($user);
            $users[] = $user;
        }
        $manager->flush();
        [$user, $double] = $users;
        $container->get(SecondStep::class)->enable($double, $container->get(SecondStep::class)->newSecret());

        // Banque.
        $current = (new BankAccount())->setUser($user)->setEncryptedName($encrypt('Compte courant'))->setType(BankAccount::TYPE_CURRENT);
        $loan = (new BankAccount())->setUser($user)->setEncryptedName($encrypt('Prêt vélo'))->setType(BankAccount::TYPE_LOAN)
            ->setLoanInitialCapital(1000)->setLoanReferenceCapital(800)->setLoanReferenceDate(new \DateTimeImmutable('today'))
            ->setLoanMonthlyPayment(100)->setLoanPaymentDay(5)->setLoanDebitAccount($current);
        $category = (new BankCategory())->setUser($user)->setName('Loisirs')->setType(BankCategory::TYPE_EXPENSE);
        $salary = (new BankRecurringRule())->setUser($user)->setAccount($current)->setEncryptedLabel($encrypt('Salaire'))
            ->setSignedAmount(2000)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('-6 months'))->setActive(true)->setSalaryReference(true);
        foreach ([$current, $loan, $category, $salary] as $entity) {
            $manager->persist($entity);
        }
        for ($index = 0; $index < 12; ++$index) {
            $income = $index % 4 === 0;
            $manager->persist((new BankTransaction())->setUser($user)->setAccount($current)->setCategory($category)
                ->setDate((new \DateTimeImmutable('today'))->modify('-' . ($index * 9) . ' days'))->setEncryptedLabel($encrypt('Essai ' . $index))
                ->setSignedAmount($index + 10, $income ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
        }
        $manager->persist((new BankTransaction())->setUser($user)->setAccount($current)->setCategory($category)->setDate(new \DateTimeImmutable('+3 days'))
            ->setEncryptedLabel($encrypt('À venir'))->setSignedAmount(12, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_PLANNED));
        // Annuelle, attendue dans six mois: « — » sur les periodes proches.
        $manager->persist((new BankAnticipatedCharge())->setUser($user)->setAccount($current)->setCategory($category)->setEncryptedLabel($encrypt('Cotisation'))
            ->setAmount(60)->setFrequency(BankAnticipatedCharge::FREQUENCY_YEARLY)->setMonth(((int) date('n') + 5) % 12 + 1)->setStartDate(new \DateTime('-1 year')));
        $manager->persist((new BankBudget())->setUser($user)->setCategory($category)->setPeriodType(BankBudget::PERIOD_MONTH)->setAmount(100));
        $manager->persist((new BankGoal())->setUser($user)->setName('Vacances')->setTargetAmount(1000)->setCurrentAmount(100));
        $manager->persist((new UserNotification())->setUser($user)->setKind('information')->setTitle('Essai')->setMessage('Message')->setDedupeKey('essai-espaces'));
        $manager->flush();

        // Nounou: un mois termine avec son paiement, une vignette, une semaine type.
        $nanny = (new Nanny())->setFirstname('Anne')->setLastname('Durand');
        $container->get(NannyManager::class)->createAndAttach($user, $nanny);
        $manager->flush();
        $container->get(NannyRateManager::class)->add($user, $nanny, (new NannyRate())->setUser($user)->setNanny($nanny)->setHourlyRate(4.0)->setMealRate(2.0)->setEffectiveFrom(new \DateTime('2024-01-01')));
        $day = (new \DateTimeImmutable('first day of last month'))->modify('+2 days')->format('Y-m-d');
        $segments = $container->get(CareManager::class)->create($user, $nanny, new \DateTimeImmutable($day . ' 08:00'), new \DateTimeImmutable($day . ' 10:00'), 0);
        $container->get(MonthlyPaymentCalculator::class)->recalculate($user, $nanny, $segments[0]->getMonth());
        $manager->persist((new CareSlotPreset())->setUser($user)->setTimes('08:00', '10:00'));
        $manager->persist((new CareTemplate())->setUser($user)->setNanny($nanny)->setName('Semaine courte'));
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eSpacesFixtureLoader::load();
