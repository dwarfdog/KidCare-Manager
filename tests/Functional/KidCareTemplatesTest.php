<?php

namespace App\Tests\Functional;

use App\Entity\BankHouseholdMember;
use App\Entity\Care;
use App\Entity\CareSlotPreset;
use App\Entity\CareTemplate;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use App\Repository\CareSlotPresetRepository;
use App\Repository\NannyAssignmentRepository;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Page "Modeles" de la partie Nounou: tableau des vignettes, semaines types en grille, sous-onglets.
 */
final class KidCareTemplatesTest extends WebTestCase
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

    public function testVignettesAreManagedInOneTableSortedByTime(): void
    {
        // Creees dans le desordre: l'affichage suit l'heure de debut, puis l'heure de fin.
        $evening = $this->preset('17:00', '18:15');
        $short = $this->preset('17:00', '17:50');
        $morning = $this->preset('06:45', '08:05');
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/care-template');
        self::assertResponseIsSuccessful();
        self::assertSame(['Vignettes 3', 'Semaines types 0', 'Appliquer en lot'], $crawler->filter('[role="tab"]')->each(static fn (Crawler $tab): string => trim(preg_replace('/\s+/', ' ', $tab->text()))));
        self::assertSame(['06:45', '17:00', '17:00'], $crawler->filter('[data-preset-row] input[name$="[start_time]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertSame(['08:05', '17:50', '18:15'], $crawler->filter('[data-preset-row] input[name$="[end_time]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        // Une seule nounou: pas de colonne "Pour".
        self::assertCount(0, $crawler->filter('[data-preset-row] select'));

        // Un seul envoi: une ligne modifiee, une retiree, une ajoutee, une illisible.
        $token = $crawler->filter('form[action$="/care/presets/batch"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/care/presets/batch', [
            '_token' => $token,
            'rows' => [
                $morning->getPublicId() => ['remove' => '0', 'start_time' => '0645', 'end_time' => '8h', 'meals' => '1', 'label' => 'Matin'],
                $short->getPublicId() => ['remove' => '1', 'start_time' => '17:00', 'end_time' => '17:50', 'meals' => '0', 'label' => ''],
                $evening->getPublicId() => ['remove' => '0', 'start_time' => '17:00', 'end_time' => '18:15', 'meals' => '0', 'label' => ''],
            ],
            'new' => [
                ['start_time' => '1230', 'end_time' => '14:00', 'meals' => '1', 'label' => 'Midi'],
                ['start_time' => '2500', 'end_time' => '08:00', 'meals' => '0', 'label' => ''],
                ['start_time' => '', 'end_time' => '', 'meals' => '0', 'label' => ''],
            ],
        ]);
        self::assertResponseRedirects('/care-template?tab=vignettes');
        $crawler = $this->client->followRedirect();
        $flashes = json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true);
        self::assertStringContainsString('1 ajoutée, 1 modifiée, 1 retirée', $flashes['success'][0]);
        self::assertCount(1, $flashes['error']);
        self::assertStringContainsString('2500', $flashes['error'][0]);

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'famille']);
        $active = static::getContainer()->get(CareSlotPresetRepository::class)->findActive($user);
        self::assertSame(
            ['06:45-08:00 1 Matin', '12:30-14:00 1 Midi', '17:00-18:15 0 '],
            array_map(static fn (CareSlotPreset $preset): string => sprintf('%s-%s %d %s', $preset->getStartTime(), $preset->getEndTime(), $preset->getMealsCount(), $preset->getLabel()), $active),
        );
        // Sans colonne "Pour": une nouvelle vignette vaut pour toutes les nounous, les autres restent comme elles
        // etaient.
        foreach ($active as $preset) {
            self::assertNull($preset->getNanny());
        }

        // Le planning les propose dans le meme ordre; la gestion se fait dans la rubrique Modeles, un lien y mene.
        $crawler = $this->client->request('GET', '/care/planning/' . $this->nanny->getPublicId());
        self::assertSame(['06:45', '12:30', '17:00'], $crawler->filter('[data-preset-start]')->each(static fn (Crawler $chip): string => (string) $chip->attr('data-preset-start')));
        self::assertCount(0, $crawler->filter('[aria-label="Vignettes"] form'));
        self::assertSame('/care-template?tab=vignettes', $crawler->filter('[aria-label="Vignettes"] a:contains("Gérer")')->attr('href'));
        self::assertCount(1, $crawler->filter('[aria-label="Vignettes"] button[data-action="calendar#newPreset"]'));
    }

    public function testWithSeveralNanniesAVignetteCanBelongToOneOfThem(): void
    {
        $paul = (new Nanny())->setFirstname('Paul')->setLastname('Martin');
        static::getContainer()->get(NannyManager::class)->createAndAttach($this->user, $paul);
        $shared = $this->preset('07:00', '08:00');
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/care-template');
        self::assertCount(1, $crawler->filter('[data-preset-row] select'));
        $this->client->request('POST', '/care/presets/batch', [
            '_token' => $crawler->filter('form[action$="/care/presets/batch"] input[name="_token"]')->attr('value'),
            'rows' => [$shared->getPublicId() => ['remove' => '0', 'start_time' => '07:00', 'end_time' => '08:00', 'meals' => '0', 'label' => '', 'nanny' => $paul->getPublicId()]],
            'new' => [['start_time' => '17:00', 'end_time' => '18:00', 'meals' => '0', 'label' => '', 'nanny' => '']],
        ]);
        self::assertResponseRedirects('/care-template?tab=vignettes');

        // Anne ne voit que la vignette commune; Paul voit les deux.
        $starts = fn (Nanny $nanny): array => $this->client->request('GET', '/care/planning/' . $nanny->getPublicId())->filter('[data-preset-start]')->each(static fn (Crawler $chip): string => (string) $chip->attr('data-preset-start'));
        self::assertSame(['17:00'], $starts($this->nanny));
        self::assertSame(['07:00', '17:00'], $starts($paul));
    }

    public function testAWeekTemplateIsBuiltFromTheGridAndADayWithoutSlotStaysOff(): void
    {
        $this->preset('07:00', '08:05');
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/care-template/new');
        self::assertResponseIsSuccessful();
        $config = (string) $crawler->filter('form[name="care_template"]')->attr('x-data');
        self::assertStringStartsWith('templateWeek(', $config);
        self::assertStringContainsString('"start":"07:00","end":"08:05"', $config);

        $values = $crawler->selectButton('Créer')->form()->getPhpValues();
        $values['care_template']['name'] = 'Semaine école';
        $values['care_template']['nanny'] = (string) $this->nanny->getId();
        $post = function (array $week) use ($values): Crawler {
            return $this->client->request('POST', '/care-template/new', $values + ['weekSchedule' => $week]);
        };

        // Horaire illisible: refuse proprement, rien n'est cree.
        $crawler = $post(['monday' => ['isActive' => '1', 'slots' => [['startTime' => 'abc', 'endTime' => '08:05', 'mealsCount' => '0']]]]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('illisible', json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true)['error'][0]);
        // Deux creneaux qui se chevauchent le meme jour: refuse aussi, et la saisie est rendue.
        $crawler = $post(['monday' => ['isActive' => '1', 'slots' => [['startTime' => '07:00', 'endTime' => '08:05', 'mealsCount' => '0'], ['startTime' => '08:00', 'endTime' => '09:00', 'mealsCount' => '0']]]]);
        self::assertStringContainsString('chevauchent', json_decode((string) $crawler->filter('#flash-messages')->attr('data-flashes'), true)['error'][0]);
        self::assertStringContainsString('"startTime":"08:00","endTime":"09:00"', (string) $crawler->filter('form[name="care_template"]')->attr('x-data'));
        self::assertCount(0, $this->entityManager->getRepository(CareTemplate::class)->findAll());

        $post([
            'monday' => ['isActive' => '1', 'slots' => [['startTime' => '17:00', 'endTime' => '18:30', 'mealsCount' => '1'], ['startTime' => '07:00:00', 'endTime' => '08:05', 'mealsCount' => '0']]],
            // Coche sans creneau, ou creneau sans coche: le jour reste sans garde.
            'tuesday' => ['isActive' => '1'],
            'wednesday' => ['isActive' => '0', 'slots' => [['startTime' => '09:00', 'endTime' => '10:00', 'mealsCount' => '0']]],
        ]);
        self::assertResponseRedirects('/care-template?tab=semaines');
        $this->entityManager->clear();
        $template = $this->entityManager->getRepository(CareTemplate::class)->findOneBy(['name' => 'Semaine école']);
        self::assertInstanceOf(CareTemplate::class, $template);
        $week = $template->getWeekSchedule();
        self::assertTrue($week['monday']['isActive']);
        self::assertSame(['07:00', '17:00'], array_values(array_map(static fn (array $slot): string => $slot['startTime'], $this->sorted($week['monday']['slots']))));
        self::assertFalse($week['tuesday']['isActive']);
        self::assertFalse($week['wednesday']['isActive']);
        self::assertSame([], $week['wednesday']['slots']);

        // La page de detail: la semaine en grille et ses chiffres (1,08 h + 1,50 h, 1 repas, a 4 et 2 par unite).
        $crawler = $this->client->request('GET', '/care-template/show/' . $template->getPublicId());
        self::assertResponseIsSuccessful();
        $text = preg_replace('/\s+/', ' ', $crawler->filter('dl')->text());
        self::assertStringContainsString('Jours avec garde 1 sur 7', $text);
        self::assertStringContainsString('2,58 h en 2 créneaux', $text);
        self::assertStringContainsString('12,32 €', $text);
        self::assertStringContainsString('07:00 - 08:05', $crawler->filter('section[aria-label="Semaine type"]')->text());

        // La liste: meme chiffres, dans le sous-onglet des semaines types.
        $crawler = $this->client->request('GET', '/care-template?tab=semaines');
        self::assertSame('true', $crawler->filter('#subtab-semaines')->attr('aria-selected'));
        self::assertStringContainsString('2 créneaux · 2,58 h · 1 repas · 12,32 € par semaine', preg_replace('/\s+/', ' ', $crawler->filter('#panel-semaines')->text()));

        // Le formulaire de modification reprend la semaine enregistree.
        $crawler = $this->client->request('GET', '/care-template/' . $template->getPublicId() . '/edit');
        self::assertStringContainsString('"monday":[{"startTime":"17:00","endTime":"18:30","mealsCount":1},{"startTime":"07:00","endTime":"08:05","mealsCount":0}]', (string) $crawler->filter('form[name="care_template"]')->attr('x-data'));
    }

    public function testAVignetteIsAddedFromThePlanningWithoutLeavingIt(): void
    {
        $child = (new BankHouseholdMember())->setUser($this->user)->setName('Lou')->setIsCaredChild(true);
        $this->entityManager->persist($child);
        static::getContainer()->get(NannyAssignmentRepository::class)->findActive($this->user, $this->nanny)->setDefaultChild($child);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/care/planning/' . $this->nanny->getPublicId());
        self::assertSame($child->getPublicId(), $crawler->filter('[data-controller="calendar"]')->attr('data-calendar-default-child-value'));
        self::assertNotSame('', (string) $crawler->filter('[data-controller="calendar"]')->attr('data-calendar-preset-token-value'));

        // Ajout rapide depuis le planning: la vignette est creee et la page revient sur la meme periode.
        $this->client->request('POST', '/care/presets', [
            '_token' => $crawler->filter('[data-controller="calendar"]')->attr('data-calendar-preset-token-value'),
            'nanny' => $this->nanny->getPublicId(),
            'current_date' => '2027-02-08',
            'start_time' => '0645',
            'end_time' => '0805',
            'meals' => '0',
            'label' => '',
            'all_nannies' => '1',
        ]);
        self::assertResponseRedirects('/care/planning/' . $this->nanny->getPublicId() . '/2027-02-08');
        self::assertCount(1, $this->entityManager->getRepository(CareSlotPreset::class)->findAll());
        self::assertCount(0, $this->entityManager->getRepository(Care::class)->findAll());
    }

    private function preset(string $start, string $end): CareSlotPreset
    {
        $preset = (new CareSlotPreset())->setUser($this->user)->setTimes($start, $end);
        $this->entityManager->persist($preset);

        return $preset;
    }

    /**
     * @param list<array{startTime: string, endTime: string, mealsCount: int}> $slots
     *
     * @return list<array{startTime: string, endTime: string, mealsCount: int}>
     */
    private function sorted(array $slots): array
    {
        usort($slots, static fn (array $a, array $b): int => $a['startTime'] <=> $b['startTime']);

        return $slots;
    }
}
