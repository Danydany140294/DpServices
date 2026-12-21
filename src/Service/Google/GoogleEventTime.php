<?php

namespace App\Service\Google;

use App\Entity\CleaningRequest;
use Google\Service\Calendar\Event as GoogleEvent;

/**
 * Conversions d'horaires entre Google Agenda et les missions.
 *
 * Toutes les missions sont exprimées en heure de Paris. Un événement Google
 * peut arriver en UTC (« Z ») ou avec un autre décalage : il est toujours
 * ramené à Europe/Paris, ce qui gère les changements d'heure (été/hiver).
 */
final class GoogleEventTime
{
    public const TIMEZONE = 'Europe/Paris';

    /**
     * Début de l'événement en heure de Paris, ou null pour un événement
     * « journée entière » (sans heure) ou illisible.
     */
    public static function startInParis(GoogleEvent $event): ?\DateTimeImmutable
    {
        $start = $event->getStart();
        $raw = $start?->getDateTime();
        if (null === $raw || '' === $raw) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($raw);
        } catch (\Exception) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone(self::TIMEZONE));
    }

    public static function missionStart(CleaningRequest $mission): ?\DateTimeImmutable
    {
        $date = $mission->getScheduledDate();
        $time = $mission->getScheduledTime();
        if (null === $date || null === $time) {
            return null;
        }

        return new \DateTimeImmutable($date->format('Y-m-d').' '.$time->format('H:i:s'), new \DateTimeZone(self::TIMEZONE));
    }

    public static function updatedAt(GoogleEvent $event): ?\DateTimeImmutable
    {
        $raw = $event->getUpdated();
        if (null === $raw || '' === $raw) {
            return null;
        }
        try {
            return new \DateTimeImmutable($raw);
        } catch (\Exception) {
            return null;
        }
    }

    public static function format(?\DateTimeInterface $date): string
    {
        return null === $date ? '—' : $date->format('d/m/Y H:i');
    }
}
