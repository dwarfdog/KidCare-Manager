<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\Request;

/**
 * Une demande longue (lecture d'un ticket, service exterieur) rend la session avant de commencer: sans cela, PHP garde
 * son fichier ferme et toutes les autres pages du meme navigateur attendent la fin. Ce qui est ecrit ensuite (messages)
 * la rouvre.
 */
trait FreesSession
{
    private function freeSession(Request $request): void
    {
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }
    }
}
