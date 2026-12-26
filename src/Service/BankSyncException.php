<?php

namespace App\Service;

/**
 * Echec de la synchronisation bancaire dont le message est ecrit pour l'utilisateur. Toute autre panne va au journal du
 * serveur.
 */
final class BankSyncException extends \RuntimeException
{
    public static function shown(\Throwable $exception): string
    {
        return $exception instanceof self || $exception instanceof \InvalidArgumentException
            ? $exception->getMessage() : 'La synchronisation s\'est arrêtée sur une erreur inattendue du serveur. Réessayez dans un moment.';
    }
}
