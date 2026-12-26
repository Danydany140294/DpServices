<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Http\JsonRequest;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Coupe la session d'un compte désactivé pendant qu'il est connecté
 * (décision 10). L'utilisateur est rechargé depuis la base à chaque requête
 * par le pare-feu : on vérifie donc l'état réel du compte.
 */
final class DisabledUserSessionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Juste après le pare-feu (priorité 8).
        return [KernelEvents::REQUEST => ['onKernelRequest', 7]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || $user->isActive()) {
            return;
        }

        $this->security->logout(false);
        // File d'envoi de l'agent (LOT 3) : 401 en JSON, pour que le téléphone garde ses envois.
        $event->setResponse(JsonRequest::wants($event->getRequest())
            ? new JsonResponse(['ok' => false, 'login' => true, 'message' => 'Ce compte est désactivé.'], Response::HTTP_UNAUTHORIZED)
            : new RedirectResponse($this->urlGenerator->generate('app_login')));
    }
}
