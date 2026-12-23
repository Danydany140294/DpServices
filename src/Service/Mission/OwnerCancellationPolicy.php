<?php

namespace App\Service\Mission;

/**
 * Session 3, point 9 (décision du gérant) : le propriétaire annule lui-même
 * jusqu'à 24 h avant l'heure prévue. Ensuite, il contacte l'entreprise.
 *
 * On compte 24 heures RÉELLES (écart en secondes), pas « la veille à la même
 * heure » : au passage à l'heure d'été ou d'hiver, les deux diffèrent d'une heure.
 */
final class OwnerCancellationPolicy
{
    public const MIN_HOURS = 24;

    public static function allows(?\DateTimeImmutable $scheduledAt, \DateTimeImmutable $now): bool
    {
        return null !== $scheduledAt && $scheduledAt->getTimestamp() - $now->getTimestamp() >= self::MIN_HOURS * 3600;
    }
}
