<?php

namespace App\Tests\Functional;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 34 : filtres du calendrier admin par logement, statut et secteur (réservés à l'admin). */
final class CalendarFiltersTest extends AppWebTestCase
{
    /** @return list<string> */
    private function ids(string $query): array
    {
        $this->client->request('GET', '/api/calendar/events'.$query);
        self::assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'id');
        sort($ids);

        return array_values(array_filter($ids, fn ($id) => str_starts_with($id, 'cr_')));
    }

    public function testPropertyStatusAndSectorFilters(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $a = $this->createProperty($owner, ['sector' => 'montpellier']);
        $b = $this->createProperty($owner, ['sector' => 'nimes']);
        $m1 = $this->createMission($a, null, CleaningRequest::STATUS_PENDING, new \DateTime('today'));
        $m2 = $this->createMission($a, null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $m3 = $this->createMission($b, null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/calendar');
        self::assertCount(1, $crawler->filter('select#filter-property option[value="'.$a->getId().'"]'));
        self::assertCount(1, $crawler->filter('select#filter-status option[value="VALIDATED"]'));
        self::assertCount(1, $crawler->filter('select#filter-sector option[value="nimes"]'));

        self::assertSame(['cr_'.$m1->getId(), 'cr_'.$m2->getId()], $this->ids('?property='.$a->getId()));
        self::assertSame(['cr_'.$m2->getId(), 'cr_'.$m3->getId()], $this->ids('?status=VALIDATED'));
        self::assertSame(['cr_'.$m3->getId()], $this->ids('?sector=nimes'));
        self::assertSame(['cr_'.$m2->getId()], $this->ids('?status=VALIDATED&sector=montpellier'));

        // Un propriétaire ne peut pas s'en servir pour voir autre chose que ses logements.
        $other = $this->createUser('ROLE_OWNER');
        $this->login($other);
        self::assertSame([], $this->ids('?property='.$a->getId()));
        $crawler = $this->client->request('GET', '/calendar');
        self::assertCount(0, $crawler->filter('select#filter-property'));
    }
}
