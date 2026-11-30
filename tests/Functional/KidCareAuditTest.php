<?php

namespace App\Tests\Functional;

use App\Controller\CareController;
use App\Entity\Care;
use App\Entity\CareTemplate;
use App\Entity\MonthlyPayment;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\CareTemplateRepository;
use App\Service\CareManager;
use App\Service\KidCareReportService;
use App\Service\MonthlyPaymentCalculator;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use App\Twig\KidCareExtension;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Regles de la partie Nounou verifiees lors de l'audit de novembre 2026.
 */
final class KidCareAuditTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private Nanny $nanny;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('famille')->setPassword('test-password')->setEmail('famille@example.test')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->nanny = (new Nanny())->setFirstname('Anne')->setLastname('Durand');
        self::getContainer()->get(NannyManager::class)->createAndAttach($this->user, $this->nanny);
        $this->entityManager->flush();
        $this->rate('2024-01-01', 4.0, 2.0);
    }

    public function testACancelledCareDoesNotBlockDetachmentButAFutureOneDoes(): void
    {
        $past = $this->care('-40 days', '08:00', '10:00');
        $this->entityManager->flush();
        $this->pay($past->getMonth());
        // Garde annulee non remuneree dans un mois sans paiement: elle ne doit rien.
        $cancelled = $this->care('-70 days', '08:00', '10:00');
        $cancelled->setStatus(Care::STATUS_CANCELLED, true);
        $this->entityManager->flush();
        $cares = self::getContainer()->get(CareRepository::class);
        self::assertFalse($cares->hasFutureOrUnpaidCare($this->user, $this->nanny));

        $future = $this->care('+3 days', '08:00', '10:00');
        $this->entityManager->flush();
        self::assertTrue($cares->hasFutureOrUnpaidCare($this->user, $this->nanny), 'Une garde a venir bloque le detachement.');
        $future->archive();
        $unpaid = $this->care('-100 days', '08:00', '10:00');
        $this->entityManager->flush();
        self::getContainer()->get(MonthlyPaymentCalculator::class)->recalculate($this->user, $this->nanny, $unpaid->getMonth());
        $this->entityManager->flush();
        self::assertTrue($cares->hasFutureOrUnpaidCare($this->user, $this->nanny), 'Une garde realisee d\'un mois non paye bloque le detachement.');
    }

    public function testTheReportKeepsTheAmountsOfADetachedNanny(): void
    {
        $care = $this->care('-40 days', '08:00', '10:30', 1);
        $this->entityManager->flush();
        $this->pay($care->getMonth());
        self::getContainer()->get(NannyManager::class)->detach($this->user, $this->nanny);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'famille']);
        $report = self::getContainer()->get(KidCareReportService::class)->build($user, new \DateTimeImmutable('-60 days'), new \DateTimeImmutable('today'));
        self::assertCount(1, $report['rows']);
        self::assertSame(12.0, $report['summary']['amount'], '2,5 h a 4,00 plus un repas a 2,00.');
    }

    public function testOverlappingCaresAreFoundInOnePassAndCancelledOnesAreIgnored(): void
    {
        $first = $this->care('+5 days', '08:00', '10:00');
        $second = $this->care('+5 days', '09:30', '11:00');
        $apart = $this->care('+5 days', '11:00', '12:00');
        $cancelled = $this->care('+5 days', '08:30', '09:00');
        $cancelled->setStatus(Care::STATUS_CANCELLED, true);
        $this->entityManager->flush();

        $conflicts = self::getContainer()->get(CareRepository::class)->conflictingCareIds($this->nanny);
        self::assertSame([$first->getId(), $second->getId()], array_keys($conflicts));
        self::assertArrayNotHasKey($apart->getId(), $conflicts, 'Deux gardes qui se suivent ne se chevauchent pas.');
        self::assertArrayNotHasKey($cancelled->getId(), $conflicts);
    }

    public function testAnArchivedTemplateLeavesTheListAndItsNameCanBeUsedAgain(): void
    {
        $template = (new CareTemplate())->setUser($this->user)->setNanny($this->nanny)->setName('Semaine type');
        $this->entityManager->persist($template);
        $this->entityManager->flush();
        $template->archive();
        $again = (new CareTemplate())->setUser($this->user)->setNanny($this->nanny)->setName('Semaine type');
        $this->entityManager->persist($again);
        $this->entityManager->flush();

        $listed = self::getContainer()->get(CareTemplateRepository::class)->findForUser($this->user);
        self::assertCount(1, $listed);
        self::assertSame($again->getPublicId(), $listed[0]->getPublicId());
    }

    public function testARateDeletedThenCreatedAgainAtTheSameDateIsAccepted(): void
    {
        $manager = self::getContainer()->get(NannyRateManager::class);
        $rate = $this->rate('2025-06-01', 5.0, 2.5);
        $manager->delete($this->user, $this->nanny, $rate);
        $again = (new NannyRate())->setUser($this->user)->setNanny($this->nanny)->setHourlyRate(5.5)->setMealRate(2.5)->setEffectiveFrom(new \DateTime('2025-06-01'));
        $manager->add($this->user, $this->nanny, $again);

        self::assertNotNull($again->getId());
        $duplicate = (new NannyRate())->setUser($this->user)->setNanny($this->nanny)->setHourlyRate(6.0)->setMealRate(2.5)->setEffectiveFrom(new \DateTime('2025-06-01'));
        $this->expectException(\DomainException::class);
        $manager->add($this->user, $this->nanny, $duplicate);
    }

    public function testAnUnexpectedErrorOnACareStaysGenericForTheBrowser(): void
    {
        $controller = new CareController();
        $controller->setContainer(self::getContainer());
        $failure = new \ReflectionMethod($controller, 'failure');

        $refused = $failure->invoke($controller, new \DomainException('Ce mois est déjà marqué comme payé.'));
        self::assertSame(400, $refused->getStatusCode());
        self::assertStringContainsString('marqu', (string) $refused->getContent());

        $crash = $failure->invoke($controller, new \RuntimeException('SQLSTATE[HY000]: table care has no column named x'));
        self::assertSame(500, $crash->getStatusCode());
        self::assertStringNotContainsString('SQLSTATE', (string) $crash->getContent());
    }

    public function testAMonthIsShownInWords(): void
    {
        self::assertSame('octobre 2026', KidCareExtension::monthLabel('2026-10'));
        self::assertSame('pas un mois', KidCareExtension::monthLabel('pas un mois'));
    }

    private function care(string $day, string $start, string $end, int $meals = 0): Care
    {
        $date = new \DateTimeImmutable($day);
        $segments = self::getContainer()->get(CareManager::class)->create(
            $this->user,
            $this->nanny,
            new \DateTimeImmutable($date->format('Y-m-d') . ' ' . $start),
            new \DateTimeImmutable($date->format('Y-m-d') . ' ' . $end),
            $meals,
            null,
            [\App\Exception\CareConfirmationRequired::OVERLAP],
        );

        return $segments[0];
    }

    private function rate(string $from, float $hourly, float $meal): NannyRate
    {
        $rate = (new NannyRate())->setUser($this->user)->setNanny($this->nanny)->setHourlyRate($hourly)->setMealRate($meal)->setEffectiveFrom(new \DateTime($from));
        self::getContainer()->get(NannyRateManager::class)->add($this->user, $this->nanny, $rate);

        return $rate;
    }

    private function pay(string $month): void
    {
        $payment = self::getContainer()->get(MonthlyPaymentCalculator::class)->recalculate($this->user, $this->nanny, $month, true);
        self::assertInstanceOf(MonthlyPayment::class, $payment);
        $ledger = self::getContainer()->get(\App\Service\KidCarePaymentLedger::class);
        $ledger->addInstallment($this->user, $payment, $payment->getTotalAmount(), new \DateTimeImmutable('today'), 'cash', null);
        $ledger->settle($this->user, $payment);
        $this->entityManager->flush();
    }
}
