<?php

namespace App\Controller;

use App\Repository\GoogleWatchChannelRepository;
use App\Service\AppMode;
use App\Service\GoogleSyncService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Webhook Google Agenda (décision 6).
 *
 * Route publique (Google n'a pas de session), protégée par :
 *  - le jeton secret GOOGLE_WEBHOOK_CHANNEL_TOKEN, comparé en temps constant ;
 *  - l'identifiant du canal, qui doit être le canal actif enregistré par
 *    la commande app:google-watch.
 * Désactivée en démo. La synchronisation toutes les 15 minutes (cron) reste
 * le filet de sécurité en cas de notification perdue ou de canal expiré.
 */
class GoogleWebhookController extends AbstractController
{
    public function __construct(
        private readonly GoogleSyncService $googleSyncService,
        private readonly GoogleWatchChannelRepository $channels,
        private readonly AppMode $appMode,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(GOOGLE_WEBHOOK_CHANNEL_TOKEN)%')]
        private readonly string $googleWebhookChannelToken,
    ) {
    }

    #[Route('/webhook/google-calendar', name: 'app_google_webhook', methods: ['POST'])]
    public function handle(Request $request): Response
    {
        if ($this->appMode->isDemo()) {
            return new Response('Webhook désactivé en démonstration', Response::HTTP_NOT_FOUND);
        }

        $token = (string) $request->headers->get('X-Goog-Channel-Token', '');
        $channelId = (string) $request->headers->get('X-Goog-Channel-ID', '');
        $state = (string) $request->headers->get('X-Goog-Resource-State', '');

        if ('' === $this->googleWebhookChannelToken || !hash_equals($this->googleWebhookChannelToken, $token)) {
            $this->logger->warning('Webhook Google : jeton absent ou invalide (requête ignorée)', ['state' => $state]);

            return new Response('Forbidden', Response::HTTP_FORBIDDEN);
        }

        $current = $this->channels->findOneBy(['channelId' => $channelId, 'active' => true]);
        if (null === $current) {
            $this->logger->warning('Webhook Google : canal inconnu ou inactif (requête ignorée)', ['channel' => mb_substr($channelId, 0, 64)]);

            return new Response('Forbidden', Response::HTTP_FORBIDDEN);
        }

        // « sync » : simple confirmation de création du canal.
        if ('sync' === $state) {
            return new Response('OK', Response::HTTP_OK);
        }

        try {
            $this->googleSyncService->pullFromGoogle();
        } catch (\Throwable $e) {
            // Réponse 200 malgré tout : une erreur ferait réessayer Google en boucle ;
            // le cron rattrapera au prochain passage.
            $this->logger->error('Webhook Google : synchronisation en échec', ['exception' => $e->getMessage()]);
        }

        return new Response('OK', Response::HTTP_OK);
    }
}
