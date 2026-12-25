<?php

namespace App\Tests\Functional\Google;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\Property;
use App\Entity\Sector;
use App\Repository\SectorRepository;
use App\Service\Google\GoogleEventTime;
use App\Service\GoogleCalendarService;
use App\Service\GoogleSyncService;
use App\Service\Time\LocalTime;
use App\Tests\Support\AppWebTestCase;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Psr\Log\NullLogger;

/**
 * Lot 2 (retouches, point 9) : une mission à 10 h dans un logement de La Réunion part vers Google à
 * 10 h « Indian/Reunion », et un événement Google revient à 10 h, heure de La Réunion. Aller et
 * retour vérifiés pour les deux fuseaux, en été et en hiver. Rien ne change pour Europe/Paris.
 * Google est simulé : aucun appel réel.
 */
final class GoogleTimezoneTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $service = new CleaningService();
        $service->setName(GoogleSyncService::DEFAULT_SERVICE_NAME);
        $service->setDuration(120);
        $this->em->persist($service);
        $this->em->persist(new Sector('Saint-Denis Réunion', 'Indian/Reunion'));
        $this->em->flush();
        static::getContainer()->get(SectorRepository::class)->forget();
    }

    /** @return iterable<string, array{string, string, string, string}> secteur, date, décalage attendu, instant UTC de 10 h locale */
    public static function cases(): iterable
    {
        yield 'La Réunion, hiver' => ['saint-denis reunion', '2027-01-15', '+04:00', '2027-01-15T06:00:00Z'];
        yield 'La Réunion, été' => ['saint-denis reunion', '2027-07-15', '+04:00', '2027-07-15T06:00:00Z'];
        yield 'Paris, hiver' => ['montpellier', '2027-01-15', '+01:00', '2027-01-15T09:00:00Z'];
        yield 'Paris, été' => ['montpellier', '2027-07-15', '+02:00', '2027-07-15T08:00:00Z'];
    }

    private function property(string $sector, string $name): Property
    {
        return $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => $name, 'sector' => $sector]);
    }

    private function event(string $id, string $summary, string $start): Event
    {
        $e = new Event();
        $e->setId($id);
        $e->setSummary($summary);
        $e->setStatus('confirmed');
        $s = new EventDateTime();
        $s->setDateTime($start);
        $e->setStart($s);
        $e->setUpdated((new \DateTimeImmutable())->format(\DATE_RFC3339));

        return $e;
    }

    private function local(CleaningRequest $m): string
    {
        return $m->getScheduledDate()->format('Y-m-d').' '.$m->getScheduledTime()->format('H:i');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testSentWithThePropertyZone(string $sector, string $date, string $offset, string $utc): void
    {
        $mission = $this->createMission($this->property($sector, 'Envoi '.$sector), null, CleaningRequest::STATUS_VALIDATED, new \DateTime($date));
        $google = new GoogleCalendarService('id', 'secret', 'http://localhost/cb', 'agenda', null, new NullLogger(), static::getContainer()->get(LocalTime::class));
        $event = (new \ReflectionMethod($google, 'buildGoogleEvent'))->invoke($google, $mission);
        $instant = (new \DateTimeImmutable($event->getStart()->getDateTime()))->setTimezone(new \DateTimeZone('UTC'));
        self::assertSame($utc, $instant->format('Y-m-d\TH:i:s\Z'), 'Même instant que celui relu depuis Google');

        $zone = 'saint-denis reunion' === $sector ? 'Indian/Reunion' : 'Europe/Paris';
        self::assertSame($date.'T10:00:00'.$offset, $event->getStart()->getDateTime());
        self::assertSame($zone, $event->getStart()->getTimeZone());
        self::assertSame($zone, $event->getEnd()->getTimeZone());
        self::assertSame($date.'T12:00:00'.$offset, $event->getEnd()->getDateTime(), 'Durée de la prestation (2 h)');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testReadBackInThePropertyZone(string $sector, string $date, string $offset, string $utc): void
    {
        $name = 'Bastide '.('montpellier' === $sector ? 'Garrigue' : 'Lagon');
        $this->property($sector, $name);
        $this->calendar()->setEvents([$this->event('evt-tz', 'Ménage '.$name, $utc)]);

        self::assertSame(1, static::getContainer()->get(GoogleSyncService::class)->pullFromGoogle(new \DateTimeImmutable('-2 days'))['created']);
        $missions = $this->em->getRepository(CleaningRequest::class)->findBy(['googleEventId' => 'evt-tz']);
        self::assertCount(1, $missions);
        self::assertSame($date.' 10:00', $this->local($missions[0]));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testRoundTripKeepsTheTimeAndAppliesAMoveFromGoogle(string $sector, string $date, string $offset, string $utc): void
    {
        $mission = $this->createMission($this->property($sector, 'Aller retour '.$sector), null, CleaningRequest::STATUS_VALIDATED, new \DateTime($date));
        $mission->setGoogleEventId('evt-ar');
        $mission->setSyncStatus(GoogleSyncService::SYNC_OK);
        $mission->setLastSyncAt(new \DateTime('-1 hour'));
        $this->em->flush();
        $sync = static::getContainer()->get(GoogleSyncService::class);

        // Même instant, écrit en UTC par Google : aucune modification.
        $this->calendar()->setEvents([$this->event('evt-ar', 'Ménage', $utc)]);
        $sync->pullFromGoogle(new \DateTimeImmutable('-2 days'));
        $this->em->refresh($mission);
        self::assertSame($date.' 10:00', $this->local($mission));

        // Déplacé d'une heure dans Google : 11 h, heure locale du logement.
        $plusUneHeure = (new \DateTimeImmutable($utc))->modify('+1 hour')->format('Y-m-d\TH:i:s\Z');
        $this->calendar()->setEvents([$this->event('evt-ar', 'Ménage', $plusUneHeure)]);
        $sync->pullFromGoogle(new \DateTimeImmutable('-2 days'));
        $this->em->refresh($mission);
        self::assertSame($date.' 11:00', $this->local($mission));
    }

    public function testDisplayedTimeNamesTheReunionZone(): void
    {
        self::assertSame('15/01/2027 10:00 (heure de La Réunion)', GoogleEventTime::format(new \DateTimeImmutable('2027-01-15 10:00', new \DateTimeZone('Indian/Reunion'))));
        self::assertSame('15/01/2027 10:00', GoogleEventTime::format(new \DateTimeImmutable('2027-01-15 10:00', new \DateTimeZone('Europe/Paris'))));
        self::assertSame('heure de La Réunion', LocalTime::zoneLabel('Indian/Reunion'));
        self::assertSame('', LocalTime::zoneLabel('Europe/Paris'));
    }
}
