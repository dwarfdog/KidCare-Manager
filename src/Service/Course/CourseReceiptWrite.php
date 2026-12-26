<?php

namespace App\Service\Course;

/**
 * Action qui ecrit dans un ticket: elle attend les verrous d'ecriture avant de le charger (voir
 * App\EventSubscriber\CourseReceiptWriteSubscriber).
 *
 * Sans effet sur une requete GET.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class CourseReceiptWrite
{
    /** Attribut de la requete: message a montrer quand les verrous sont restes pris et que l'action garde sa saisie. */
    public const BUSY = '_course_receipt_busy';

    /**
     * @param string $receipt   parametre de la route, ou champ envoye, qui porte l'identifiant public du ticket
     * @param bool   $keepsForm vrai: l'action est appelee meme sans verrou, avec BUSY, pour reafficher la saisie sans rien ecrire
     */
    public function __construct(
        public readonly string $receipt = 'publicId',
        public readonly bool $keepsForm = false,
    ) {
    }
}
