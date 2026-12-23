<?php

namespace App\Service\Google;

use App\Service\AppMode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Session 4, point B6 : la liaison Google est-elle configurée ?
 * Une fonction non configurée n'est pas une panne : les tâches planifiées se
 * terminent proprement avec l'état « non configurée », sans alerte.
 */
class GoogleConfiguration
{
    public function __construct(
        private readonly AppMode $appMode,
        #[Autowire('%env(default::GOOGLE_CALENDAR_CLIENT_ID)%')]
        private readonly ?string $clientId,
        #[Autowire('%env(default::GOOGLE_CALENDAR_CLIENT_SECRET)%')]
        private readonly ?string $clientSecret,
        #[Autowire('%env(default::GOOGLE_CALENDAR_REFRESH_TOKEN)%')]
        private readonly ?string $refreshToken,
        #[Autowire('%env(default::GOOGLE_WEBHOOK_CHANNEL_TOKEN)%')]
        private readonly ?string $webhookToken,
        #[Autowire('%env(default::GOOGLE_WEBHOOK_URL)%')]
        private readonly ?string $webhookUrl,
    ) {
    }

    /** Raison si la lecture/écriture de l'agenda n'est pas configurée, sinon null. Simulation = configurée. */
    public function calendarNotConfiguredReason(): ?string
    {
        if ($this->appMode->isExternalSimulated()) {
            return null;
        }
        foreach (['GOOGLE_CALENDAR_CLIENT_ID' => $this->clientId, 'GOOGLE_CALENDAR_CLIENT_SECRET' => $this->clientSecret, 'GOOGLE_CALENDAR_REFRESH_TOKEN' => $this->refreshToken] as $name => $value) {
            if ('' === trim((string) $value)) {
                return $name.' vide : liaison Google Agenda non configurée';
            }
        }

        return null;
    }

    /** Raison si le webhook n'est pas configuré (adresse ou jeton vides), sinon null. */
    public function webhookNotConfiguredReason(): ?string
    {
        if ('' === trim((string) $this->webhookUrl)) {
            return 'GOOGLE_WEBHOOK_URL vide : webhook Google non configuré (la synchronisation toutes les 15 minutes suffit)';
        }
        if ('' === trim((string) $this->webhookToken)) {
            return 'GOOGLE_WEBHOOK_CHANNEL_TOKEN vide : webhook Google non configuré';
        }

        return null;
    }

    public function webhookUrl(): string
    {
        return trim((string) $this->webhookUrl);
    }

    public function webhookToken(): string
    {
        return (string) $this->webhookToken;
    }
}
