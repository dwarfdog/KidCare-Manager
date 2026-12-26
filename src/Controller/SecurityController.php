<?php

namespace App\Controller;

use App\EventSubscriber\SecondStepSubscriber;
use App\Security\SessionExpiredEntryPoint;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

#[Route(path: '/', name: 'app_')]
class SecurityController extends AbstractController
{
    #[Route(path: 'login', name: 'login')]
    public function login(Request $request, AuthenticationUtils $authenticationUtils): Response
    {
        // Dit une fois, sur une page vraiment affichee: une page demandee d'avance ne l'efface pas.
        $codeExpired = $request->hasPreviousSession() && $request->getSession()->has(SecondStepSubscriber::EXPIRED);
        if ($codeExpired && !SessionExpiredEntryPoint::isUnseen($request)) {
            $request->getSession()->remove(SecondStepSubscriber::EXPIRED);
        }
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
            'code_expired' => $codeExpired,
        ]);
    }

    #[Route(path: 'logout', name: 'logout')]
    public function logout(): void
    {
        throw new \LogicException('Logout is handled by the security firewall.');
    }
}
