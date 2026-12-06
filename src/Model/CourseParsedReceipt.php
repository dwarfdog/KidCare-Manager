<?php

namespace App\Model;

final class CourseParsedReceipt
{
    /**
     * @param CourseParsedLine[]    $lines
     * @param CourseParsedPayment[] $payments
     */
    public function __construct(
        public readonly ?string $storeNameGuess,
        public readonly ?\DateTimeImmutable $date,
        public readonly ?float $total,
        public readonly array $lines,
        public readonly array $payments = [],
        public readonly ?string $chain = null,
        public readonly ?string $country = null,
        public readonly string $format = 'generic',
        /** @var string[] remarques a montrer a la relecture (fichier qui contient plusieurs tickets...) */
        public readonly array $warnings = [],
    ) {
    }

    /** Somme reellement payee d'apres les lignes lues (remises deduites). */
    public function paidSum(): float
    {
        return round(array_sum(array_map(static fn (CourseParsedLine $line): float => $line->paid(), $this->lines)), 2);
    }

    /**
     * Note d'une lecture, pour choisir entre plusieurs lectures du meme fichier: 0 sans ligne, 2 quand
     * les lignes tombent juste avec le total lu, entre les deux selon l'ecart.
     */
    public function quality(): float
    {
        if ($this->lines === []) {
            return 0.0;
        }
        if ($this->total === null || $this->total <= 0) {
            return 0.1;
        }
        if ($this->balanced()) {
            return 2.0;
        }

        return 1.0 + max(0.0, 1.0 - abs($this->paidSum() - $this->total) / $this->total) * 0.99;
    }

    /** Vrai quand un total a ete lu et que les lignes lues y tombent juste. */
    public function balanced(): bool
    {
        return $this->total !== null && $this->lines !== [] && abs($this->paidSum() - $this->total) < 0.005;
    }
}
