<?php

namespace App\Tests\Unit;

use App\Service\Time\MissionTime;
use PHPUnit\Framework\TestCase;

/** LOT 4 : l'heure du logement d'abord, « soit … à votre heure » seulement si elle diffère. */
final class MissionTimeTest extends TestCase
{
    private function lire(string $quand, string $zoneLogement, string $zoneLecteur): array
    {
        return MissionTime::pourLecteur(new \DateTimeImmutable($quand, new \DateTimeZone($zoneLogement)), new \DateTimeZone($zoneLecteur));
    }

    public function testMemeFuseauRienEnPlus(): void
    {
        self::assertSame(['heure' => '14:00', 'autre' => null, 'decale' => false], $this->lire('2027-01-15 14:00', 'Europe/Paris', 'Europe/Paris'));
        self::assertSame(['heure' => '09:30', 'autre' => null, 'decale' => false], $this->lire('2027-07-15 09:30', 'Indian/Reunion', 'Indian/Reunion'));
    }

    public function testReunionVueDeParisEnHiverEtEnEte(): void
    {
        // Hiver : Paris UTC+1, La Réunion UTC+4 : 3 heures d'écart.
        self::assertSame('soit 11:00 à votre heure', $this->lire('2027-01-15 14:00', 'Indian/Reunion', 'Europe/Paris')['autre']);
        // Été : Paris UTC+2 : 2 heures d'écart seulement.
        self::assertSame('soit 12:00 à votre heure', $this->lire('2027-07-15 14:00', 'Indian/Reunion', 'Europe/Paris')['autre']);
        // L'heure affichée en premier reste celle du logement.
        self::assertSame('14:00', $this->lire('2027-07-15 14:00', 'Indian/Reunion', 'Europe/Paris')['heure']);
    }

    public function testParisVuDeLaReunion(): void
    {
        self::assertSame('soit 13:00 à votre heure', $this->lire('2027-01-15 10:00', 'Europe/Paris', 'Indian/Reunion')['autre']);
        self::assertSame('soit 12:00 à votre heure', $this->lire('2027-07-15 10:00', 'Europe/Paris', 'Indian/Reunion')['autre']);
    }

    public function testProcheDeMinuit(): void
    {
        // 23:00 à Paris en hiver = 02:00 le lendemain à La Réunion.
        self::assertSame('soit 02:00 le lendemain à votre heure', $this->lire('2027-01-15 23:00', 'Europe/Paris', 'Indian/Reunion')['autre']);
        // 01:30 à La Réunion en été = 23:30 la veille à Paris.
        self::assertSame('soit 23:30 la veille à votre heure', $this->lire('2027-07-15 01:30', 'Indian/Reunion', 'Europe/Paris')['autre']);
    }

    public function testChangementDHeure(): void
    {
        // Dimanche du passage à l'heure d'été (28 mars 2027) : 2 h d'écart l'après-midi, 3 h la veille.
        self::assertSame('soit 13:00 à votre heure', $this->lire('2027-03-28 15:00', 'Indian/Reunion', 'Europe/Paris')['autre']);
        self::assertSame('soit 12:00 à votre heure', $this->lire('2027-03-27 15:00', 'Indian/Reunion', 'Europe/Paris')['autre']);
    }
}
