<?php

namespace App\Tests\Unit;

use App\Service\FrenchHolidayCalendar;
use App\Service\SchoolHolidayProvider;
use PHPUnit\Framework\TestCase;

final class FrenchHolidayCalendarTest extends TestCase
{
    public function testMovableHolidaysFollowEaster(): void
    {
        self::assertSame('2026-04-05', FrenchHolidayCalendar::easterSunday(2026)->format('Y-m-d'));
        self::assertSame('2027-03-28', FrenchHolidayCalendar::easterSunday(2027)->format('Y-m-d'));

        $days = (new FrenchHolidayCalendar())->forYear(2026);
        self::assertCount(11, $days);
        foreach (['2026-01-01', '2026-04-06', '2026-05-01', '2026-05-08', '2026-05-14', '2026-05-25', '2026-07-14', '2026-08-15', '2026-11-01', '2026-11-11', '2026-12-25'] as $day) {
            self::assertArrayHasKey($day, $days);
        }
        self::assertArrayNotHasKey('2026-04-03', $days, 'Le Vendredi saint n\'est ferie qu\'en Alsace-Moselle.');
        self::assertArrayNotHasKey('2026-12-26', $days);
    }

    public function testAlsaceMoselleAddsGoodFridayAndSaintStephen(): void
    {
        $calendar = new FrenchHolidayCalendar();
        $days = $calendar->forYear(2026, true);
        self::assertCount(13, $days);
        self::assertArrayHasKey('2026-04-03', $days);
        self::assertArrayHasKey('2026-12-26', $days);
        self::assertSame(array_keys($days), array_values(array_unique(array_keys($days))));

        // Un intervalle a cheval sur deux annees.
        $between = $calendar->between(new \DateTimeImmutable('2026-12-20'), new \DateTimeImmutable('2027-01-05'), true);
        self::assertSame(['2026-12-25', '2026-12-26', '2027-01-01'], array_keys($between));
    }

    public function testSchoolCalendarRowsBecomeWholeDaysInParisTime(): void
    {
        // Format du calendrier officiel: minuit a Paris exprime en UTC; la fin est le jour de la reprise.
        $periods = SchoolHolidayProvider::parse([
            ['description' => 'Vacances de Noël', 'population' => '-', 'start_date' => '2026-12-18T23:00:00+00:00', 'end_date' => '2027-01-03T23:00:00+00:00', 'annee_scolaire' => '2026-2027'],
            ['description' => 'Vacances de Noël', 'population' => 'Enseignants', 'start_date' => '2026-12-19T23:00:00+00:00', 'end_date' => '2027-01-03T23:00:00+00:00', 'annee_scolaire' => '2026-2027'],
            ['description' => "Début des Vacances d'Été", 'population' => 'Élèves', 'start_date' => '2027-07-02T22:00:00+00:00', 'end_date' => '2027-07-02T22:00:00+00:00', 'annee_scolaire' => '2026-2027'],
            ['description' => 'Ligne illisible', 'population' => '-', 'start_date' => 'pas une date', 'end_date' => ''],
        ]);

        self::assertCount(2, $periods);
        self::assertSame(['2026-12-19', '2027-01-03'], [$periods[0]['start']->format('Y-m-d'), $periods[0]['end']->format('Y-m-d')]);
        self::assertSame(['2027-07-03', '2027-08-31'], [$periods[1]['start']->format('Y-m-d'), $periods[1]['end']->format('Y-m-d')]);
    }
}
