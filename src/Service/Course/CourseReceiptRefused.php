<?php

namespace App\Service\Course;

/**
 * Saisie refusee a la confirmation d'un ticket.
 *
 * Le champ concerne porte le nom qu'il a dans le formulaire (« lines[3][category] », « payments[0][account] », « store
 * »): la page de relecture y revient. Plusieurs refus d'un meme envoi voyagent ensemble dans $all; message et champ
 * sont alors ceux du premier.
 */
final class CourseReceiptRefused extends \InvalidArgumentException
{
    /** @param non-empty-list<\InvalidArgumentException|\DomainException>|null $all */
    public function __construct(string $message, public readonly string $field, public readonly ?array $all = null)
    {
        parent::__construct($message);
    }

    /** @param non-empty-list<\InvalidArgumentException|\DomainException> $refusals */
    public static function several(array $refusals): self
    {
        return new self($refusals[0]->getMessage(), self::fieldOf($refusals[0]), $refusals);
    }

    /** Champ de la relecture ou se corrige un refus; vide: aucun champ precis. */
    public static function fieldOf(\Throwable $refusal): string
    {
        return match (true) {
            $refusal instanceof self => $refusal->field,
            $refusal instanceof CourseBankCategoryMissing => 'bankCategory',
            default => '',
        };
    }
}
