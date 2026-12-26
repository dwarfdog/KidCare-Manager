<?php

namespace App\Service\Course;

/**
 * Montant sans categorie active de la Banque: famille rattachee a une categorie archivee, ou montant sans famille alors
 * que le compte n'a pas de categorie par defaut active. Levee avant toute ecriture: l'ecran de relecture affiche le
 * montant et un champ de choix; en traitement automatique, le ticket reste a relire.
 */
final class CourseBankCategoryMissing extends \DomainException
{
    /**
     * @param list<string> $archived noms des categories archivees concernees
     * @param float        $rest     part de $amount qui vient du reste de l'operation, qu'aucun ticket ne porte
     */
    public function __construct(string $message, public readonly float $amount, public readonly array $archived = [], public readonly float $rest = 0.0)
    {
        parent::__construct($message);
    }
}
