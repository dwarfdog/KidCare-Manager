<?php

namespace App\Tests\Functional;

use App\Entity\Care;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Service\CareManager;
use App\Service\InternalNotificationGenerator;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Alerte "Garde imminente": une seule par garde, et elle suit sa garde (modifiee, supprimee, annulee).
 */
final class KidCareAlertsTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private Nanny $nanny;
    private CareManager $cares;
    private InternalNotificationGenerator $generator;
    private string $day;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->user = (new User())->setUsername('famille')->setPassword('test-password')->setEmail('famille@example.test')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->nanny = (new Nanny())->setFirstname('Anne')->setLastname('Durand');
        static::getContainer()->get(NannyManager::class)->createAndAttach($this->user, $this->nanny);
        $this->entityManager->flush();
        $this->entityManager->refresh($this->nanny);
        $rate = (new NannyRate())->setUser($this->user)->setNanny($this->nanny)->setHourlyRate(4.0)->setMealRate(2.0)->setEffectiveFrom(new \DateTime('2020-01-01'));
        static::getContainer()->get(NannyRateManager::class)->add($this->user, $this->nanny, $rate);

        $this->cares = static::getContainer()->get(CareManager::class);
        $this->generator = static::getContainer()->get(InternalNotificationGenerator::class);
        // Demain: toujours a venir, et toujours a moins de 48 heures.
        $this->day = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
    }

    public function testACareIsAnnouncedOnceAndTheAlertFollowsItsChanges(): void
    {
        $care = $this->care('07:00', '08:05');
        self::assertSame(1, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame(0, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame([$this->line('07:00', false)], $this->alerts());

        // Heure modifiee: la garde change d'identifiant, l'alerte non lue la suit avec la nouvelle heure.
        $care = $this->cares->replace($care, $this->moment('09:00'), $this->moment('10:00'), 0)[0];
        self::assertSame([$this->line('09:00', false)], $this->alerts());
        self::assertSame(0, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame([$this->line('09:00', false)], $this->alerts());

        // Alerte lue, puis seule la fin change: meme evenement, pas de nouvelle alerte.
        $this->markAllRead();
        $care = $this->cares->replace($care, $this->moment('09:00'), $this->moment('10:30'), 1)[0];
        self::assertSame(0, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame([$this->line('09:00', true)], $this->alerts());

        // Alerte lue, puis l'heure de debut change: l'alerte lue reste telle quelle, une nouvelle annonce le nouvel horaire.
        $this->cares->replace($care, $this->moment('11:00'), $this->moment('12:00'), 0);
        self::assertSame([$this->line('09:00', true)], $this->alerts());
        self::assertSame(1, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame([$this->line('09:00', true), $this->line('11:00', false)], $this->alerts());
    }

    public function testTheUnreadAlertOfADeletedOrCancelledCareDisappears(): void
    {
        $care = $this->care('07:00', '08:05');
        $this->generator->generateCareNotificationsFor($this->user);
        // Doublon herite de l'ancien identifiant (avec la date du jour), comme il en existait un le 29/11/2026.
        $this->entityManager->persist((new UserNotification())->setUser($this->user)->setDedupeKey('care_upcoming:' . $care->getPublicId() . ':2026-11-29')->setKind('calendar')->setTitle('Garde imminente')->setMessage('Ancienne alerte.'));
        $this->entityManager->flush();
        self::assertCount(2, $this->alerts());

        $this->cares->delete($care);
        self::assertSame([], $this->alerts());

        // Supprimee puis recreee au meme horaire: une seule alerte.
        $care = $this->care('07:00', '08:05');
        self::assertSame(1, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame([$this->line('07:00', false)], $this->alerts());

        // Annulee: l'alerte non lue disparait; remise a "prevue", elle revient.
        $this->cares->changeStatus($care, Care::STATUS_CANCELLED, Care::REASON_OTHER, false, null);
        self::assertSame([], $this->alerts());
        self::assertSame(0, $this->generator->generateCareNotificationsFor($this->user));
        $this->cares->changeStatus($care, Care::STATUS_PLANNED, null, false, null);
        self::assertSame(1, $this->generator->generateCareNotificationsFor($this->user));
        self::assertSame([$this->line('07:00', false)], $this->alerts());

        // Une alerte deja lue reste dans l'historique, meme si sa garde est supprimee.
        $this->markAllRead();
        $this->cares->delete($care);
        self::assertSame([$this->line('07:00', true)], $this->alerts());
    }

    public function testTwoUnreadAlertsOfTheSameCareBecomeOneWhenTheCareChanges(): void
    {
        $care = $this->care('07:00', '08:05');
        $this->generator->generateCareNotificationsFor($this->user);
        $this->entityManager->persist((new UserNotification())->setUser($this->user)->setDedupeKey('care_upcoming:' . $care->getPublicId() . ':2026-11-29')->setKind('calendar')->setTitle('Garde imminente')->setMessage('Ancienne alerte.'));
        $this->entityManager->flush();

        $this->cares->replace($care, $this->moment('07:15'), $this->moment('08:05'), 0);
        self::assertSame([$this->line('07:15', false)], $this->alerts());
    }

    private function care(string $start, string $end): Care
    {
        return $this->cares->create($this->user, $this->nanny, $this->moment($start), $this->moment($end), 0)[0];
    }

    private function moment(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->day . ' ' . $time);
    }

    private function line(string $time, bool $read): string
    {
        return sprintf('%s | Une garde avec Anne Durand débute le %s à %s.', $read ? 'lue' : 'non lue', (new \DateTimeImmutable($this->day))->format('d/m/Y'), $time);
    }

    private function markAllRead(): void
    {
        foreach ($this->entityManager->getRepository(UserNotification::class)->findBy(['user' => $this->user]) as $alert) {
            $alert->markRead();
        }
        $this->entityManager->flush();
    }

    /** @return list<string> */
    private function alerts(): array
    {
        $alerts = $this->entityManager->getRepository(UserNotification::class)->findBy(['user' => $this->user], ['id' => 'ASC']);

        return array_map(static fn (UserNotification $alert): string => sprintf('%s | %s', $alert->isRead() ? 'lue' : 'non lue', $alert->getMessage()), $alerts);
    }
}
