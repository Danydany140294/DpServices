<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Vérification CSRF commune : jeton dans le champ "_token" (formulaires) ou
 * dans l'en-tête "X-CSRF-Token" (appels fetch). Jeton absent ou faux → 403.
 */
trait CsrfGuardTrait
{
    private function denyUnlessCsrf(string $tokenId, Request $request): void
    {
        $token = $request->headers->get('X-CSRF-Token') ?? $request->request->get('_token');

        if (!is_string($token) || '' === $token || !$this->isCsrfTokenValid($tokenId, $token)) {
            throw new AccessDeniedHttpException('Jeton de sécurité (CSRF) invalide ou absent.');
        }
    }
}
