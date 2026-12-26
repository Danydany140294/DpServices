<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Http\JsonRequest;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * LOT 3 : durée de connexion sans activité, selon le rôle.
 * Agent : 12 h (un ménage peut être long, le téléphone reste dans la poche).
 * Propriétaire et admin : 2 h. Un compte qui a les deux rôles garde la durée la plus courte.
 * Le nettoyage des fichiers de session (framework.yaml, gc_maxlifetime) garde 12 h au plus.
 * LOT 9.5 a : pour l'agent, le cookie de session dure 12 h (renouvelé à chaque passage) au lieu de
 * s'effacer à la fermeture de l'application. La déconnexion détruit la session sur le serveur et un compte
 * désactivé est coupé à la requête suivante (UserDeactivationService) : le cookie ne sert alors plus à rien.
 */
final class SessionIdleTimeoutSubscriber implements EventSubscriberInterface
{
    public const SESSION_KEY = '_dp_derniere_activite';
    public const AGENT_SECONDS = 12 * 3600;
    public const OTHER_SECONDS = 2 * 3600;

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Après le pare-feu (8) et la coupure des comptes désactivés (7).
        return [KernelEvents::REQUEST => ['onKernelRequest', 6], KernelEvents::RESPONSE => ['onKernelResponse', -1010]];
    }

    public static function limitFor(User $user): int
    {
        $roles = $user->getRoles();
        if (\in_array('ROLE_ADMIN', $roles, true) || \in_array('ROLE_OWNER', $roles, true)) {
            return self::OTHER_SECONDS;
        }

        return \in_array('ROLE_CLEANER', $roles, true) ? self::AGENT_SECONDS : self::OTHER_SECONDS;
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasSession()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $session = $request->getSession();
        $now = $this->clock->now()->getTimestamp();
        $last = $session->get(self::SESSION_KEY);
        if (\is_int($last) && $now - $last > self::limitFor($user)) {
            $this->security->logout(false);
            $event->setResponse(JsonRequest::wants($request)
                ? new JsonResponse(JsonRequest::loginPayload(), Response::HTTP_UNAUTHORIZED)
                : new RedirectResponse($this->urls->generate('app_login', ['expiree' => 1])));

            return;
        }
        $session->set(self::SESSION_KEY, $now);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasSession(false)) {
            return;
        }
        $session = $request->getSession();
        $user = $this->security->getUser();
        // La session vient d'être enregistrée par SessionListener (priorité -1000) : on se fie à son identifiant.
        if ('' === $session->getId() || !$user instanceof User || self::AGENT_SECONDS !== self::limitFor($user)) {
            return;
        }
        $event->getResponse()->headers->setCookie(Cookie::create(
            $session->getName(),
            $session->getId(),
            $this->clock->now()->getTimestamp() + self::AGENT_SECONDS,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }
}
