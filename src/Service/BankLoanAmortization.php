<?php

namespace App\Service;

/**
 * Calculs d'amortissement d'un pret, sans acces aux donnees.
 *
 * Modele: sans taux, chaque echeance retire son montant entier du capital. Avec un taux annuel,
 * les interets du mois (capital restant x taux / 12) sont payes d'abord et seul le reste de
 * l'echeance diminue le capital. La part d'assurance d'une echeance, quand elle est connue, est
 * retiree avant tout: elle ne paie ni interets ni capital.
 */
final class BankLoanAmortization
{
    public static function interest(float $remaining, ?float $annualRate): float
    {
        if ($annualRate === null || $annualRate <= 0.0 || $remaining <= 0.0) {
            return 0.0;
        }

        return round($remaining * $annualRate / 1200, 2);
    }

    /** Part de capital remboursee par une echeance d'un montant donne. */
    public static function capitalPart(float $remaining, ?float $annualRate, float $payment, float $insurance = 0.0): float
    {
        return max(0.0, round(abs($payment) - max(0.0, $insurance) - self::interest($remaining, $annualRate), 2));
    }

    /**
     * Capital restant apres une suite d'echeances realisees.
     *
     * @param list<float> $payments montants des echeances, de la plus ancienne a la plus recente
     */
    public static function remainingAfter(float $capital, ?float $annualRate, array $payments, float $insurance = 0.0): float
    {
        $remaining = max(0.0, $capital);
        foreach ($payments as $payment) {
            $remaining = max(0.0, round($remaining - self::capitalPart($remaining, $annualRate, $payment, $insurance), 2));
        }

        return $remaining;
    }

    /**
     * Nombre d'echeances d'un montant constant necessaires pour solder le capital.
     * Renvoie null quand l'echeance ne couvre pas les interets (le pret ne se rembourse jamais).
     */
    public static function monthsToRepay(float $remaining, float $payment, ?float $annualRate, int $limit = 1200, float $insurance = 0.0): ?int
    {
        if ($remaining <= 0.005) {
            return 0;
        }
        if ($payment <= 0.0) {
            return null;
        }

        $months = 0;
        while ($remaining > 0.005 && $months < $limit) {
            $capital = self::capitalPart($remaining, $annualRate, min($payment, $remaining + self::interest($remaining, $annualRate) + max(0.0, $insurance)), $insurance);
            if ($capital <= 0.0) {
                return null;
            }
            $remaining = round($remaining - $capital, 2);
            ++$months;
        }

        return $remaining > 0.005 ? null : $months;
    }

    /**
     * Taux annuel (en %) qui explique le passage d'un capital constate a un autre, compte tenu des
     * echeances payees entre les deux. Renvoie null si les chiffres sont incoherents (capital amorti
     * superieur aux sommes versees, ou aucune echeance entre les deux constats).
     *
     * @param list<float> $payments montants des echeances payees entre les deux constats
     */
    public static function estimateRate(float $capitalBefore, float $capitalAfter, array $payments, float $insurance = 0.0): ?float
    {
        if ($payments === [] || $capitalBefore <= 0.0 || $capitalAfter < 0.0 || $capitalAfter >= $capitalBefore) {
            return null;
        }
        // Sans interets, le capital baisserait de la totalite des versements: c'est le plancher atteignable.
        if (self::remainingAfter($capitalBefore, null, $payments, $insurance) > $capitalAfter + 0.01) {
            return null;
        }
        $low = 0.0;
        $high = 30.0;
        if (self::remainingAfter($capitalBefore, $high, $payments, $insurance) < $capitalAfter) {
            return null;
        }
        for ($i = 0; $i < 40; ++$i) {
            $middle = ($low + $high) / 2;
            if (self::remainingAfter($capitalBefore, $middle, $payments, $insurance) > $capitalAfter) {
                $high = $middle;
            } else {
                $low = $middle;
            }
        }

        return round(($low + $high) / 2, 2);
    }
}
