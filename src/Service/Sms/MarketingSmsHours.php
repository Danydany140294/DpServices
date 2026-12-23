<?php

namespace App\Service\Sms;

use Psr\Clock\ClockInterface;

/**
 * Session 4, point A4 : créneaux d'envoi des SMS de prospection (marketing).
 *
 * Documentation Brevo (developers.brevo.com/reference/send-async-transactional-sms) :
 * les SMS marketing ne sont pas traités entre 22 h et 8 h, le dimanche ni les jours
 * fériés français ; Brevo les retarde. On ne les confie donc à Brevo qu'à l'intérieur
 * de ces créneaux (heure de Paris), pour qu'aucun SMS ne parte à une heure inattendue.
 * Les SMS de mission (transactionnels) ne sont pas concernés.
 */
final class MarketingSmsHours
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
    }

    /** Raison du refus, ou null si un SMS marketing peut partir maintenant. */
    public function blockReason(?\DateTimeImmutable $at = null): ?string
    {
        $at = ($at ?? $this->now())->setTimezone(new \DateTimeZone('Europe/Paris'));
        $hour = (int) $at->format('G');
        if ('7' === $at->format('N')) {
            return 'En dehors des horaires autorisés pour les SMS de prospection : pas le dimanche';
        }
        if (self::isPublicHoliday($at)) {
            return 'En dehors des horaires autorisés pour les SMS de prospection : jour férié';
        }
        if ($hour < 8 || $hour >= 22) {
            return 'En dehors des horaires autorisés pour les SMS de prospection : de 8 h à 22 h seulement';
        }

        return null;
    }

    public static function isPublicHoliday(\DateTimeImmutable $day): bool
    {
        $y = (int) $day->format('Y');
        $easter = self::easter($y);
        $days = ['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25'];
        foreach ([1, 39, 50] as $offset) { // lundi de Pâques, Ascension, lundi de Pentecôte
            $days[] = $easter->modify('+'.$offset.' days')->format('m-d');
        }

        return in_array($day->format('m-d'), $days, true);
    }

    /** Dimanche de Pâques (calendrier grégorien, algorithme de Meeus). */
    public static function easter(int $y): \DateTimeImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $day), new \DateTimeZone('Europe/Paris'));
    }
}
