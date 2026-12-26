<?php

namespace App\Service\Course;

/**
 * L'heure d'un geste fait sur un appareil, en millisecondes a l'horloge du serveur (l'ecart entre les deux horloges est
 * ajoute avant: CourseOfflineReplay::onServerClock()). « Le plus recent l'emporte » compare ces heures-la.
 */
final class CourseDeviceClock
{
    /**
     * Jamais apres l'heure du serveur: un appareil en avance ne bloquerait pas les gestes faits ensuite. Illisible:
     * celle du serveur.
     */
    public static function ms(mixed $at): int
    {
        $now = CourseShopListEditor::nowMs();
        if (!is_string($at) || $at === '') {
            return $now;
        }
        try {
            $ms = (int) (new \DateTimeImmutable($at))->format('Uv');
        } catch (\Throwable) {
            return $now;
        }

        return $ms <= 0 ? $now : min($ms, $now);
    }

    public static function iso(int $ms): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }

    /**
     * Les gestes d'un meme envoi, dans l'ordre ou l'appareil les a faits: l'heure de chacun n'est jamais apres celle du
     * suivant. Une horloge remise a l'heure entre deux gestes ne les inverse pas (la derniere heure est la plus sure:
     * c'est avec elle que l'ecart est calcule).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function inOrder(array $rows): array
    {
        $limit = CourseShopListEditor::nowMs();
        for ($index = count($rows) - 1; $index >= 0; --$index) {
            $limit = min($limit, self::ms($rows[$index]['at'] ?? null));
            $rows[$index] = ['at' => self::iso($limit)] + $rows[$index];
        }

        return $rows;
    }
}
