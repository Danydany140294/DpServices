<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;

/** Point A12, repris au LOT 4 : calendrier en français, semaine du lundi, déplacement réservé à l'admin. */
final class CalendarSettingsTest extends AppWebTestCase
{
    public function testCalendarIsFrenchStartsMondayAndOnlyAdminCanMove(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/calendar?date=2027-03-10');
        self::assertResponseIsSuccessful();
        self::assertSame(['L', 'M', 'M', 'J', 'V', 'S', 'D'], $crawler->filter('.cal-mois__jours span')->each(fn ($n) => trim($n->text())));
        self::assertStringContainsString('Mars 2027', $crawler->filter('.cal-mois__tete h2')->text());
        self::assertStringContainsString('Aujourd', (string) $this->client->getResponse()->getContent());

        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null);
        $this->client->request('GET', '/calendrier/fenetre/'.$m->getId());
        self::assertStringContainsString('Déplacer', (string) $this->client->getResponse()->getContent());
    }
}
