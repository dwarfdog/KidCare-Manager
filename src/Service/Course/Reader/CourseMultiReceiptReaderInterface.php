<?php

namespace App\Service\Course\Reader;

use App\Model\CourseParsedReceipt;

/**
 * Lecteur d'une forme de ticket dont un meme fichier peut porter plusieurs tickets a la suite (la bande
 * Auchan Drive de deux commandes retirees ensemble, chacune avec son paiement).
 */
interface CourseMultiReceiptReaderInterface extends CourseReceiptReaderInterface
{
    /**
     * @param string[] $lines
     * @return list<CourseParsedReceipt> un ticket par bloc, dans l'ordre du fichier; jamais vide
     */
    public function readAll(array $lines): array;
}
