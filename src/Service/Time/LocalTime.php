<?php

namespace App\Service\Time;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Entity\Sector;
use App\Entity\User;
use App\Repository\SectorRepository;
use Psr\Clock\ClockInterface;

/**
 * Lot 2 (partie 6, point 7) : l'heure locale d'un logement ou d'un agent.
 *
 * Fuseau d'un logement : celui de son secteur (Property.sector, sinon la ville reconnue comme un
 * secteur). Fuseau d'un agent : celui de son secteur. Sans secteur connu : Europe/Paris.
 * « Aujourd'hui » se calcule toujours dans ce fuseau : à 23 h 30 à Paris, il est déjà le lendemain
 * à La Réunion.
 */
final class LocalTime
{
    public function __construct(
        private readonly SectorRepository $sectors,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function defaultZone(): \DateTimeZone
    {
        return new \DateTimeZone(Sector::DEFAULT_TIMEZONE);
    }

    /** Nom affiché d'un fuseau hors métropole : « heure de La Réunion ». Vide pour Europe/Paris. */
    public static function zoneLabel(\DateTimeZone|string|null $zone): string
    {
        $nom = $zone instanceof \DateTimeZone ? $zone->getName() : (string) $zone;

        return match ($nom) {
            'Indian/Reunion' => 'heure de La Réunion',
            default => '',
        };
    }

    /** « (heure de La Réunion) » précédé d'une espace, ou rien. */
    public static function zoneSuffix(\DateTimeZone|string|null $zone): string
    {
        $l = self::zoneLabel($zone);

        return '' === $l ? '' : ' ('.$l.')';
    }

    public function zoneForProperty(?Property $property): \DateTimeZone
    {
        $sector = $this->sectors->findOneByLooseName($property?->getSector());
        if (null === $sector && null !== $property?->getCity()) {
            foreach ($this->sectors->byNormalizedName() as $key => $s) {
                if ('' !== $key && str_contains(Sector::normalize((string) $property->getCity()), $key)) {
                    $sector = $s;
                    break;
                }
            }
        }

        return null !== $sector ? new \DateTimeZone($sector->getTimezone()) : self::defaultZone();
    }

    public function zoneForUser(?User $user): \DateTimeZone
    {
        $sector = $this->sectors->findOneByLooseName($user?->getSector());

        return null !== $sector ? new \DateTimeZone($sector->getTimezone()) : self::defaultZone();
    }

    public function zoneForMission(CleaningRequest $m): \DateTimeZone
    {
        return $this->zoneForProperty($m->getProperty());
    }

    public function now(?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($zone ?? self::defaultZone());
    }

    /** Minuit du jour local, dans ce fuseau. */
    public function today(?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        return $this->now($zone)->setTime(0, 0);
    }

    /** Date du jour local, « AAAA-MM-JJ ». */
    public function todayString(?\DateTimeZone $zone = null): string
    {
        return $this->now($zone)->format('Y-m-d');
    }

    /** Pour une requête : un DateTime sans heure qui porte la date du jour local (les colonnes « date » n'ont pas de fuseau). */
    public function todayForQuery(?\DateTimeZone $zone = null): \DateTime
    {
        return new \DateTime($this->todayString($zone));
    }

    /** Date et heure prévues de la mission, dans le fuseau de son logement. */
    public function scheduledAt(CleaningRequest $m): ?\DateTimeImmutable
    {
        return $m->getScheduledAt($this->zoneForMission($m));
    }

    /**
     * Pour une requête « à partir d'aujourd'hui » sur tous les logements : la date du jour la plus
     * ancienne parmi les fuseaux connus (Paris est en retard sur La Réunion). Le tri fin se fait
     * ensuite logement par logement avec isPastDayForProperty().
     */
    public function earliestTodayForQuery(): \DateTime
    {
        $dates = array_map(fn (string $z) => $this->todayString(new \DateTimeZone($z)), array_keys(Sector::TIMEZONES));

        return new \DateTime(min($dates));
    }

    public function isPastDayForProperty(\DateTimeInterface $date, ?Property $property): bool
    {
        return $date->format('Y-m-d') < $this->todayString($this->zoneForProperty($property));
    }
}
