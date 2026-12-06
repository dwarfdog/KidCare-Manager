<?php

namespace App\Service;

use App\Entity\SchoolHolidayPeriod;
use App\Repository\SchoolHolidayPeriodRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vacances scolaires d'une zone, d'apres le calendrier public de l'Education nationale
 * (data.education.gouv.fr, jeu "fr-en-calendrier-scolaire"). Une copie locale est gardee en base:
 * l'application fonctionne sans connexion, et seule la zone est transmise lors d'une mise a jour.
 */
final class SchoolHolidayProvider
{
    private const ENDPOINT = 'https://data.education.gouv.fr/api/explore/v2.1/catalog/datasets/fr-en-calendrier-scolaire/records';
    /** Une academie par zone suffit: toutes les academies d'une zone ont les memes dates. */
    private const ACADEMY = ['A' => 'Lyon', 'B' => 'Strasbourg', 'C' => 'Paris'];
    private const REFRESH_DAYS = 30;

    public function __construct(
        private readonly SchoolHolidayPeriodRepository $periods,
        private readonly EntityManagerInterface $entityManager,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /** @return SchoolHolidayPeriod[] */
    public function between(?string $zone, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $zone !== null && isset(self::ACADEMY[$zone]) ? $this->periods->findBetween($zone, $from, $to) : [];
    }

    public function isHoliday(?string $zone, \DateTimeInterface $day): bool
    {
        return $this->between($zone, $day, $day) !== [];
    }

    /** Vrai s'il n'y a pas de copie, si elle date, ou si elle ne couvre plus les six mois a venir. */
    public function needsRefresh(string $zone): bool
    {
        $last = $this->periods->lastFetch($zone);
        $end = $this->periods->latestEnd($zone);

        return $last === null
            || $last < new \DateTimeImmutable('-' . self::REFRESH_DAYS . ' days')
            || $end === null
            || $end < new \DateTimeImmutable('+6 months');
    }

    /**
     * Telecharge le calendrier de la zone et remplace la copie locale.
     *
     * @return int nombre de periodes enregistrees
     *
     * @throws \RuntimeException si le calendrier officiel ne repond pas ou ne contient rien d'exploitable
     */
    public function refresh(string $zone): int
    {
        if (!isset(self::ACADEMY[$zone])) {
            throw new \InvalidArgumentException('Zone scolaire inconnue.');
        }
        try {
            $response = $this->httpClient->request('GET', self::ENDPOINT, [
                'query' => [
                    'where' => sprintf('zones="Zone %s" and location="%s" and end_date >= date\'%s\'', $zone, self::ACADEMY[$zone], (new \DateTimeImmutable('-1 year'))->format('Y-m-d')),
                    'order_by' => 'start_date',
                    'limit' => 100,
                ],
                'timeout' => 15,
            ]);
            $rows = $response->toArray()['results'] ?? [];
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Le calendrier scolaire officiel n\'a pas pu être téléchargé.', 0, $exception);
        }

        $parsed = self::parse($rows);
        if ($parsed === []) {
            throw new \RuntimeException('Le calendrier scolaire officiel n\'a renvoyé aucune période exploitable.');
        }
        $this->periods->deleteZone($zone);
        foreach ($parsed as $row) {
            $this->entityManager->persist(new SchoolHolidayPeriod($zone, $row['label'], $row['start'], $row['end'], $row['year']));
        }
        $this->entityManager->flush();

        return count($parsed);
    }

    /**
     * Lit les enregistrements officiels. Les dates y sont donnees a minuit, heure de Paris: le debut est le
     * premier jour sans classe, la fin est le jour de la reprise (donc exclu).
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<array{label: string, start: \DateTime, end: \DateTime, year: ?string}>
     */
    public static function parse(array $rows): array
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $periods = [];
        foreach ($rows as $row) {
            // Les lignes "Enseignants" doublent celles des eleves avec d'autres dates.
            if (!in_array((string) ($row['population'] ?? '-'), ['-', 'Élèves'], true)) {
                continue;
            }
            try {
                $start = (new \DateTimeImmutable((string) ($row['start_date'] ?? '')))->setTimezone($paris);
                $end = (new \DateTimeImmutable((string) ($row['end_date'] ?? '')))->setTimezone($paris);
            } catch (\Throwable) {
                continue;
            }
            $label = trim((string) ($row['description'] ?? 'Vacances scolaires'));
            $first = new \DateTime($start->format('Y-m-d'));
            if ($end->format('Y-m-d') > $start->format('Y-m-d')) {
                $last = new \DateTime($end->modify('-1 day')->format('Y-m-d'));
            } elseif (str_starts_with(mb_strtolower($label), 'début des vacances d')) {
                // Seul le debut de l'ete est publie a l'avance: les classes ne reprennent jamais avant septembre.
                $label = 'Vacances d\'Été';
                $last = new \DateTime($start->format('Y') . '-08-31');
            } else {
                $last = clone $first;
            }
            $key = $first->format('Y-m-d') . '|' . $last->format('Y-m-d');
            $periods[$key] = ['label' => $label, 'start' => $first, 'end' => $last, 'year' => isset($row['annee_scolaire']) ? (string) $row['annee_scolaire'] : null];
        }
        ksort($periods);
        // L'ete complet (publie avec l'annee suivante) remplace son annonce provisoire.
        $summers = [];
        foreach ($periods as $key => $period) {
            if (mb_strtolower($period['label']) === 'vacances d\'été') {
                $year = $period['start']->format('Y');
                if (isset($summers[$year])) {
                    $previous = $periods[$summers[$year]];
                    $keep = $period['end'] > $previous['end'] ? $key : $summers[$year];
                    unset($periods[$keep === $key ? $summers[$year] : $key]);
                    $summers[$year] = $keep;
                } else {
                    $summers[$year] = $key;
                }
            }
        }

        return array_values($periods);
    }
}
