<?php

namespace App\Service;

/**
 * Action qui ecrit des operations de la Banque (montant, sens, categorie, ventilation, archivage, suppression), ou qui
 * reunit ou retire des articles portes par des tickets: elle attend le verrou des ecritures de tickets du compte avant
 * de charger quoi que ce soit (voir App\EventSubscriber\BankOperationsWriteSubscriber).
 *
 * Sans effet sur une requete GET.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class BankOperationsWrite
{
    /** @param bool $required faux: l'action est faite meme si le verrou reste pris (envoi des gestes gardes sur un appareil, ajout d'un fichier que la page d'attente ne saurait pas renvoyer) */
    public function __construct(
        public readonly bool $required = true,
    ) {
    }
}
