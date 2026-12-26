<?php

namespace App\Controller\Bank;

use App\Controller\RefusedFormTrait;
use App\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Outils communs aux controleurs du module Bank.
 */
trait BankControllerTrait
{
    use RefusedFormTrait;

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function requireCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
    }

    private function download(string $content, string $mimeType, string $filename): Response
    {
        $fallback = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename), '._-');
        $response = new Response($content);
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('Content-Length', (string) strlen($content));
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $filename,
            $fallback !== '' ? $fallback : 'telechargement',
        ));

        return $response;
    }
}
