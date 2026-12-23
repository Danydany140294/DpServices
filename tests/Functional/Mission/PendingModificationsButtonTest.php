<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 26 : « Modifications en attente » caché quand la file est vide, avec le nombre sinon. */
final class PendingModificationsButtonTest extends AppWebTestCase
{
    public function testButtonOnlyWhenQueueNotEmpty(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/requests');
        self::assertCount(0, $crawler->filter('a[href="/admin/requests/pending"]'));

        $m->setNeedsConfirmation(true);
        $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/requests');
        $link = $crawler->filter('a[href="/admin/requests/pending"]');
        self::assertCount(1, $link);
        self::assertStringContainsString('1', $link->text());
    }
}
