<?php

namespace App\Service\Google;

use App\Entity\CleaningRequest;
use Google\Service\Calendar\Event as GoogleEvent;

/**
 * Agenda simulé, en mémoire (démo, tests, simulation). Aucun appel réseau.
 *
 * Les tests peuvent le piloter : événements renvoyés, pannes, journal des
 * écritures (create/update/delete) pour vérifier ce qui serait parti vers Google.
 */
final class SimulatedCalendarGateway implements CalendarGatewayInterface
{
    /** @var array<string, GoogleEvent> */
    private array $events = [];
    /** @var list<array{0: string, 1: string}> */
    private array $writes = [];
    private ?\Throwable $listFailure = null;
    private ?\Throwable $writeFailure = null;
    private int $sequence = 0;

    public function listEvents(?\DateTimeInterface $timeMin = null, ?\DateTimeInterface $timeMax = null): array
    {
        if ($this->listFailure !== null) {
            throw $this->listFailure;
        }

        return array_values($this->events);
    }

    public function getEvent(string $googleEventId): ?GoogleEvent
    {
        if ($this->listFailure !== null) {
            throw $this->listFailure;
        }

        return $this->events[$googleEventId] ?? null;
    }

    public function createGoogleEvent(CleaningRequest $cleaningRequest): string
    {
        $this->failIfNeeded();
        $id = 'sim-'.(++$this->sequence).'-'.bin2hex(random_bytes(4));
        $this->writes[] = ['create', $id];

        return $id;
    }

    public function updateGoogleEvent(CleaningRequest $cleaningRequest): void
    {
        $this->failIfNeeded();
        $this->writes[] = ['update', (string) $cleaningRequest->getGoogleEventId()];
    }

    public function deleteGoogleEvent(string $googleEventId): void
    {
        $this->failIfNeeded();
        $this->writes[] = ['delete', $googleEventId];
    }

    public function watch(string $channelId, string $channelToken, string $callbackUrl): array
    {
        $this->failIfNeeded();
        $this->writes[] = ['watch', $channelId];

        return [
            'id' => $channelId,
            'resourceId' => 'sim-resource',
            'expiration' => (string) ((time() + 7 * 86400) * 1000),
        ];
    }

    public function stopChannel(string $channelId, string $resourceId): void
    {
        $this->writes[] = ['stop', $channelId];
    }

    // ---- Pilotage (tests) ----

    /** @param GoogleEvent[] $events */
    public function setEvents(array $events): void
    {
        $this->events = [];
        foreach ($events as $event) {
            $this->events[$event->getId()] = $event;
        }
    }

    public function failListingWith(?\Throwable $e): void
    {
        $this->listFailure = $e;
    }

    public function failWritesWith(?\Throwable $e): void
    {
        $this->writeFailure = $e;
    }

    /** @return list<array{0: string, 1: string}> */
    public function getWrites(): array
    {
        return $this->writes;
    }

    public function reset(): void
    {
        $this->events = [];
        $this->writes = [];
        $this->listFailure = null;
        $this->writeFailure = null;
    }

    private function failIfNeeded(): void
    {
        if ($this->writeFailure !== null) {
            throw $this->writeFailure;
        }
    }
}
