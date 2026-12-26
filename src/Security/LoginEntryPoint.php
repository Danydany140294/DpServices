<?php

namespace App\Security;

use App\Http\JsonRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Point d'entrée quand il faut se connecter : la page de connexion, comme avant, sauf pour les
 * requêtes JSON de la file d'envoi de l'agent, qui reçoivent un 401 en JSON (LOT 3).
 */
final class LoginEntryPoint implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (JsonRequest::wants($request)) {
            // Symfony a déjà noté cette adresse pour y revenir après la connexion : pour une requête
            // de la file (ex. le jeton), on l'oublie, sinon l'agent atterrirait sur une page JSON.
            if ($request->hasSession()) {
                $this->removeTargetPath($request->getSession(), 'main');
            }

            return new JsonResponse(JsonRequest::loginPayload(), Response::HTTP_UNAUTHORIZED);
        }

        return new RedirectResponse($this->urls->generate('app_login'));
    }
}
