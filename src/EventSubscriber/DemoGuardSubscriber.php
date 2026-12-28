<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Demo\DemoSite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Partie 4 : un visiteur ne peut pas bloquer la démonstration (actif seulement si DemoSite::actif()).
 *
 * - Mots de passe : « mot de passe oublié », réinitialisation et activation refusés.
 * - Comptes de démo : ni modification, ni suppression, ni désactivation, ni nouveau lien, ni anonymisation.
 * - Fichiers envoyés (photos, import) : jamais enregistrés, pour qu'aucun visiteur ne montre ses images
 *   aux suivants ; le reste du formulaire est enregistré et un message l'explique.
 * - Toutes les réponses portent « X-Robots-Tag: noindex » : la démo n'est jamais indexée.
 *
 * Lot 11, partie 5 :
 * - Paramètres, Vitrine, tarifs, secteurs, prestations, import de fichier et suppression d'un logement :
 *   pages consultables, enregistrement refusé avec un message clair (personne ne vide ni ne dérègle la démo).
 * - Envois répétés : au plus 120 envois (POST) par 10 minutes et par connexion.
 *
 * Acquisition (28/12/2026) : réglages du score et modèles de messages en consultation seule ; effacement, fusion
 * et conversion d'un prospect refusés (les aperçus restent visibles) : personne ne vide la démo, et aucune
 * coordonnée tapée par un visiteur ne devient un compte. Un appel en arrière-plan reçoit la raison en JSON.
 * Pages « Modèles de messages » et « Conservation des prospects » (28/12/2026) : consultation seule aussi.
 * - Remise à zéro pendant une visite : la session est fermée, message clair, retour au choix du rôle.
 */
final class DemoGuardSubscriber implements EventSubscriberInterface
{
    public const MESSAGE_MDP = 'Démonstration : les mots de passe et les e-mails des comptes ne se changent pas. Choisissez un rôle sur la page de connexion.';
    public const MESSAGE_COMPTE = 'Démonstration : ce compte sert à tous les visiteurs, il ne peut être ni modifié, ni désactivé, ni supprimé. Créez un compte pour essayer.';
    public const MESSAGE_FICHIER = 'Démonstration : les photos et fichiers envoyés ne sont pas enregistrés, pour que personne ne voie ceux des autres visiteurs. Le reste est enregistré.';
    public const MESSAGE_LECTURE = 'Démonstration : rien n’a été modifié. Réglages, modèles de messages, vitrine, tarifs, secteurs, prestations, imports, fusions, conversions et suppressions restent ceux de la démo.';
    public const MESSAGE_TROP = 'Démonstration : beaucoup d’envois en peu de temps depuis cette connexion. Attendez quelques minutes, puis réessayez.';
    public const MESSAGE_REMISE = 'La démonstration vient d’être remise à zéro : les données ont été remplacées. Choisissez de nouveau un rôle pour continuer.';
    public const SESSION_GENERATION = 'demo_generation';

    /** Route en lecture seule => page où revenir (null : la même adresse, qui s'affiche aussi en GET). */
    public const ROUTES_LECTURE = [
        'app_company_settings' => null, 'app_company_settings_photo_add' => 'app_company_settings', 'app_company_settings_photo_remove' => 'app_company_settings',
        'app_vitrine_edit' => null, 'app_vitrine_pair_add' => 'app_vitrine_edit', 'app_vitrine_pair_remove' => 'app_vitrine_edit',
        'app_tarif_new' => null, 'app_tarif_edit' => null, 'app_tarif_toggle' => 'app_tarifs',
        'app_sectors' => null, 'app_sector_edit' => null, 'app_sector_delete' => 'app_sectors',
        'app_service_new' => null, 'app_service_edit' => null, 'app_service_delete' => 'app_services',
        'app_lead_import_file' => null, 'app_lead_import_confirm' => 'app_lead_import_file',
        'app_property_delete' => 'app_properties',
        'app_score_reglages_save' => 'app_score_reglages', 'app_modeles_enregistrer' => 'app_modeles', 'app_modeles_supprimer' => 'app_modeles',
        'app_modeles' => null, 'app_modeles_nouveau' => null, 'app_modeles_modifier' => null,
        'app_conservation_prospects' => null, 'app_conservation_prospects_save' => 'app_conservation_prospects',
        'app_lead_donnees_effacer' => self::PAGE_D_ORIGINE, 'app_lead_fusion' => self::PAGE_D_ORIGINE, 'app_lead_convert' => self::PAGE_D_ORIGINE,
    ];

    /** Retour à la page d'où vient l'envoi (même site seulement). */
    private const PAGE_D_ORIGINE = '@origine';

    private const ROUTES_MDP = ['app_forgot_password', 'app_reset_password', 'app_activation'];
    private const ROUTES_COMPTE = ['app_user_edit', 'app_user_delete', 'app_user_toggle', 'app_user_send_activation', 'app_personal_data_anonymize'];

    public function __construct(
        private readonly DemoSite $demo,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        private readonly TokenStorageInterface $tokens,
        #[Autowire(service: 'limiter.demo_envois_ip')]
        private readonly RateLimiterFactory $limiteEnvois,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Après le routeur (32) et le pare-feu (8) : la route et l'utilisateur sont connus.
        return [
            KernelEvents::REQUEST => ['onRequest', 4],
            KernelEvents::RESPONSE => 'onResponse',
            LoginSuccessEvent::class => 'onLogin',
        ];
    }

    /** Toute connexion en démo (un clic ou formulaire) retient la génération en cours. */
    public function onLogin(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if ($this->demo->actif() && $request->hasSession()) {
            $request->getSession()->set(self::SESSION_GENERATION, $this->demo->generation());
        }
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->demo->actif()) {
            return;
        }
        if (null !== ($remise = $this->siRemiseAZero($request))) {
            $event->setResponse($remise);

            return;
        }
        if (!$request->isMethod('POST')) {
            return;
        }
        $route = (string) $request->attributes->get('_route');

        if (!$this->limiteEnvois->create((string) $request->getClientIp())->consume()->isAccepted()) {
            $event->setResponse($this->attendu($request)
                ? new JsonResponse(['ok' => false, 'final' => false, 'message' => self::MESSAGE_TROP], 429)
                : $this->retour($request, 'warning', self::MESSAGE_TROP, $this->memeSite($request)));

            return;
        }
        if (\array_key_exists($route, self::ROUTES_LECTURE)) {
            $cible = self::ROUTES_LECTURE[$route];
            if ($this->attendu($request) || 'json' === $request->getContentTypeFormat()) {
                $event->setResponse(new JsonResponse(['ok' => false, 'final' => true, 'message' => self::MESSAGE_LECTURE], 403));

                return;
            }
            $url = match ($cible) {
                null => $request->getRequestUri(),
                self::PAGE_D_ORIGINE => $this->memeSite($request),
                default => $this->urls->generate($cible),
            };
            $event->setResponse($this->retour($request, 'warning', self::MESSAGE_LECTURE, $url));

            return;
        }
        if (\in_array($route, self::ROUTES_MDP, true)) {
            $event->setResponse($this->retour($request, 'error', self::MESSAGE_MDP, $this->urls->generate('app_login')));

            return;
        }
        if (\in_array($route, self::ROUTES_COMPTE, true)) {
            $cible = $this->em->find(User::class, (int) $request->attributes->get('id'));
            if ($this->demo->estCompteDemo($cible)) {
                $event->setResponse($this->retour($request, 'error', self::MESSAGE_COMPTE, $this->urls->generate('app_users')));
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

    /** Visite commencée avant une remise à zéro : on ferme la session et on revient au choix du rôle. */
    private function siRemiseAZero(Request $request): ?Response
    {
        if (!$request->hasPreviousSession()) {
            return null;
        }
        $session = $request->getSession();
        $connecte = $this->tokens->getToken()?->getUser() instanceof User;
        // Sans compte connecté, seule une visite déjà commencée (génération retenue) est concernée : après une
        // remise à zéro, Symfony a souvent déjà fermé la connexion (compte recréé), on prévient quand même.
        if (!$connecte && !$session->has(self::SESSION_GENERATION)) {
            return null;
        }
        $actuelle = $this->demo->generation();
        if (!$session->has(self::SESSION_GENERATION)) {
            $session->set(self::SESSION_GENERATION, $actuelle);

            return null;
        }
        if ($session->get(self::SESSION_GENERATION) === $actuelle) {
            return null;
        }
        $session->invalidate();
        $this->tokens->setToken(null);
        $this->flash($request, 'demo_remise', self::MESSAGE_REMISE);
        if ($this->attendu($request)) {
            // Téléphone de l'agent : même réponse qu'une session expirée (rien n'est retiré de la file).
            return new JsonResponse(['ok' => false, 'final' => false, 'message' => self::MESSAGE_REMISE, 'session' => 'expiree'], 401);
        }

        return new RedirectResponse($this->urls->generate('app_login'));
    }

    /** Page d'où vient l'envoi, seulement si elle est sur ce site (jamais une adresse extérieure). */
    private function memeSite(Request $request): string
    {
        $ref = (string) $request->headers->get('referer');
        $chemin = (string) parse_url($ref, \PHP_URL_PATH);
        if ('' !== $ref && parse_url($ref, \PHP_URL_HOST) === $request->getHost() && str_starts_with($chemin, '/') && !str_starts_with($chemin, '//')) {
            return $chemin;
        }

        return $this->urls->generate('app_login');
    }

    /** Appel en arrière-plan (fetch) qui attend du JSON, et non une page. */
    private function attendu(Request $request): bool
    {
        return 'json' === $request->getPreferredFormat() || str_contains((string) $request->headers->get('Accept'), 'application/json')
            || 'XMLHttpRequest' === $request->headers->get('X-Requested-With');
    }

    private function retour(Request $request, string $type, string $message, string $url): RedirectResponse
    {
        $this->flash($request, $type, $message);

        return new RedirectResponse($url);
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }
}
