<?php

namespace App\Model;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;

/**
 * Une ligne lue sur un ticket. $lineTotal est le montant avant remise (prix normal x quantite) et $discount la remise
 * immediate lue pour cette ligne: le montant paye est $lineTotal - $discount.
 */
final class CourseParsedLine
{
    public function __construct(
        public readonly string $rawLabel,
        public readonly float $quantity = 1.0,
        public readonly string $unit = CourseProduct::UNIT_PIECE,
        public readonly ?float $unitPrice = null,
        public readonly float $lineTotal = 0.0,
        public readonly string $confidence = CourseReceiptLine::CONFIDENCE_LOW,
        public readonly float $discount = 0.0,
        public readonly string $kind = CourseReceiptLine::KIND_PRODUCT,
        public readonly ?string $barcode = null,
    ) {
    }

    /**
     * Vrai quand la quantite et le prix a l'unite lus donnent le montant lu: exactement pour une seule piece, a moins de deux
     * centimes pour plusieurs exemplaires ou une marchandise pesee.
     */
    public static function multiplies(float $quantity, string $unit, float $unitPrice, float $lineTotal): bool
    {
        $single = $unit === CourseProduct::UNIT_PIECE && abs($quantity - 1.0) < 0.0005;

        return abs(round($quantity * $unitPrice, 2) - $lineTotal) < ($single ? 0.005 : 0.02);
    }

    public function paid(): float
    {
        return round($this->lineTotal - $this->discount, 2);
    }
}
