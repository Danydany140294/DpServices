<?php

namespace App\Controller;

use App\Service\Prospection\SmsStopWebhookHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Session 4, point A4 : webhook Brevo des SMS (réponse STOP, désinscription).
 * Route publique (Brevo n'a pas de session) ; 404 tant qu'elle n'est pas configurée
 * et en démonstration ; 403 sans le bon jeton.
 */
class BrevoSmsWebhookController extends AbstractController
{
    #[Route('/webhook/brevo/sms', name: 'app_brevo_sms_webhook', methods: ['POST'])]
    public function handle(Request $request, SmsStopWebhookHandler $handler): Response
    {
        if (!$handler->isEnabled()) {
            return new Response('Not Found', Response::HTTP_NOT_FOUND);
        }
        $token = (string) $request->headers->get('X-Webhook-Token', '');
        if (!$handler->isTokenValid($token)) {
            return new Response('Forbidden', Response::HTTP_FORBIDDEN);
        }
        try {
            $payload = json_decode($request->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new Response('Bad Request', Response::HTTP_BAD_REQUEST);
        }
        if (!\is_array($payload)) {
            return new Response('Bad Request', Response::HTTP_BAD_REQUEST);
        }
        // Événements groupés (option « batched ») : liste d'événements.
        $events = array_is_list($payload) ? $payload : [$payload];
        foreach ($events as $event) {
            if (\is_array($event)) {
                $handler->handle($event);
            }
        }

        return new Response('OK', Response::HTTP_OK);
    }
}
