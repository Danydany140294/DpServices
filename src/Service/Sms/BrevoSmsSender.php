<?php

namespace App\Service\Sms;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Envoi réel via l'API SMS transactionnelle Brevo.
 * Jamais utilisé quand AppMode::isExternalSimulated() est vrai (voir SmsSenderFactory).
 */
final class BrevoSmsSender implements SmsSenderInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(BREVO_API_KEY)%')]
        private readonly string $brevoApiKey,
        #[Autowire('%env(SMS_SENDER_NAME)%')]
        private readonly string $senderName = 'DPServices',
    ) {
    }

    public function send(string $phone, string $message, bool $marketing = false): void
    {
        if ('' === $this->brevoApiKey) {
            throw new \RuntimeException('BREVO_API_KEY absente : SMS non envoyé.');
        }

        $response = $this->httpClient->request('POST', 'https://api.brevo.com/v3/transactionalSMS/sms', [
            'timeout' => 10,
            'max_duration' => 15,
            'headers' => [
                'api-key' => $this->brevoApiKey,
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'sender' => $this->senderName,
                'recipient' => $phone,
                'content' => $message,
                // Session 4, point A4 : « marketing » pour la prospection (STOP, horaires), « transactional » pour les missions.
                'type' => $marketing ? 'marketing' : 'transactional',
            ],
        ]);

        $status = $response->getStatusCode();
        if ($status >= 400) {
            // On ne renvoie pas le corps de la réponse (il peut contenir des
            // détails de compte) : seulement le code HTTP.
            throw new \RuntimeException(sprintf('Échec de l\'envoi du SMS (HTTP %d).', $status));
        }
    }
}
