<?php

namespace App\Tests\Functional;

use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Repository\NannyRateRepository;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tarif d'une garde: un seul chargement par nounou au lieu d'une requete par garde, avec la meme reponse que la
 * requete, et oublie des qu'un tarif est ecrit.
 */
final class NannyRateMemoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private NannyRateRepository $rates;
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
        $this->rates = self::getContainer()->get(NannyRateRepository::class);
        $this->addRate('2024-01-01', 2.5);
        $this->addRate('2025-06-01', 3.0);
    }

    public function testTheRateInForceOnEachDay(): void
    {
        self::assertNull($this->rates->findApplicableRate($this->user, $this->nanny, new \DateTimeImmutable('2023-12-31')));
        self::assertSame(2.5, $this->rateOn('2024-01-01'));
        self::assertSame(2.5, $this->rateOn('2025-05-31'));
        self::assertSame(3.0, $this->rateOn('2025-06-01'), 'Le jour meme de la date d\'effet, le nouveau tarif vaut.');
        self::assertSame(3.0, $this->rateOn('2026-12-05'));
    }

    public function testTheRatesAreReadOncePerNanny(): void
    {
        self::assertSame(3.0, $this->rateOn('2026-01-10'));
        // Retire dans la base sans passer par Doctrine: la memoire repond encore, preuve qu'aucune requete n'est
        // refaite.
        $this->entityManager->getConnection()->executeStatement('DELETE FROM nanny_rate');
        self::assertSame(3.0, $this->rateOn('2026-02-10'));
        self::assertSame(2.5, $this->rateOn('2024-03-10'));

        $this->rates->forgetApplicableRates();
        self::assertNull($this->rates->findApplicableRate($this->user, $this->nanny, new \DateTimeImmutable('2026-02-10')));
    }

    public function testAWrittenRateIsSeenAtOnce(): void
    {
        self::assertSame(3.0, $this->rateOn('2026-03-10'));
        $newer = $this->addRate('2026-03-01', 3.5);
        self::assertSame(3.5, $this->rateOn('2026-03-10'), 'Un tarif ajoute vaut tout de suite.');

        self::getContainer()->get(NannyRateManager::class)->delete($this->user, $this->nanny, $newer);
        self::assertSame(3.0, $this->rateOn('2026-03-10'), 'Un tarif retire ne vaut plus.');
    }

    public function testClearingTheManagerGivesManagedRates(): void
    {
        $this->rateOn('2026-01-10');
        $this->entityManager->clear();
        $user = $this->entityManager->find(User::class, $this->user->getId());
        $nanny = $this->entityManager->find(Nanny::class, $this->nanny->getId());
        $rate = $this->rates->findApplicableRate($user, $nanny, new \DateTimeImmutable('2026-01-10'));
        self::assertNotNull($rate);
        self::assertTrue($this->entityManager->contains($rate), 'Apres un clear(), le tarif rendu est relu et suivi par Doctrine.');
    }

    public function testARateKeptOnlyByTheKeyOfARemovedNanny(): void
    {
        foreach ([['2024-01-01', 2.0], ['2025-01-01', 2.2]] as [$from, $hourly]) {
            $this->entityManager->persist((new NannyRate())->setUser($this->user)->setNannySnapshotKey('ancienne-nounou')->setHourlyRate($hourly)->setMealRate(1.0)->setEffectiveFrom(new \DateTime($from)));
        }
        $this->entityManager->flush();

        self::assertNull($this->rates->findApplicableRateForSnapshot($this->user, 'ancienne-nounou', new \DateTimeImmutable('2023-06-01')));
        self::assertSame(2.0, $this->rates->findApplicableRateForSnapshot($this->user, 'ancienne-nounou', new \DateTimeImmutable('2024-12-31'))?->getHourlyRate());
        self::assertSame(2.2, $this->rates->findApplicableRateForSnapshot($this->user, 'ancienne-nounou', new \DateTimeImmutable('2025-01-01'))?->getHourlyRate());
        self::assertNull($this->rates->findApplicableRateForSnapshot($this->user, 'autre-cle', new \DateTimeImmutable('2025-01-01')));
    }

    private function addRate(string $from, float $hourly): NannyRate
    {
        $rate = (new NannyRate())->setUser($this->user)->setNanny($this->nanny)->setHourlyRate($hourly)->setMealRate(2.5)->setEffectiveFrom(new \DateTime($from));
        self::getContainer()->get(NannyRateManager::class)->add($this->user, $this->nanny, $rate);

        return $rate;
    }

    private function rateOn(string $day): ?float
    {
        return $this->rates->findApplicableRate($this->user, $this->nanny, new \DateTimeImmutable($day))?->getHourlyRate();
    }
}
