<?php

namespace App\Model;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;

/**
 * Une ligne lue sur un ticket. $lineTotal est le montant AVANT remise (prix normal x quantite) et
 * $discount la remise immediate lue pour cette ligne: le montant paye est $lineTotal - $discount.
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

    public function paid(): float
    {
        return round($this->lineTotal - $this->discount, 2);
    }
}
