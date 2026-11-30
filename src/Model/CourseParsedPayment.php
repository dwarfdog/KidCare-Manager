<?php

namespace App\Model;

/**
 * Une partie du reglement lue sur un ticket (carte, especes, bon d'achat...).
 */
final class CourseParsedPayment
{
    public const KIND_CARD = 'card';
    public const KIND_CASH = 'cash';
    public const KIND_VOUCHER = 'voucher';
    public const KIND_LOYALTY = 'loyalty';
    public const KIND_MEAL_VOUCHER = 'meal_voucher';
    public const KIND_OTHER = 'other';

    public const KINDS = [self::KIND_CARD, self::KIND_CASH, self::KIND_VOUCHER, self::KIND_LOYALTY, self::KIND_MEAL_VOUCHER, self::KIND_OTHER];

    public function __construct(
        public readonly string $label,
        public readonly float $amount,
        public readonly string $kind = self::KIND_OTHER,
    ) {
    }
}
