<?php

namespace App\Service\Course\Recognition;

use App\Entity\CourseStore;
use App\Model\CourseLineProposal;

/**
 * Les lignes d'un ticket a reconnaitre, avec ce qui est connu du magasin et ce que les sources deja passees ont
 * propose.
 */
final class CourseRecognitionRequest
{
    /**
     * @param array<int, array{label: string, barcode: ?string, quantity: ?float, unit: ?string, unitPrice: ?float}> $lines lignes de produit, par rang
     * @param array<int, list<CourseLineProposal>>                                                                   $known propositions des sources deja passees, par rang
     */
    public function __construct(
        public readonly ?CourseStore $store,
        public readonly ?string $chain,
        public readonly array $lines,
        public readonly array $known = [],
    ) {
    }

    /**
     * Les lignes pour lesquelles aucun article du catalogue n'est encore propose avec au moins cette force:
     * celles qu'une source couteuse a interet a traiter.
     *
     * @return array<int, array{label: string, barcode: ?string, quantity: ?float, unit: ?string, unitPrice: ?float}>
     */
    public function unknown(float $strength = 0.0): array
    {
        return array_filter($this->lines, function (int $index) use ($strength): bool {
            foreach ($this->known[$index] ?? [] as $proposal) {
                if ($proposal->article !== null && $proposal->strength >= $strength) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_KEY);
    }

    /** @param array<int, list<CourseLineProposal>> $known */
    public function withKnown(array $known): self
    {
        return new self($this->store, $this->chain, $this->lines, $known);
    }
}
