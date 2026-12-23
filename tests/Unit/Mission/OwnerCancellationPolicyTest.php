<?php

namespace App\Tests\Unit\Mission;

use App\Service\Mission\OwnerCancellationPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Session 3, point 9 (décision) : annulation par le propriétaire jusqu'à 24 h avant l'heure prévue, pas une seconde après. */
final class OwnerCancellationPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function cases(): iterable
    {
        yield 'exactement 24 h avant : permis' => ['2027-01-15 10:00:00', '2027-01-14 10:00:00', true];
        yield '24 h et 1 s avant : permis' => ['2027-01-15 10:00:00', '2027-01-14 09:59:59', true];
        yield '23 h 59 min 59 s avant : refusé' => ['2027-01-15 10:00:00', '2027-01-14 10:00:01', false];
        yield 'après l\'heure prévue : refusé' => ['2027-01-15 10:00:00', '2027-01-15 11:00:00', false];
        // Passage à l'heure d'été la nuit du 27 au 28/03/2027 : 24 vraies heures avant
        // dimanche 10:00 (CEST), c'est samedi 09:00 (CET), pas samedi 10:00.
        yield 'heure d\'été : samedi 09:00 = 24 h réelles avant, permis' => ['2027-03-28 10:00:00', '2027-03-27 09:00:00', true];
        yield 'heure d\'été : samedi 09:30 = 23 h 30 réelles avant, refusé' => ['2027-03-28 10:00:00', '2027-03-27 09:30:00', false];
        // Retour à l'heure d'hiver la nuit du 30 au 31/10/2027 : 24 h avant dimanche 10:00 (CET) = samedi 11:00 (CEST).
        yield 'heure d\'hiver : samedi 10:30 = 24 h 30 réelles avant, permis' => ['2027-10-31 10:00:00', '2027-10-30 10:30:00', true];
        yield 'heure d\'hiver : samedi 11:00 = 24 h réelles avant, permis' => ['2027-10-31 10:00:00', '2027-10-30 11:00:00', true];
        yield 'heure d\'hiver : samedi 11:01 = refusé' => ['2027-10-31 10:00:00', '2027-10-30 11:01:00', false];
    }

    #[DataProvider('cases')]
    public function testLimit(string $scheduled, string $now, bool $allowed): void
    {
        $tz = new \DateTimeZone('Europe/Paris');
        self::assertSame($allowed, OwnerCancellationPolicy::allows(new \DateTimeImmutable($scheduled, $tz), new \DateTimeImmutable($now, $tz)));
    }

    public function testMissingDateIsRefused(): void
    {
        self::assertFalse(OwnerCancellationPolicy::allows(null, new \DateTimeImmutable()));
    }
}
