<?php

namespace App\Controller;

use App\Service\AccountActivationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique où le titulaire d'un compte choisit son mot de passe (décision 7).
 */
class ActivationController extends AbstractController
{
    use CsrfGuardTrait;

    private const MIN_LENGTH = 12;

    #[Route('/activation/{token}', name: 'app_activation', requirements: ['token' => '[A-Za-z0-9_-]{20,100}'], methods: ['GET', 'POST'])]
    public function activate(string $token, Request $request, AccountActivationService $activation): Response
    {
        $user = $activation->findUserByToken($token);
        if (null === $user) {
            return $this->noCache($this->render('security/activation_invalid.html.twig', [], new Response('', Response::HTTP_NOT_FOUND)));
        }

        $error = null;
        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('activation', $request);
            $password = (string) $request->request->get('password', '');
            $confirm = (string) $request->request->get('password_confirm', '');

            if (mb_strlen($password) < self::MIN_LENGTH) {
                $error = sprintf('Le mot de passe doit contenir au moins %d caractères.', self::MIN_LENGTH);
            } elseif (mb_strlen($password) > 4096) {
                $error = 'Mot de passe trop long.';
            } elseif (!hash_equals($password, $confirm)) {
                $error = 'Les deux mots de passe ne correspondent pas.';
            } else {
                $activation->activate($user, $password);
                $this->addFlash('success', 'Compte activé. Vous pouvez vous connecter.');

                return $this->redirectToRoute('app_login');
            }
        }

        $response = $this->render('security/activation.html.twig', [
            'firstname' => $user->getFirstname(),
            'email' => $user->getEmail(),
            'error' => $error,
            'min_length' => self::MIN_LENGTH,
        ], new Response('', null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));

        return $this->noCache($response);
    }

    private function noCache(Response $response): Response
    {
        // Le jeton est dans l'URL : ne jamais le transmettre à un autre site ni le mettre en cache.
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
