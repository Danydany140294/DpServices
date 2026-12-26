<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 16 : le compteur « Demandes » affiche le total, pas le nombre de lignes de la page. */
final class RequestCounterTest extends AppWebTestCase
{
    public function testCounterShowsTotalNotPageSize(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner);
        for ($i = 1; $i <= 14; ++$i) {
            $this->createMission($p, null, CleaningRequest::STATUS_PENDING, new \DateTime(sprintf('+%d days', $i)));
        }
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests');
        self::assertCount(10, $crawler->filter('[data-mission-id]'));
        self::assertSame('14', trim($crawler->filter('.users-card__head .users-count')->text()));

        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/requests');
        self::assertStringContainsString('14 demandes', $crawler->filter('.pr-hist__tete')->text());
    }
}
