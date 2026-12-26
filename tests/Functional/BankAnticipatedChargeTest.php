<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\BankTransactionSplit;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Repository\BankReportingRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankAnticipatedChargeManager;
use App\Service\BankAnticipatedChargeReader;
use App\Service\BankBudgetEvolution;
use App\Service\BankDebtCapacityService;
use App\Service\BankEncryptionService;
use App\Service\BankIncomingService;
use App\Service\BankLoanCalculator;
use App\Service\BankPayPeriods;
use App\Service\BankStatisticsService;
use App\Service\BankTransactionManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Charges anticipees: une reservation par periode de paie, remplacee par la depense rattachee, supprimee
 * en fin de periode, « N'aura pas lieu », annuelle dans le mois choisi, comptee partout.
 */
final class BankAnticipatedChargeTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private BankAccount $current;
    private BankAccount $joint;
    private BankAccount $savings;
    private BankCategory $hair;
    private BankCategory $food;
    private BankRecurringRule $salary;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->today = new \DateTimeImmutable('today');
        $this->user = (new User())->setUsername('anticipated')->setEmail('anticipated@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->current = $this->account('Courant', BankAccount::TYPE_CURRENT);
        $this->joint = $this->account('Joint', BankAccount::TYPE_CURRENT);
        $this->savings = $this->account('Livret', BankAccount::TYPE_SAVINGS);
        $this->hair = (new BankCategory())->setUser($this->user)->setName('Coiffure')->setType(BankCategory::TYPE_EXPENSE);
        $this->food = (new BankCategory())->setUser($this->user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($this->hair);
        $this->entityManager->persist($this->food);
        // Salaire le 25, repere des periodes de paie.
        $this->salary = (new BankRecurringRule())->setUser($this->user)->setAccount($this->current)->setEncryptedLabel($this->encrypt('Salaire'))
            ->setSignedAmount(2000)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2025-01-25'))->setActive(true)->setSalaryReference(true);
        $this->entityManager->persist($this->salary);
        $this->entityManager->flush();
        $this->periods()->reset();
    }

    public function testPayPeriodsRunFromSalaryToTheDayBeforeTheNextOne(): void
    {
        $periods = $this->periods();
        $december = $periods->forKey($this->user, '2026-12');
        self::assertSame(['2026-11-25', '2026-12-24'], [$december['start']->format('Y-m-d'), $december['end']->format('Y-m-d')]);
        self::assertSame('2027-01', $periods->forDate($this->user, new \DateTime('2026-12-25'))['key']);
        self::assertSame('2026-12', $periods->forDate($this->user, new \DateTime('2026-12-24'))['key']);

        // Salaire de janvier verse le 23: la periode de janvier se termine le 22, la suivante commence le 23.
        $moved = $this->tx(new \DateTimeImmutable('2027-01-23'), 2000, BankTransaction::STATUS_PLANNED)->setRecurringRule($this->salary)->setOccurrenceDate(new \DateTime('2027-01-25'));
        $moved->setType(BankTransaction::TYPE_INCOME);
        $this->entityManager->flush();
        $periods->reset();
        self::assertSame('2027-01-22', $periods->forKey($this->user, '2027-01')['end']->format('Y-m-d'));
        self::assertSame('2027-01-23', $periods->forKey($this->user, '2027-02')['start']->format('Y-m-d'));
        self::assertSame('2027-02', $periods->forDate($this->user, new \DateTime('2027-01-24'))['key']);

        // Sans repere de salaire: le revenu recurrent mensuel le plus eleve borne les periodes (ici le salaire, plus
        // gros que l'allocation du 5), et l'accueil suit le meme revenu.
        $allowance = (new BankRecurringRule())->setUser($this->user)->setAccount($this->current)->setEncryptedLabel($this->encrypt('Allocation'))
            ->setSignedAmount(300)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2025-01-05'))->setActive(true);
        $this->entityManager->persist($allowance);
        $this->salary->setSalaryReference(false);
        $this->entityManager->flush();
        $periods->reset();
        self::assertSame(BankPayPeriods::BASIS_INCOME, $periods->basis($this->user));
        self::assertSame('2027-01-23', $periods->forKey($this->user, '2027-02')['start']->format('Y-m-d'));
        self::assertSame('2027-02-24', $periods->forKey($this->user, '2027-02')['end']->format('Y-m-d'));
        self::assertSame('2027-02-25', $this->statistics()->nextSalaryDate($this->user, new \DateTimeImmutable('2027-02-01'))?->format('Y-m-d'), "L'accueil suit le meme revenu, pas l'allocation du 5.");

        // Sans revenu recurrent mensuel: le mois civil.
        $this->salary->setActive(false);
        $allowance->setActive(false);
        $this->entityManager->flush();
        $periods->reset();
        self::assertSame(BankPayPeriods::BASIS_CALENDAR, $periods->basis($this->user));
        $calendar = $periods->forKey($this->user, '2027-02');
        self::assertSame(['2027-02-01', '2027-02-28'], [$calendar['start']->format('Y-m-d'), $calendar['end']->format('Y-m-d')]);
    }

    public function testACreatedChargeReservesEachPeriodAndTheRemainingToLiveCountsIt(): void
    {
        $before = $this->statistics()->summary($this->user, $this->today)['reste_a_vivre'];
        $charge = $this->charge(30.0);

        $reservations = $this->reservations($charge);
        $horizon = $this->reader()->horizon($this->user, $this->today);
        self::assertCount(4, $reservations, 'Periode en cours et trois suivantes.');
        self::assertSame(array_column($horizon, 'key'), array_map(static fn (BankTransaction $t): string => (string) $t->getAnticipatedPeriod(), $reservations));
        self::assertSame($horizon[0]['end']->format('Y-m-d'), $reservations[0]->getDate()->format('Y-m-d'), 'Datee de la veille du salaire.');
        self::assertSame(-30.0, $reservations[0]->getAmount());
        self::assertSame(BankTransaction::STATUS_PLANNED, $reservations[0]->getStatus());
        self::assertSame($before - 30.0, $this->statistics()->summary($this->user, $this->today)['reste_a_vivre']);

        // Sa date atteinte, elle reste prevue: elle attend la depense.
        $reservations[0]->setDate(\DateTime::createFromImmutable($this->today));
        $this->entityManager->flush();
        static::getContainer()->get(BankTransactionManager::class)->realizeDuePlanned($this->user);
        self::assertSame(BankTransaction::STATUS_PLANNED, $reservations[0]->getStatus());
        self::assertSame($before - 30.0, $this->statistics()->summary($this->user, $this->today)['reste_a_vivre'], 'Encore en attente aujourd\'hui: toujours comptee.');
    }

    public function testAnAttachedExpenseReplacesTheReservationOncePerPeriod(): void
    {
        $charge = $this->charge(30.0);
        $current = $this->reader()->horizon($this->user, $this->today)[0];
        $expense = $this->tx($this->today, -32.0, BankTransaction::STATUS_REAL, $this->joint);
        $this->manager()->link($this->user, $expense, $charge);

        self::assertSame($current['key'], $expense->getAnticipatedPeriod(), 'Depuis un autre compte courant.');
        self::assertNotContains($current['key'], array_map(static fn (BankTransaction $t): ?string => $t->getAnticipatedPeriod(), $this->reservations($charge)));
        self::assertCount(3, $this->reservations($charge));

        $second = $this->tx($this->today, -15.0);
        try {
            $this->manager()->link($this->user, $second, $charge);
            self::fail('Une seule depense par periode.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('déjà une dépense rattachée', $exception->getMessage());
        }
        try {
            $this->manager()->validate($this->user, $charge, $this->today, $this->savings, true);
            self::fail('Compte d\'epargne refuse.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('compte courant', $exception->getMessage());
        }

        // Detachee: la reservation revient, la periode n'etant pas terminee.
        $this->manager()->link($this->user, $expense, null);
        self::assertNull($expense->getAnticipatedCharge());
        self::assertCount(4, $this->reservations($charge));
    }

    public function testALateExpenseCanStillBeAttachedToAPastPeriod(): void
    {
        $charge = $this->charge(30.0, new \DateTimeImmutable('2025-01-01'));
        $previous = $this->periods()->forKey($this->user, BankPayPeriods::shift($this->reader()->horizon($this->user, $this->today)[0]['key'], -1));
        $late = $this->tx($previous['start'], -28.0);
        $this->manager()->link($this->user, $late, $charge);
        self::assertSame($previous['key'], $late->getAnticipatedPeriod());

        $this->expectException(\InvalidArgumentException::class);
        $this->manager()->link($this->user, $this->tx($previous['end'], -10.0), $charge);
    }

    public function testNotHappeningRemovesTheReservationAndCanBeUndone(): void
    {
        $charge = $this->charge(30.0);
        $horizon = $this->reader()->horizon($this->user, $this->today);
        $this->manager()->skip($this->user, $charge, $horizon[0]['key']);
        self::assertCount(3, $this->reservations($charge));
        self::assertSame('skipped', $this->reader()->overview($this->user, $this->today)['rows'][0]['cells'][0]['state']);

        $this->manager()->unskip($this->user, $charge, $horizon[0]['key']);
        self::assertCount(4, $this->reservations($charge));

        // Archiver la reservation d'une periode a venir revient au meme.
        $future = $this->reservations($charge)[2];
        static::getContainer()->get(BankTransactionManager::class)->archive($this->user, $future);
        $this->entityManager->flush();
        self::assertCount(3, $this->reservations($charge));
        self::assertSame('skipped', $this->reader()->overview($this->user, $this->today)['rows'][0]['cells'][2]['state']);

        try {
            $this->manager()->skip($this->user, $charge, BankPayPeriods::shift($horizon[0]['key'], -1));
            self::fail('Une periode terminee ne se modifie plus.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('est terminée', $exception->getMessage());
        }
    }

    public function testAReservationWithoutExpenseIsDeletedWhenItsPeriodEnds(): void
    {
        $charge = $this->charge(30.0);
        $current = $this->reader()->horizon($this->user, $this->today)[0];
        $first = $this->reservations($charge)[0];
        $id = $first->getId();

        $counts = $this->manager()->synchronize($this->user, $current['end']->modify('+1 day'));
        self::assertSame(1, $counts['removed']);
        self::assertSame(1, $counts['created'], 'La quatrieme periode suivante est reservee.');
        $this->entityManager->clear();
        self::assertNull(static::getContainer()->get(BankTransactionRepository::class)->find($id), 'Supprimee, sans trace.');
    }

    public function testAYearlyChargeIsExpectedInItsMonthOnlyCountedWholeInTheChartAndATwelfthInTheTiles(): void
    {
        $horizon = $this->reader()->horizon($this->user, $this->today);
        $target = $horizon[2]['key'];
        $before = $this->build();
        $indicatorsBefore = $this->indicators();
        $charge = $this->charge(120.0, null, (int) substr($target, 5, 2));

        self::assertSame([$target], array_map(static fn (BankTransaction $t): ?string => $t->getAnticipatedPeriod(), $this->reservations($charge)));
        $after = $this->build();
        foreach ($after['months'] as $index => $key) {
            $delta = round($after['total']['charges'][$index] - $before['total']['charges'][$index], 2);
            // Chaque annee dans son mois, a partir de la periode en cours; rien dans le passe.
            $expected = $key >= $horizon[0]['key'] && substr($key, 5, 2) === substr($target, 5, 2) ? 120.0 : 0.0;
            self::assertSame($expected, $delta, 'Mois ' . $key);
        }
        self::assertSame(10.0, round($this->indicators()['fixed_charges'] - $indicatorsBefore['fixed_charges'], 2));

        $this->expectExceptionMessageMatches('/attendue dans la période de paie qui se termine en/');
        $this->manager()->validate($this->user, $charge, $horizon[0]['start'], $this->current, true);
    }

    public function testThePastCountsTheAttachedExpenseInTheMonthOfItsPeriod(): void
    {
        $charge = $this->charge(30.0, new \DateTimeImmutable('2025-01-01'));
        $period = $this->periods()->forDate($this->user, $this->today->modify('-2 months'));
        $expense = $this->tx($period['start'], -35.0);
        $this->manager()->link($this->user, $expense, $charge);

        $data = $this->build();
        $periodMonth = array_search($period['key'], $data['months'], true);
        $paidMonth = array_search($period['start']->format('Y-m'), $data['months'], true);
        self::assertNotSame($periodMonth, $paidMonth);
        self::assertSame(35.0, (float) $data['total']['charges'][$periodMonth]);
        self::assertSame(0.0, (float) $data['total']['charges'][$paidMonth]);

        // « Votre rythme depuis la paie »: une depense rattachee n'est pas une depense courante.
        $totals = static::getContainer()->get(BankReportingRepository::class)->irregularTotals($this->user, $period['start'], $period['end']);
        self::assertSame(0.0, $totals['expense']);
    }

    /**
     * Une liste de comptes non vide limite les totaux et le detail a ces comptes; une liste vide donne zero, null les
     * prend tous.
     */
    public function testCurrentSpendingIsLimitedToTheGivenAccounts(): void
    {
        $day = new \DateTimeImmutable('2026-03-10');
        $this->tx($day, -40.0);
        $this->tx($day, -7.0, account: $this->joint);
        $this->tx($day, -5.0, account: $this->joint)->setSource(BankTransaction::SOURCE_KIDCARE);
        $this->tx($day, -100.0, account: $this->savings);
        $this->entityManager->flush();
        $reporting = static::getContainer()->get(BankReportingRepository::class);
        [$from, $to] = [new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31')];
        [$current, $joint, $hair] = [(int) $this->current->getId(), (int) $this->joint->getId(), (int) $this->hair->getId()];

        $expected = [[[$current], 40.0, 0.0], [[$joint], 12.0, 5.0], [[$current, $joint], 52.0, 5.0], [null, 152.0, 5.0]];
        foreach ($expected as [$accounts, $expense, $nanny]) {
            self::assertSame($expense, $reporting->irregularTotals($this->user, $from, $to, $accounts)['expense']);
            self::assertSame(['categories' => ['2026-03' => [$hair => $expense]], 'nanny' => $nanny], $reporting->irregularDetail($this->user, $from, $to, $accounts));
        }
        self::assertSame(0.0, $reporting->irregularTotals($this->user, $from, $to, [])['expense']);
        self::assertSame(['categories' => [], 'nanny' => 0.0], $reporting->irregularDetail($this->user, $from, $to, []));
    }

    public function testSuggestionsAndBankLinesProposeTheChargeButNeverAttachAlone(): void
    {
        self::assertTrue(BankAnticipatedChargeReader::labelsClose('Coiffeur', 'CB COIFFURE MARIE 12/11'));
        self::assertFalse(BankAnticipatedChargeReader::labelsClose('Coiffeur', 'CB LIDL 12/11'));
        $charge = $this->charge(30.0);

        $byCategory = $this->reader()->suggestions($this->user, 'Salon', $this->hair, $this->today, $this->current);
        self::assertSame([['même catégorie']], array_column($byCategory, 'reasons'));
        self::assertSame([], $this->reader()->suggestions($this->user, 'Lidl', $this->food, $this->today, $this->current));

        $incoming = static::getContainer()->get(BankIncomingService::class);
        $lines = [new BankIncomingLine($this->today, -30.0, 'CB COIFFURE MARIE'), new BankIncomingLine($this->today, -30.0, 'COIFFURE MARIE BIS')];
        $plan = $incoming->plan($this->user, $this->current, $lines);
        self::assertSame(BankIncomingService::ACTION_CREATE, $plan[0]['action'], 'La reservation de meme montant n\'est pas « rapprochee ».');
        self::assertSame($charge, $plan[0]['anticipated']['charge'] ?? null);
        self::assertNull($plan[1]['anticipated'], 'Une seule proposition par periode.');

        $incoming->apply($this->user, $this->current, $lines, [0 => ['anticipated' => false]], 'Test');
        $this->entityManager->flush();
        self::assertCount(4, $this->reservations($charge), 'Case decochee: rien n\'est rattache.');

        $result = $incoming->apply($this->user, $this->current, [new BankIncomingLine($this->today, -31.0, 'CB COIFFURE')], [0 => ['anticipated' => true]], 'Test');
        $this->entityManager->flush();
        self::assertSame(1, $result['anticipated']);
        self::assertCount(3, $this->reservations($charge));
    }

    public function testAReservationCarryingASplitIsArchivedInsteadOfDeleted(): void
    {
        $charge = $this->charge(30.0);
        $reservation = $this->reservations($charge)[0];
        $plain = $this->reservations($charge)[1];
        $split = (new BankTransactionSplit())->setTransaction($reservation)->setUser($this->user)->setCategory($this->hair)
            ->setEncryptedLabel($this->encrypt('Coupe'))->setAmount(-30);
        $this->entityManager->persist($split);
        $this->entityManager->flush();
        [$id, $plainId] = [$reservation->getId(), $plain->getId()];

        $this->manager()->skip($this->user, $charge, (string) $reservation->getAnticipatedPeriod());
        $this->manager()->skip($this->user, $charge, (string) $plain->getAnticipatedPeriod());
        self::assertCount(2, $this->reservations($charge));
        $this->entityManager->clear();
        $kept = $this->entityManager->getRepository(BankTransaction::class)->find($id);
        self::assertNotNull($kept, 'La ventilation reste consultable dans les Archives.');
        self::assertTrue($kept->isArchived());
        self::assertCount(1, $this->entityManager->getRepository(BankTransactionSplit::class)->findBy(['transaction' => $id]));
        self::assertNull($this->entityManager->getRepository(BankTransaction::class)->find($plainId), 'Sans rien de joint: supprimee, sans trace.');
    }

    public function testTheImportTicksOnlyACloseLabelAndPrefersItToTheSameCategory(): void
    {
        $charge = $this->charge(30.0);
        // Une operation passee « Operation » en Coiffure: l'import range « OPERATION PHARMACIE » en Coiffure aussi.
        $this->tx($this->today->modify('-40 days'), -12.0);
        $incoming = static::getContainer()->get(BankIncomingService::class);

        $alone = $incoming->plan($this->user, $this->current, [new BankIncomingLine($this->today, -12.0, 'OPERATION PHARMACIE')]);
        self::assertSame($this->hair, $alone[0]['category']);
        self::assertSame($charge, $alone[0]['anticipated']['charge'] ?? null, 'Meme categorie: proposee...');
        self::assertFalse($alone[0]['anticipated']['checked'] ?? null, '... mais pas cochee.');

        $both = $incoming->plan($this->user, $this->current, [new BankIncomingLine($this->today, -12.0, 'OPERATION PHARMACIE'), new BankIncomingLine($this->today, -30.0, 'CB COIFFURE MARIE')]);
        self::assertNull($both[0]['anticipated'], 'La ligne au libelle proche passe devant, meme plus loin dans le fichier.');
        self::assertSame($charge, $both[1]['anticipated']['charge'] ?? null);
        self::assertTrue($both[1]['anticipated']['checked'] ?? null);
    }

    /**
     * L'annulation d'un import conserve une operation non modifiee liee a une piece jointe ou a une charge anticipee.
     */
    public function testUndoingAnImportKeepsAnAttachmentAndAnAnticipatedCharge(): void
    {
        $charge = $this->charge(30.0);
        $lines = [
            new BankIncomingLine($this->today, -30.0, 'CB COIFFURE MARIE'),
            new BankIncomingLine($this->today, -41.0, 'FACTURE JOINTE'),
            new BankIncomingLine($this->today, -42.0, 'FACTURE RETIREE'),
            new BankIncomingLine($this->today, -43.0, 'SANS RIEN'),
        ];
        $applied = static::getContainer()->get(BankIncomingService::class)->apply($this->user, $this->current, $lines, [0 => ['anticipated' => true]], 'releve.csv');
        $this->entityManager->flush();
        self::assertSame([4, 1], [$applied['created'], $applied['anticipated']]);
        $operations = [];
        foreach ($this->entityManager->getRepository(BankTransaction::class)->findBy(['importBatch' => $applied['batch']]) as $operation) {
            $operations[(int) $operation->getAbsoluteAmount()] = $operation;
        }
        $attachments = static::getContainer()->get(\App\Service\BankAttachmentManager::class);
        foreach ([41, 42] as $amount) {
            $path = (string) tempnam(sys_get_temp_dir(), 'pj');
            file_put_contents($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
            $attachment = $attachments->attach($this->user, $operations[$amount], new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'facture.pdf', 'application/pdf', null, true));
            @unlink($path);
            $this->entityManager->flush();
            if ($amount === 42) {
                $attachments->archive($this->user, $attachment);
            }
        }
        $this->entityManager->flush();
        $undo = static::getContainer()->get(\App\Service\BankImportUndoService::class);
        foreach ($operations as $operation) {
            self::assertSame($operation->getImportedStateHash(), $undo->fingerprint($operation), 'Restée telle qu\'importée.');
        }

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/bank/import');
        $form = $page->filter('form[action$="/bank/imports/' . $applied['batch']->getPublicId() . '/undo"]');
        $this->client->submit($form->form());
        $flashes = json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('2 opérations créées par cet import archivées ; 2 opérations conservées', implode(' ', array_merge(...array_values($flashes))));
        self::assertStringContainsString('pièce jointe', (string) $form->attr('data-confirm-text-value'));
        $archived = [];
        foreach ($operations as $amount => $operation) {
            $stored = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['publicId' => $operation->getPublicId()]);
            $archived[$amount] = [$stored?->isArchived(), $stored?->getAnticipatedCharge()?->getId() === $charge->getId()];
        }
        ksort($archived);
        self::assertSame([30 => [false, true], 41 => [false, false], 42 => [true, false], 43 => [true, false]], $archived);
    }

    /** L'annulation d'un import conserve une operation convertie en virement interne ou attribuee a une personne. */
    public function testUndoingAnImportKeepsATransferAndAnAssignedPerson(): void
    {
        $owner = (new \App\Entity\BankHouseholdMember())->setUser($this->user)->setName('Titulaire');
        $other = (new \App\Entity\BankHouseholdMember())->setUser($this->user)->setName('Autre');
        $this->entityManager->persist($owner);
        $this->entityManager->persist($other);
        // La personne par defaut du compte est posee par l'import: elle ne compte pas comme une attribution.
        $this->current->setDefaultMember($owner);
        $this->entityManager->flush();
        $lines = array_map(fn (float $amount): BankIncomingLine => new BankIncomingLine($this->today, -$amount, 'LIGNE ' . (int) $amount), [51.0, 52.0, 53.0, 54.0]);
        $applied = static::getContainer()->get(BankIncomingService::class)->apply($this->user, $this->current, $lines, [], 'releve.csv');
        $this->entityManager->flush();
        $operations = [];
        foreach ($this->entityManager->getRepository(BankTransaction::class)->findBy(['importBatch' => $applied['batch']]) as $operation) {
            self::assertSame($owner, $operation->getMember());
            $operations[(int) $operation->getAbsoluteAmount()] = $operation;
        }
        $mirror = static::getContainer()->get(\App\Service\BankTransferManager::class)->convertToTransfer($this->user, $operations[51], $this->savings);
        $manager = static::getContainer()->get(\App\Service\BankTransactionManager::class);
        $manager->assignMany($this->user, [$operations[52]], $other);
        $manager->assignMany($this->user, [$operations[53]], null);
        $this->entityManager->flush();

        $this->client->loginUser($this->user);
        $form = $this->client->request('GET', '/bank/import')->filter('form[action$="/bank/imports/' . $applied['batch']->getPublicId() . '/undo"]');
        self::assertStringContainsString('attribuées à une personne ou converties en virement interne', (string) $form->attr('data-confirm-text-value'));
        $this->client->submit($form->form());
        $flashes = json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('1 opération créée par cet import archivée ; 3 opérations conservées, car modifiées, ventilées, attribuées à une personne ou converties en virement interne depuis', implode(' ', array_merge(...array_values($flashes))));
        $archived = [];
        foreach ([...$operations, 'mirror' => $mirror] as $operation) {
            $archived[] = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['publicId' => $operation->getPublicId()])?->isArchived();
        }
        self::assertSame([false, false, false, true, false], $archived);
    }

    /**
     * L'annulation d'un import archive une operation verifiee par l'import seul et conserve celle reverifiee a la main,
     * seule ou en lot.
     */
    public function testUndoingAnImportKeepsAnOperationVerifiedByHand(): void
    {
        $lines = array_map(fn (float $amount): BankIncomingLine => new BankIncomingLine($this->today, -$amount, 'LIGNE ' . (int) $amount), [61.0, 62.0, 63.0, 64.0]);
        $applied = static::getContainer()->get(BankIncomingService::class)->apply($this->user, $this->current, $lines, [], 'releve.csv');
        $this->entityManager->flush();
        $operations = [];
        foreach ($this->entityManager->getRepository(BankTransaction::class)->findBy(['importBatch' => $applied['batch']]) as $operation) {
            self::assertTrue($operation->isVerified());
            $operations[(int) $operation->getAbsoluteAmount()] = $operation;
        }
        // Les dates sont enregistrees a la seconde: la verification manuelle porte une seconde posterieure a celle du
        // lot.
        sleep(1);
        $manager = static::getContainer()->get(\App\Service\BankTransactionManager::class);
        foreach ([61, 62, 63] as $amount) {
            $manager->setVerification($this->user, $operations[$amount], false);
        }
        $manager->setVerification($this->user, $operations[61], true);
        $manager->verifyMany($this->user, [$operations[62]]);
        $this->entityManager->flush();

        $this->client->loginUser($this->user);
        $form = $this->client->request('GET', '/bank/import')->filter('form[action$="/bank/imports/' . $applied['batch']->getPublicId() . '/undo"]');
        self::assertStringContainsString('celles dont vous avez vous-même retiré puis remis la vérification', (string) $form->attr('data-confirm-text-value'));
        $this->client->submit($form->form());
        $flashes = json_decode((string) $this->client->followRedirect()->filter('#flash-messages')->attr('data-flashes'), true, 512, JSON_THROW_ON_ERROR);
        $message = implode(' ', array_merge(...array_values($flashes)));
        self::assertStringContainsString('2 opérations créées par cet import archivées ; 2 opérations conservées', $message);
        self::assertStringContainsString('vérifiées à la main après l\'import', $message);
        $archived = [];
        foreach ($operations as $amount => $operation) {
            $archived[$amount] = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['publicId' => $operation->getPublicId()])?->isArchived();
        }
        ksort($archived);
        self::assertSame([61 => false, 62 => false, 63 => true, 64 => true], $archived);
    }

    public function testThePagesAndTheOperationForm(): void
    {
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/bank/anticipated-charges');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="bank_anticipated_charge"]')->form([
            'bank_anticipated_charge[label]' => 'Coiffeur',
            'bank_anticipated_charge[amount]' => '30',
            'bank_anticipated_charge[account]' => $this->choice($crawler, 'bank_anticipated_charge[account]', 'Courant'),
            'bank_anticipated_charge[category]' => $this->choice($crawler, 'bank_anticipated_charge[category]', 'Coiffure'),
            'bank_anticipated_charge[frequency]' => BankAnticipatedCharge::FREQUENCY_MONTHLY,
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/bank/anticipated-charges');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Coiffeur', $crawler->filter('table')->text());
        self::assertCount(4, $crawler->filter('table tbody tr')->first()->filter('form[action*="/skip"]'));

        $crawler = $this->client->request('GET', '/bank/transactions/new');
        $field = $crawler->filter('select[name="bank_transaction[anticipatedCharge]"]');
        self::assertCount(1, $field);
        $this->client->request('GET', '/bank/anticipated-charges/suggest', ['label' => 'Coiffure', 'date' => $this->today->format('Y-m-d')]);
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Coiffeur', $json['suggestions'][0]['label'] ?? null);

        $form = $crawler->filter('form[name="bank_transaction"]')->form([
            'bank_transaction[type]' => BankTransaction::TYPE_EXPENSE,
            'bank_transaction[label]' => 'Coiffure',
            'bank_transaction[amount]' => '33',
            'bank_transaction[date]' => $this->today->format('Y-m-d'),
            'bank_transaction[account]' => $this->choice($crawler, 'bank_transaction[account]', 'Joint'),
            'bank_transaction[anticipatedCharge]' => $field->filter('option')->eq(1)->attr('value'),
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(['Opération créée et rattachée à la charge anticipée « Coiffeur ».'], $this->successMessages($this->client->followRedirect()));
        $this->entityManager->clear();
        $linked = static::getContainer()->get(BankTransactionRepository::class)->findAnticipatedLinked($this->user);
        $expenses = array_values(array_filter($linked, static fn (BankTransaction $t): bool => !$t->isAnticipatedReservation()));
        self::assertCount(1, $expenses);
        self::assertSame(-33.0, $expenses[0]->getAmount());
        self::assertCount(3, array_filter($linked, static fn (BankTransaction $t): bool => $t->isAnticipatedReservation()));

        $reservation = array_values(array_filter($linked, static fn (BankTransaction $t): bool => $t->isAnticipatedReservation()))[0];
        $crawler = $this->client->request('GET', '/bank/transactions/' . $reservation->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Réservation de la charge anticipée', $crawler->text());
        self::assertCount(0, $crawler->filter('form[action*="/archive"]'), 'Pas d\'archivage: « N\'aura pas lieu » a la place.');
        $this->client->request('GET', '/bank/transactions/' . $expenses[0]->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action$="/anticipated-detach"]');

        $crawler = $this->client->request('GET', '/bank/transactions/new');
        $this->client->submit($crawler->filter('form[name="bank_transaction"]')->form([
            'bank_transaction[type]' => BankTransaction::TYPE_EXPENSE,
            'bank_transaction[label]' => 'Boulangerie',
            'bank_transaction[amount]' => '4',
            'bank_transaction[date]' => $this->today->format('Y-m-d'),
            'bank_transaction[account]' => $this->choice($crawler, 'bank_transaction[account]', 'Joint'),
        ]));
        self::assertSame(['Opération créée.'], $this->successMessages($this->client->followRedirect()));
    }

    /** @return list<string> messages de confirmation transmis a la page */
    private function successMessages(\Symfony\Component\DomCrawler\Crawler $crawler): array
    {
        return json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true)['success'] ?? [];
    }

    public function testAPayPeriodEndingNextMonthCountsInThatMonth(): void
    {
        // Le 28/11, avec un salaire le 25: la periode en cours va du 25/11 au 24/12, elle compte en decembre.
        $today = new \DateTimeImmutable('2026-11-28');
        $this->charge(30.0, new \DateTimeImmutable('2026-11-01'));

        $horizon = $this->reader()->horizon($this->user, $today);
        self::assertSame(['2026-12', '2026-11-25', '2026-12-24'], [$horizon[0]['key'], $horizon[0]['start']->format('Y-m-d'), $horizon[0]['end']->format('Y-m-d')]);
        self::assertSame('2026-12', $this->reader()->overview($this->user, $today)['periods'][0]['key']);

        $overview = static::getContainer()->get(BankLoanCalculator::class)->overview($this->user);
        $data = static::getContainer()->get(BankBudgetEvolution::class)->build($this->user, $overview, $this->indicators(), $today);
        $at = array_flip($data['months']);
        self::assertSame(0.0, $data['total']['charges'][$at['2026-11']], 'Novembre: aucune période de la charge ne s\'y termine.');
        self::assertSame(30.0, $data['total']['charges'][$at['2026-12']], 'Décembre: la réservation de la période, comptée une fois.');
        self::assertSame(30.0, $data['total']['charges'][$at['2027-06']], 'Plus loin: le montant de la charge, une fois par mois.');
        self::assertTrue($data['has_anticipated']);
    }

    public function testEditingAReservationIsCheckedBeforeAnythingIsSaved(): void
    {
        $charge = $this->charge(30.0);
        $reservation = $this->reservations($charge)[0];
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/bank/transactions/' . $reservation->getPublicId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ne passe jamais en réelle toute seule', $crawler->text());
        $form = $crawler->filter('form[name="bank_transaction"]')->form([
            'bank_transaction[account]' => $this->choice($crawler, 'bank_transaction[account]', 'Livret'),
            'bank_transaction[amount]' => '45',
        ]);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('ne se rattache qu\'à une dépense d\'un compte courant', $this->client->getCrawler()->text());

        $this->entityManager->clear();
        $stored = static::getContainer()->get(BankTransactionRepository::class)->findOneBy(['publicId' => $reservation->getPublicId()]);
        self::assertNotNull($stored);
        self::assertSame(-30.0, $stored->getAmount(), 'Rien n\'est enregistré.');
        self::assertSame('Courant', static::getContainer()->get(BankEncryptionService::class)->decrypt((string) $stored->getAccount()?->getEncryptedName()));
    }

    private function charge(float $amount, ?\DateTimeImmutable $start = null, ?int $month = null): BankAnticipatedCharge
    {
        return $this->manager()->create($this->user, [
            'label' => 'Coiffeur',
            'amount' => $amount,
            'account' => $this->current,
            'category' => $this->hair,
            'frequency' => $month !== null ? BankAnticipatedCharge::FREQUENCY_YEARLY : BankAnticipatedCharge::FREQUENCY_MONTHLY,
            'month' => $month,
            'startDate' => $start ?? $this->today,
            'endDate' => null,
            'member' => null,
        ]);
    }

    /** @return list<BankTransaction> reservations de la charge, par periode */
    private function reservations(BankAnticipatedCharge $charge): array
    {
        $list = array_values(array_filter(
            static::getContainer()->get(BankTransactionRepository::class)->findAnticipatedReservations($this->user),
            static fn (BankTransaction $t): bool => $t->getAnticipatedCharge()?->getId() === $charge->getId(),
        ));
        usort($list, static fn (BankTransaction $a, BankTransaction $b): int => strcmp((string) $a->getAnticipatedPeriod(), (string) $b->getAnticipatedPeriod()));

        return $list;
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $overview = static::getContainer()->get(BankLoanCalculator::class)->overview($this->user);

        return static::getContainer()->get(BankBudgetEvolution::class)->build($this->user, $overview, $this->indicators(), $this->today);
    }

    /** @return array<string, mixed> */
    private function indicators(): array
    {
        $overview = static::getContainer()->get(BankLoanCalculator::class)->overview($this->user);

        return static::getContainer()->get(BankDebtCapacityService::class)->indicators($this->user, $overview, $this->today);
    }

    private function choice(\Symfony\Component\DomCrawler\Crawler $crawler, string $name, string $label): string
    {
        foreach ($crawler->filter('select[name="' . $name . '"] option') as $option) {
            if ($option instanceof \DOMElement && str_starts_with(trim($option->textContent), $label)) {
                return $option->getAttribute('value');
            }
        }
        self::fail('Option introuvable: ' . $label);
    }

    private function account(string $name, string $type): BankAccount
    {
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt($name))->setType($type)->setInitialBalance(1000)
            ->setInitialBalanceDate(new \DateTime('2025-01-01'));
        $this->entityManager->persist($account);

        return $account;
    }

    private function tx(\DateTimeImmutable $date, float $amount, string $status = BankTransaction::STATUS_REAL, ?BankAccount $account = null): BankTransaction
    {
        $transaction = (new BankTransaction())->setUser($this->user)->setAccount($account ?? $this->current)->setDate(\DateTime::createFromImmutable($date))
            ->setEncryptedLabel($this->encrypt('Operation'))->setSignedAmount($amount)->setStatus($status)->setCategory($amount < 0 ? $this->hair : null);
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        return $transaction;
    }

    private function manager(): BankAnticipatedChargeManager
    {
        return static::getContainer()->get(BankAnticipatedChargeManager::class);
    }

    private function reader(): BankAnticipatedChargeReader
    {
        return static::getContainer()->get(BankAnticipatedChargeReader::class);
    }

    private function periods(): BankPayPeriods
    {
        return static::getContainer()->get(BankPayPeriods::class);
    }

    private function statistics(): BankStatisticsService
    {
        return static::getContainer()->get(BankStatisticsService::class);
    }

    private function encrypt(string $value): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($value);
    }
}
