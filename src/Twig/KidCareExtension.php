<?php

namespace App\Twig;

use App\Entity\User;
use App\Service\FrenchNumber;
use App\Service\KidCareContext;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Aides d'affichage de la partie Nounou.
 */
final class KidCareExtension extends AbstractExtension
{
    public function __construct(
        private readonly KidCareContext $context,
        private readonly Security $security,
        private readonly \App\Repository\SchoolHolidayPeriodRepository $schoolHolidays,
        private readonly \App\Repository\CareRepository $cares,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('month_label', self::monthLabel(...)),
            new TwigFilter('adjustment_label', self::adjustmentLabel(...)),
            new TwigFilter('care_amount', self::careAmount(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('kidcare_nav', $this->navigation(...)),
            new TwigFunction('school_calendar_status', $this->schoolCalendarStatus(...)),
            new TwigFunction('care_time_suggestions', $this->timeSuggestions(...)),
        ];
    }

    /** "2026-10" devient "octobre 2026"; toute autre valeur est rendue telle quelle. */
    public static function monthLabel(?string $month): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m', (string) $month);
        if ($date === false) {
            return (string) $month;
        }
        $formatter = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'LLLL yyyy');

        return (string) $formatter->format($date);
    }

    /** @return list<string> horaires les plus utilises (HH:MM), proposes en raccourcis dans les champs d'heure */
    public function timeSuggestions(): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->cares->frequentTimes($user) : [];
    }

    /** @return array{fetched: ?\DateTimeImmutable, until: ?\DateTimeImmutable} etat de la copie locale du calendrier scolaire */
    public function schoolCalendarStatus(?string $zone): array
    {
        return $zone === null ? ['fetched' => null, 'until' => null] : ['fetched' => $this->schoolHolidays->lastFetch($zone), 'until' => $this->schoolHolidays->latestEnd($zone)];
    }

    /** Montant exact d'une garde: jusqu'a quatre decimales, deux au minimum (3,325 pour 1,33 h a 2,50). */
    public static function careAmount(float $amount): string
    {
        $text = FrenchNumber::decimal($amount, 4);

        return preg_replace('/0{1,2}$/', '', $text) ?? $text;
    }

    public static function adjustmentLabel(\App\Entity\MonthlyPaymentAdjustment $adjustment): string
    {
        $month = $adjustment->getOriginMonth() !== null ? self::monthLabel($adjustment->getOriginMonth()) : null;

        return match ($adjustment->getKind()) {
            \App\Entity\MonthlyPaymentAdjustment::KIND_SETTLEMENT => 'Écart entre le dû et le versé de ' . $month,
            \App\Entity\MonthlyPaymentAdjustment::KIND_CARE_CHANGE => 'Gardes modifiées après le solde de ' . $month,
            \App\Entity\MonthlyPaymentAdjustment::KIND_ROUNDING => 'Écart de calcul de ' . $month,
            default => (string) ($adjustment->getLabel() ?? 'Régularisation'),
        };
    }

    /** @return array{nannies: array<int, \App\Entity\Nanny>, current: ?\App\Entity\Nanny} */
    public function navigation(): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return ['nannies' => [], 'current' => null];
        }

        return ['nannies' => $this->context->nannies($user), 'current' => $this->context->current($user)];
    }
}
