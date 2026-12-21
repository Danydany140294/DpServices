<?php

namespace App\Service\Google;

use App\Entity\CleaningRequest;
use Google\Service\Calendar\Event as GoogleEvent;

/**
 * Accès à l'agenda Google. Deux implémentations :
 * - GoogleCalendarService : appels réels ;
 * - SimulatedCalendarGateway : démo, tests, simulation (aucun appel réseau).
 */
interface CalendarGatewayInterface
{
    /**
     * Liste COMPLÈTE des événements de la fenêtre (toutes les pages), événements
     * annulés inclus (statut "cancelled").
     *
     * Lève une exception si une page échoue : l'appelant ne doit alors rien
     * déduire des absences (une liste incomplète n'est pas une suppression).
     *
     * @return GoogleEvent[]
     */
    public function listEvents(?\DateTimeInterface $timeMin = null, ?\DateTimeInterface $timeMax = null): array;

    /**
     * Renvoie l'événement, ou null s'il n'existe plus (404/410).
     * Lève une exception pour toute autre erreur.
     */
    public function getEvent(string $googleEventId): ?GoogleEvent;

    public function createGoogleEvent(CleaningRequest $cleaningRequest): string;

    public function updateGoogleEvent(CleaningRequest $cleaningRequest): void;

    public function deleteGoogleEvent(string $googleEventId): void;

    /**
     * @return array{id: string, resourceId: string|null, expiration: string|null}
     */
    public function watch(string $channelId, string $channelToken, string $callbackUrl): array;

    public function stopChannel(string $channelId, string $resourceId): void;
}
