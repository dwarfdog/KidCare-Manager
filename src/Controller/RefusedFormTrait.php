<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Formulaires envoyes a une autre adresse que celle de leur page. */
trait RefusedFormTrait
{
    /**
     * Reaffiche la page d'un formulaire refuse, avec le motif (message deja ajoute) et la saisie, que la page recoit
     * dans son argument $typed. L'adresse, le menu et les reglages restent ceux de la page.
     *
     * @param string                $action methode de ce controleur qui affiche la page
     * @param string                $route  nom de sa route
     * @param array<string, string> $path   parametres de cette route
     * @param array<string, string> $query  reglages de la page
     * @param array<string, string|array<string>> $more ce qui designe le formulaire parmi ceux de la page, et ses listes saisies
     */
    private function refusedForm(Request $request, string $action, string $route, array $path = [], array $query = [], array $more = []): Response
    {
        return $this->forward(self::class . '::' . $action, $path + [
            '_route' => $route,
            '_route_params' => $path,
            'typed' => $more + array_filter($request->request->all(), 'is_scalar'),
        ], $query);
    }
}
