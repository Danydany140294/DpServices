<?php

namespace App\Service\Google;

use App\Entity\CleaningRequest;
use Google\Service\Calendar\Event as GoogleEvent;
use Google\Service\Calendar\EventDateTime;

/**
 * Conversions d'horaires entre Google Agenda et les missions.
 *
 * Lot 2 (fuseaux) : une mission est exprimée dans le fuseau de SON logement (Europe/Paris pour les
 * secteurs actuels, Indian/Reunion pour La Réunion). Elle part vers Google avec ce fuseau, et un
 * événement Google (UTC « Z » ou autre décalage) est ramené au fuseau du logement reconnu.
 * Les changements d'heure sont gérés par PHP (règles officielles des fuseaux).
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
        return self::start($event, new \DateTimeZone(self::TIMEZONE));
    }

    /** Début de l'événement ramené au fuseau donné (celui du logement), ou null (journée entière, illisible). */
    public static function start(GoogleEvent $event, \DateTimeZone $zone): ?\DateTimeImmutable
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

        return $date->setTimezone($zone);
    }

    /** Début de la mission dans le fuseau donné (par défaut Paris). */
    public static function missionStart(CleaningRequest $mission, ?\DateTimeZone $zone = null): ?\DateTimeImmutable
    {
        $date = $mission->getScheduledDate();
        $time = $mission->getScheduledTime();
        if (null === $date || null === $time) {
            return null;
        }

        return new \DateTimeImmutable($date->format('Y-m-d').' '.$time->format('H:i:s'), $zone ?? new \DateTimeZone(self::TIMEZONE));
    }

    /**
     * Début et fin à envoyer à Google : heure locale du logement + son fuseau (Google affiche alors 10 h
     * « heure de La Réunion » pour une mission à 10 h à La Réunion, quel que soit le fuseau de l'agenda).
     *
     * @return array{0: EventDateTime, 1: EventDateTime}
     */
    public static function eventTimes(CleaningRequest $mission, \DateTimeZone $zone): array
    {
        $debut = self::missionStart($mission, $zone) ?? throw new \InvalidArgumentException('Mission sans date ou sans heure.');
        $fin = $debut->modify(\sprintf('+%d minutes', $mission->getService()?->getDuration() ?? 60));
        $a = new EventDateTime();
        $a->setDateTime($debut->format(\DATE_RFC3339));
        $a->setTimeZone($zone->getName());
        $b = new EventDateTime();
        $b->setDateTime($fin->format(\DATE_RFC3339));
        $b->setTimeZone($zone->getName());

        return [$a, $b];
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

    /** « 24/12/2026 10:00 », suivi de « (heure de La Réunion) » hors de l'heure de Paris. */
    public static function format(?\DateTimeInterface $date): string
    {
        if (null === $date) {
            return '—';
        }
        $suffixe = \App\Service\Time\LocalTime::zoneSuffix($date->getTimezone());

        return $date->format('d/m/Y H:i').$suffixe;
    }
}
