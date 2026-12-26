<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankHouseholdMember;
use App\Entity\Care;
use App\Entity\CareAbsence;
use App\Entity\CareTemplate;
use App\Entity\MonthlyPayment;
use App\Entity\Nanny;
use App\Entity\NannyAssignment;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyRepository;
use App\Service\BankForecastService;
use App\Service\CareCycleGenerator;
use App\Service\CareManager;
use App\Service\CareStatusSynchronizer;
use App\Service\KidCarePaymentLedger;
use App\Service\KidCareReportService;
use App\Service\MonthlyPaymentCalculator;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use App\Twig\KidCareExtension;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Partie Nounou: semaines fixes, fiche et reglages, prevision en banque, indisponibilites,
 * rattachement, bilan annuel.
 */
final class KidCareFeaturesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private Nanny $nanny;

    protected function setUp(): void
    {
        $this->client = static::createClient();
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
    }

    public function testACycleCreatesItsWeeksOnceAndLeavesHolidaysAndUnavailabilitiesAlone(): void
    {
        $this->user->setAlsaceMoselle(true);
        $everyMorning = $this->template('Matins', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '07:00', '08:00');
        $wednesdayEvening = $this->template('Mercredi soir', ['wednesday'], '17:00', '18:00');
        $absence = (new CareAbsence())->setUser($this->user)->setNanny($this->nanny)->setType(CareAbsence::TYPE_NANNY_ABSENCE)
            ->setStartsAt(new \DateTimeImmutable('2026-12-15 00:00'))->setEndsAt(new \DateTimeImmutable('2026-12-16 00:00'));
        $this->entityManager->persist($absence);
        $assignment = $this->assignment()
            ->setWeekMode(NannyAssignment::WEEK_CYCLE)
            ->setCycle([[$everyMorning->getPublicId()], [$wednesdayEvening->getPublicId()]])
            ->setCycleStart(new \DateTime('2026-12-14'))
            ->setCycleWeeksAhead(3)
            ->setCycleSkipHolidays(true);
        $this->entityManager->flush();
        $generator = static::getContainer()->get(CareCycleGenerator::class);
        $monday = new \DateTimeImmutable('2026-12-14 06:00');

        // Semaine du 14: 4 matins (mardi indisponible). Semaine du 21: le mercredi soir. Semaine du 28: 4 matins (1er
        // janvier ferie).
        self::assertSame(9, $generator->generate($this->user, $assignment, $monday));
        $days = array_map(static fn (Care $care): string => $care->getDate()->format('m-d') . ' ' . $care->getStartTime()->format('H:i'), $this->cares('2026-12-14', '2027-01-10'));
        self::assertSame(['12-14 07:00', '12-16 07:00', '12-17 07:00', '12-18 07:00', '12-23 17:00', '12-28 07:00', '12-29 07:00', '12-30 07:00', '12-31 07:00'], $days);
        self::assertSame(1, $generator->weekNumber($assignment, new \DateTimeImmutable('2026-12-30')));
        self::assertSame(2, $generator->weekNumber($assignment, new \DateTimeImmutable('2026-12-23')));

        // Relancee le meme jour, la tache ne cree rien de plus.
        self::assertSame(0, $generator->generate($this->user, $assignment, $monday));

        // Une garde retiree a la main ne revient pas.
        static::getContainer()->get(CareManager::class)->delete($this->cares('2026-12-28', '2026-12-28')[0]);
        $this->entityManager->flush();
        self::assertSame(0, $generator->generate($this->user, $assignment, $monday->modify('+1 day')));
        self::assertCount(8, $this->cares('2026-12-14', '2027-01-10'));

        // La semaine suivante, une seule semaine de plus est preparee: celle du 4 janvier, deuxieme du cycle.
        self::assertSame(1, $generator->generate($this->user, $assignment, $monday->modify('+7 days')));
        self::assertSame('2027-01-06', $this->cares('2027-01-04', '2027-01-10')[0]->getDate()->format('Y-m-d'));
    }

    public function testWhatIsLeftToPayAppearsInTheBankForecast(): void
    {
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName('Compte courant')->setType(BankAccount::TYPE_CURRENT);
        $this->entityManager->persist($account);
        $this->assignment()->setPaymentAccount($account)->setPaymentDay(5);
        $payment = $this->realizedCareLastMonth();
        $forecast = static::getContainer()->get(BankForecastService::class);
        $today = new \DateTimeImmutable('today');
        $nannyEvents = fn (): array => array_values(array_filter(
            $forecast->events($this->user, $today, $today->modify('+2 months'), [$account]),
            static fn (array $event): bool => $event['kind'] === BankForecastService::KIND_NANNY,
        ));

        // Deux heures a 4,00: 8,00 attendus le 5 de ce mois, ou aujourd'hui si le 5 est passe.
        $events = $nannyEvents();
        self::assertCount(1, $events);
        self::assertSame(-8.0, $events[0]['amount']);
        self::assertStringContainsString('Nounou Anne Durand', $events[0]['label']);
        $fifth = $today->modify('first day of this month')->modify('+4 days');
        self::assertEquals(max($fifth, $today), $events[0]['date']);
        self::assertSame($fifth < $today, str_contains($events[0]['label'], 'en retard'));

        // Un versement diminue d'autant ce qui reste attendu.
        $ledger = static::getContainer()->get(KidCarePaymentLedger::class);
        $ledger->addInstallment($this->user, $payment, 3.0, new \DateTime('today'), 'cash', null);
        $this->entityManager->flush();
        self::assertSame(-5.0, $nannyEvents()[0]['amount']);

        // Mois solde avec 5,00 de moins que le du: le reliquat est attendu avec le mois suivant.
        $ledger->settle($this->user, $payment);
        $this->entityManager->flush();
        $events = $nannyEvents();
        self::assertCount(1, $events);
        self::assertSame(-5.0, $events[0]['amount']);
        self::assertStringContainsString(KidCareExtension::monthLabel($today->format('Y-m')), $events[0]['label']);
        self::assertEquals($today->modify('first day of next month')->modify('+4 days'), $events[0]['date']);
    }

    /** Une saisie refusee se dit avec une phrase de l'application, jamais avec le message d'une erreur de PHP. */
    public function testARefusedDocumentDateIsSaidInPlainFrench(): void
    {
        $this->client->loginUser($this->user);
        $path = '/nanny/' . $this->nanny->getPublicId() . '/documents';
        $pdf = sys_get_temp_dir() . '/document-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($pdf, "%PDF-1.4\n%%EOF\n");
        $crawler = $this->client->request('GET', $path);
        $this->client->request('POST', $path, ['_token' => $crawler->filter('form[method="post"] input[name="_token"]')->first()->attr('value'), 'type' => 'contract', 'expires_at' => '2026-02-31x'], ['document' => new \Symfony\Component\HttpFoundation\File\UploadedFile($pdf, 'contrat.pdf', 'application/pdf', null, true)]);
        @unlink($pdf);
        self::assertStringContainsString('La date d\'expiration n\'est pas valide.', (string) json_encode(json_decode((string) $this->client->getCrawler()->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE));
        self::assertStringNotContainsString('DateTime', (string) $this->client->getResponse()->getContent());
    }

    public function testAnUnavailabilityOffersToCancelTheCaresItCovers(): void
    {
        $day = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $care = static::getContainer()->get(CareManager::class)->create($this->user, $this->nanny, new \DateTimeImmutable($day . ' 08:00'), new \DateTimeImmutable($day . ' 10:00'), 0)[0];
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
        $path = '/care/absences/' . $this->nanny->getPublicId();

        $crawler = $this->client->request('GET', $path);
        $this->client->request('POST', $path, [
            '_token' => $crawler->filter('form[method="post"] input[name="_token"]')->first()->attr('value'),
            'type' => CareAbsence::TYPE_NANNY_ABSENCE,
            'starts_date' => $day,
            'ends_date' => $day,
            'whole_days' => '1',
        ]);
        self::assertResponseRedirects($path);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('1 garde non annulée pendant cette période', $crawler->filter('body')->text());

        $form = $crawler->filter('form[action$="/cancel-cares"]');
        self::assertCount(1, $form);
        $this->client->request('POST', $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects($path);
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('form[action$="/cancel-cares"]'));

        $this->entityManager->clear();
        $care = static::getContainer()->get(CareRepository::class)->find($care->getId());
        self::assertTrue($care->isCancelled());
        self::assertSame(Care::REASON_NANNY_ABSENCE, $care->getNonRealizationReason());
        self::assertFalse($care->isBillable(), 'Periode non remuneree: la garde annulee ne compte plus.');
    }

    public function testADetachedNannyComesBackWithHerHistory(): void
    {
        $payment = $this->realizedCareLastMonth();
        $ledger = static::getContainer()->get(KidCarePaymentLedger::class);
        $ledger->addInstallment($this->user, $payment, 8.0, new \DateTime('today'), 'cash', null);
        $ledger->settle($this->user, $payment);
        $this->entityManager->flush();
        static::getContainer()->get(NannyManager::class)->detach($this->user, $this->nanny);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'famille']);
        self::assertSame([], static::getContainer()->get(NannyRepository::class)->findAssignedToUser($user));
        self::assertNull($this->entityManager->getRepository(Care::class)->findOneBy(['user' => $user])->getNanny());

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/nanny');
        self::assertStringContainsString('Nounous détachées', $crawler->filter('body')->text());
        $form = $crawler->filter('form[action*="/nanny/reattach/"]');
        $this->client->request('POST', $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'famille']);
        $nannies = static::getContainer()->get(NannyRepository::class)->findAssignedToUser($user);
        self::assertCount(1, $nannies);
        foreach ([Care::class, MonthlyPayment::class, NannyRate::class] as $class) {
            self::assertSame($nannies[0]->getPublicId(), $this->entityManager->getRepository($class)->findOneBy(['user' => $user])->getNanny()?->getPublicId(), $class . ' est rendu a la nounou.');
        }
    }

    public function testTheNannySheetSavesItsSettingsAndStartsTheCycle(): void
    {
        $template = $this->template('Matins', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '07:00', '08:00');
        $child = (new BankHouseholdMember())->setUser($this->user)->setName('Léa')->setIsCaredChild(true);
        $this->entityManager->persist($child);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
        $path = '/nanny/' . $this->nanny->getPublicId();

        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Organisation des semaines', $crawler->filter('body')->text());
        self::assertStringContainsString('4,00 € l\'heure', $crawler->filter('body')->text());

        $this->client->request('POST', $path . '/settings', [
            '_token' => $crawler->filter('form[action$="/settings"] input[name="_token"]')->attr('value'),
            'default_child' => $child->getPublicId(),
            'payment_day' => '5',
            'week_mode' => 'cycle',
            'cycle' => [[$template->getPublicId()], ['identifiant-inconnu']],
            'cycle_start' => (new \DateTimeImmutable('monday this week'))->format('Y-m-d'),
            'cycle_weeks_ahead' => '3',
        ]);
        self::assertResponseRedirects($path);

        $this->entityManager->clear();
        $assignment = $this->entityManager->getRepository(NannyAssignment::class)->findOneBy([]);
        self::assertTrue($assignment->usesCycle());
        self::assertSame([[$template->getPublicId()]], $assignment->getCycle(), 'Une semaine sans template connu est ecartee.');
        self::assertSame(5, $assignment->getPaymentDay());
        self::assertSame('Léa', $assignment->getDefaultChild()?->getName());
        $created = $this->entityManager->getRepository(Care::class)->findBy([]);
        self::assertGreaterThanOrEqual(10, count($created), 'Les deux semaines a venir sont entierement preparees.');
        self::assertSame('Léa', $created[0]->getMember()?->getName(), 'L\'enfant par defaut est porte par les gardes creees.');

        // Les autres ecrans concernes.
        foreach (['/' => 'Attendu pour le mois', '/account' => 'Zone scolaire', '/care-template' => 'Appliquer en lot', '/reports/kidcare?child=' . $child->getPublicId() => 'Bilan par année', '/bank/calendar' => 'paiement de nounou'] as $page => $text) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertStringContainsString($text, $crawler->filter('body')->text(), $page);
        }
    }

    public function testSeveralTemplatesAreAppliedOverSeveralWeeksInOneGo(): void
    {
        $mornings = $this->template('Matins', ['monday', 'tuesday'], '07:00', '08:00');
        $evening = $this->template('Mercredi soir', ['wednesday'], '17:00', '18:30');
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/care-template');
        self::assertStringContainsString('2 créneaux · 2,00 h · 8,00 € par semaine', $crawler->filter('body')->text());
        self::assertStringContainsString('1 créneau · 1,50 h · 6,00 € par semaine', $crawler->filter('body')->text());
        $start = new \DateTimeImmutable('monday next week');
        $post = fn () => $this->client->request('POST', '/care-template/apply-batch', [
            '_token' => $crawler->filter('form[action$="/apply-batch"] input[name="_token"]')->attr('value'),
            'templates' => [$mornings->getPublicId(), $evening->getPublicId()],
            'start' => $start->format('Y-m-d'),
            'weeks' => '2',
        ]);
        $post();
        self::assertResponseRedirects();
        self::assertCount(6, $this->entityManager->getRepository(Care::class)->findBy([]));

        // Une seconde application ne double rien.
        $post();
        self::assertCount(6, $this->entityManager->getRepository(Care::class)->findBy([]));
    }

    public function testTheRegionIsSavedOnTheAccountPage(): void
    {
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/account');
        // Sans zone scolaire, aucun appel au calendrier en ligne.
        $this->client->request('POST', '/account/region', [
            '_token' => $crawler->filter('form[action$="/account/region"] input[name="_token"]')->attr('value'),
            'school_zone' => '',
            'alsace_moselle' => '1',
        ]);
        self::assertResponseRedirects('/account');
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'famille']);
        self::assertTrue($user->isAlsaceMoselle());
        self::assertNull($user->getSchoolZone());

        // Le planning annonce alors le Vendredi saint.
        $this->client->request('GET', '/care/events/' . $this->nanny->getPublicId() . '?start=2026-03-30&end=2026-04-06');
        self::assertResponseIsSuccessful();
        $titles = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'start', 'id');
        self::assertArrayHasKey('holiday-2026-04-03', $titles);
    }

    public function testTheYearlySummaryComparesEqualPeriods(): void
    {
        $manager = static::getContainer()->get(CareManager::class);
        foreach ([['2025-03-10', '10:00'], ['2025-11-20', '10:00'], ['2026-03-10', '11:00']] as [$day, $end]) {
            $manager->create($this->user, $this->nanny, new \DateTimeImmutable($day . ' 08:00'), new \DateTimeImmutable($day . ' ' . $end), 0);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CareStatusSynchronizer::class)->synchronize($this->user);
        $this->entityManager->flush();

        $annual = static::getContainer()->get(KidCareReportService::class)->annual($this->user, null, null, new \DateTimeImmutable('2026-06-30'));
        self::assertCount(1, $annual);
        [$current, $previous] = $annual[0]['years'];
        // 2026 arretee au 30 juin (3 h) face au 1er janvier - 30 juin 2025 (2 h), et non a l'annee entiere (4 h).
        self::assertSame([2026, true, 3.0, 12.0], [$current['year'], $current['partial'], $current['hours'], $current['amount']]);
        self::assertSame(['hours' => 2.0, 'amount' => 8.0], $current['previous']);
        self::assertSame(50.0, $current['hoursChange']);
        self::assertSame([2025, false, 4.0, 16.0, null], [$previous['year'], $previous['partial'], $previous['hours'], $previous['amount'], $previous['hoursChange']]);
    }

    public function testTheStatementOfASettledMonthListsInstalmentsAndCarryOvers(): void
    {
        $payment = $this->realizedCareLastMonth();
        $ledger = static::getContainer()->get(KidCarePaymentLedger::class);
        $ledger->addInstallment($this->user, $payment, 5.0, new \DateTime('today'), 'cash', 'Premier versement');
        $ledger->addInstallment($this->user, $payment, 2.5, new \DateTime('today'), 'transfer', null);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
        $base = '/monthly-payment/export/' . $payment->getPublicId();

        // Tant que le mois n'est pas solde, pas de releve.
        $this->client->request('GET', $base . '/csv');
        self::assertResponseRedirects();

        static::getContainer()->get(KidCarePaymentLedger::class)->settle($this->entityManager->getRepository(User::class)->findOneBy([]), $this->entityManager->getRepository(MonthlyPayment::class)->findOneBy([]));
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->request('GET', $base . '/csv');
        self::assertResponseIsSuccessful();
        // Reponse diffusee en flux: son contenu se lit sur la reponse interne du client de test.
        $csv = (string) $this->client->getInternalResponse()->getContent();
        foreach (['"Dû pour ce mois";8,00', 'Versé;7,50', '"Reporté sur le mois suivant";0,50', 'Espèces;"Premier versement";5,00', 'Virement;;2,50', '08:00;10:00;2,00;0;;8,00'] as $expected) {
            self::assertStringContainsString($expected, $csv);
        }

        $this->client->request('GET', $base . '/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    /** @param list<string> $days */
    private function template(string $name, array $days, string $start, string $end): CareTemplate
    {
        $schedule = [];
        foreach (array_keys(CareTemplate::DAYS) as $day) {
            $schedule[$day] = in_array($day, $days, true)
                ? ['isActive' => true, 'slots' => [['startTime' => $start, 'endTime' => $end, 'mealsCount' => 0]]]
                : ['isActive' => false, 'slots' => []];
        }
        $template = (new CareTemplate())->setUser($this->user)->setNanny($this->nanny)->setName($name)->setWeekSchedule($schedule);
        $this->entityManager->persist($template);
        $this->entityManager->flush();

        return $template;
    }

    private function assignment(): NannyAssignment
    {
        $assignment = static::getContainer()->get(NannyAssignmentRepository::class)->findActive($this->user, $this->nanny);
        self::assertInstanceOf(NannyAssignment::class, $assignment);

        return $assignment;
    }

    /** @return list<Care> gardes non archivees de l'intervalle, dans l'ordre */
    private function cares(string $from, string $to): array
    {
        return array_values(static::getContainer()->get(CareRepository::class)->findBetween($this->user, $this->nanny, new \DateTimeImmutable($from), new \DateTimeImmutable($to)));
    }

    /** Deux heures de garde realisees le mois dernier: un mois termine, pas encore solde, de 8,00. */
    private function realizedCareLastMonth(): MonthlyPayment
    {
        $day = (new \DateTimeImmutable('first day of last month'))->modify('+2 days')->format('Y-m-d');
        $care = static::getContainer()->get(CareManager::class)->create($this->user, $this->nanny, new \DateTimeImmutable($day . ' 08:00'), new \DateTimeImmutable($day . ' 10:00'), 0)[0];
        static::getContainer()->get(MonthlyPaymentCalculator::class)->recalculate($this->user, $this->nanny, $care->getMonth());
        $this->entityManager->flush();
        $payment = static::getContainer()->get(MonthlyPaymentRepository::class)->findOneFor($this->user, $this->nanny, (string) $care->getMonth());
        self::assertInstanceOf(MonthlyPayment::class, $payment);
        self::assertSame(8.0, $payment->getTotalAmount());

        return $payment;
    }
}
