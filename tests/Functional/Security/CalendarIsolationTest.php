<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;

final class CalendarIsolationTest extends AppWebTestCase
{
    private function googleEvent(string $id, string $summary, string $status = 'confirmed'): Event
    {
        $e = new Event();
        $e->setId($id);
        $e->setSummary($summary);
        $e->setStatus($status);
        $e->setDescription('Description privée '.$id);
        $start = new EventDateTime();
        $start->setDateTime((new \DateTime('+1 day 10:00'))->format(\DateTime::RFC3339));
        $e->setStart($start);
        $end = new EventDateTime();
        $end->setDateTime((new \DateTime('+1 day 12:00'))->format(\DateTime::RFC3339));
        $e->setEnd($end);

        return $e;
    }

    public function testCalendarPageDoesNotLeakUserNamesToOwner(): void
    {
        $owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Marie']);
        $this->createUser('ROLE_OWNER', ['firstname' => 'Clientevoisine', 'lastname' => 'Secrete']);
        $this->createUser('ROLE_CLEANER', ['firstname' => 'Agentinconnu']);

        $this->login($owner);
        $this->client->request('GET', '/calendar');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Clientevoisine', $html);
        self::assertStringNotContainsString('Agentinconnu', $html);
    }

    public function testOwnerNeverSeesRawGoogleEvents(): void
    {
        $owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Marie']);
        // Un autre client prénommé Marie : avant correction, ses événements
        // Google étaient visibles par toutes les « Marie ».
        $this->calendar()->setEvents([$this->googleEvent('evt-autre', 'Ménage Marie appartement voisin')]);

        $this->login($owner);
        $this->client->request('GET', '/api/calendar/events');
        self::assertResponseIsSuccessful();
        $json = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('evt-autre', $json);
        self::assertStringNotContainsString('Description privée', $json);
    }

    public function testOwnerSeesOnlyOwnMissions(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $other = $this->createUser('ROLE_OWNER');
        $mine = $this->createMission($this->createProperty($owner, ['name' => 'Mon logement']));
        $theirs = $this->createMission($this->createProperty($other, ['name' => 'Logement du voisin']));

        $this->login($owner);
        // Même en forçant le filtre sur l'autre propriétaire.
        $this->client->request('GET', '/api/calendar/events?owner='.$other->getId());
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'id');
        self::assertNotContains('cr_'.$theirs->getId(), $ids);

        $this->client->request('GET', '/api/calendar/events');
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'id');
        self::assertContains('cr_'.$mine->getId(), $ids);
        self::assertNotContains('cr_'.$theirs->getId(), $ids);
    }

    public function testCleanerSeesOnlyAssignedMissions(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $other = $this->createUser('ROLE_CLEANER');
        $property = $this->createProperty($this->createUser('ROLE_OWNER'));
        $mine = $this->createMission($property, $agent);
        $theirs = $this->createMission($property, $other);
        $this->calendar()->setEvents([$this->googleEvent('evt-x', 'Ménage Montpellier')]);

        $this->login($agent);
        $this->client->request('GET', '/api/calendar/events');
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'id');
        self::assertContains('cr_'.$mine->getId(), $ids);
        self::assertNotContains('cr_'.$theirs->getId(), $ids);
        self::assertNotContains('gcal_evt-x', $ids);
    }

    public function testAdminDoesNotSeeCancelledGoogleEvents(): void
    {
        $this->calendar()->setEvents([
            $this->googleEvent('evt-ok', 'Ménage OK'),
            $this->googleEvent('evt-del', 'Ménage supprimé', 'cancelled'),
        ]);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/api/calendar/events');
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'id');
        self::assertContains('gcal_evt-ok', $ids);
        self::assertNotContains('gcal_evt-del', $ids);
    }
}
