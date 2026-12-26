<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Demo\DemoSite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Partie 4 : un visiteur ne peut pas bloquer la démonstration (actif seulement si DemoSite::actif()).
 *
 * - Mots de passe : « mot de passe oublié », réinitialisation et activation refusés.
 * - Comptes de démo : ni modification, ni suppression, ni désactivation, ni nouveau lien, ni anonymisation.
 * - Fichiers envoyés (photos, import) : jamais enregistrés, pour qu'aucun visiteur ne montre ses images
 *   aux suivants ; le reste du formulaire est enregistré et un message l'explique.
 * - Toutes les réponses portent « X-Robots-Tag: noindex » : la démo n'est jamais indexée.
 */
final class DemoGuardSubscriber implements EventSubscriberInterface
{
    public const MESSAGE_MDP = 'Démonstration : les mots de passe et les e-mails des comptes ne se changent pas. Choisissez un rôle sur la page de connexion.';
    public const MESSAGE_COMPTE = 'Démonstration : ce compte sert à tous les visiteurs, il ne peut être ni modifié, ni désactivé, ni supprimé. Créez un compte pour essayer.';
    public const MESSAGE_FICHIER = 'Démonstration : les photos et fichiers envoyés ne sont pas enregistrés, pour que personne ne voie ceux des autres visiteurs. Le reste est enregistré.';

    private const ROUTES_MDP = ['app_forgot_password', 'app_reset_password', 'app_activation'];
    private const ROUTES_COMPTE = ['app_user_edit', 'app_user_delete', 'app_user_toggle', 'app_user_send_activation', 'app_personal_data_anonymize'];

    public function __construct(
        private readonly DemoSite $demo,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Après le routeur (32) et le pare-feu (8) : la route et l'utilisateur sont connus.
        return [KernelEvents::REQUEST => ['onRequest', 4], KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST') || !$this->demo->actif()) {
            return;
        }
        $route = (string) $request->attributes->get('_route');

        if (\in_array($route, self::ROUTES_MDP, true)) {
            $event->setResponse($this->refus($request, self::MESSAGE_MDP, 'app_login'));

            return;
        }
        if (\in_array($route, self::ROUTES_COMPTE, true)) {
            $cible = $this->em->find(User::class, (int) $request->attributes->get('id'));
            if ($this->demo->estCompteDemo($cible)) {
                $event->setResponse($this->refus($request, self::MESSAGE_COMPTE, 'app_users'));
            }

            return;
        }
        if (0 === \count(array_filter($request->files->all()))) {
            return;
        }
        if ('app_cleaner_photo_upload' === $route) {
            // Le téléphone de l'agent garde la photo visible avec la raison (refus définitif).
            $event->setResponse(new JsonResponse(['ok' => false, 'final' => true, 'message' => self::MESSAGE_FICHIER], 422));

            return;
        }
        $request->files->replace([]);
        $this->flash($request, 'warning', self::MESSAGE_FICHIER);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && $this->demo->actif()) {
            $event->getResponse()->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }
    }

    private function refus(Request $request, string $message, string $route): RedirectResponse
    {
        $this->flash($request, 'error', $message);

        return new RedirectResponse($this->urls->generate($route));
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }
}
