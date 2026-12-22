<?php

namespace App\Controller;

use App\Service\PasswordResetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Partie 2 b : pages publiques « mot de passe oublié ». */
class PasswordResetController extends AbstractController
{
    use CsrfGuardTrait;

    private const MIN_LENGTH = 12;
    public const SAME_ANSWER = 'Si un compte actif existe pour cette adresse, un e-mail vient de lui être envoyé. Le lien est valable %d minutes et ne fonctionne qu\'une fois.';

    #[Route('/mot-de-passe/oublie', name: 'app_forgot_password', methods: ['GET', 'POST'])]
    public function forgot(Request $request, PasswordResetService $reset): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('forgot_password', $request);
            $reset->request((string) $request->request->get('email', ''), (string) $request->getClientIp());
            // Toujours la même réponse : on ne révèle pas si le compte existe.
            $this->addFlash('success', sprintf(self::SAME_ANSWER, PasswordResetService::VALIDITY_MINUTES));

            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/forgot_password.html.twig');
    }

    #[Route('/mot-de-passe/nouveau/{token}', name: 'app_reset_password', requirements: ['token' => '[A-Za-z0-9_-]{20,100}'], methods: ['GET', 'POST'])]
    public function reset(string $token, Request $request, PasswordResetService $reset): Response
    {
        $user = $reset->findUserByToken($token);
        if (null === $user) {
            return $this->noCache($this->render('security/reset_password_invalid.html.twig', [], new Response('', Response::HTTP_NOT_FOUND)));
        }

        $error = null;
        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('reset_password', $request);
            $password = (string) $request->request->get('password', '');
            $confirm = (string) $request->request->get('password_confirm', '');

            if (mb_strlen($password) < self::MIN_LENGTH) {
                $error = sprintf('Le mot de passe doit contenir au moins %d caractères.', self::MIN_LENGTH);
            } elseif (mb_strlen($password) > 4096) {
                $error = 'Mot de passe trop long.';
            } elseif (!hash_equals($password, $confirm)) {
                $error = 'Les deux mots de passe ne correspondent pas.';
            } else {
                $reset->reset($user, $password);
                $this->addFlash('success', 'Mot de passe changé. Vous pouvez vous connecter.');

                return $this->redirectToRoute('app_login');
            }
        }

        return $this->noCache($this->render('security/reset_password.html.twig', [
            'email' => $user->getEmail(),
            'error' => $error,
            'min_length' => self::MIN_LENGTH,
        ], new Response('', null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)));
    }

    private function noCache(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
