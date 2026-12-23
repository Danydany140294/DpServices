<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 27 : avant une annulation, le propriétaire lit « l'agent sera prévenu » (fenêtre du site). */
final class OwnerCancelMessageTest extends AppWebTestCase
{
    public function testCancelConfirmationMentionsAgent(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner, ['name' => 'Mas Test']);
        $withAgent = $this->createMission($p, $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_VALIDATED, new \DateTime('+5 days'));
        $withoutAgent = $this->createMission($p, null, CleaningRequest::STATUS_PENDING, new \DateTime('+6 days'));
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/requests');

        $a = $crawler->filter('form[action$="/'.$withAgent->getId().'/cancel"]');
        self::assertSame('', (string) $a->attr('onsubmit'));
        self::assertStringContainsString('L\'agent sera prévenu', (string) $a->attr('data-confirm'));
        self::assertStringContainsString('Mas Test', (string) $a->attr('data-confirm'));

        $b = $crawler->filter('form[action$="/'.$withoutAgent->getId().'/cancel"]');
        self::assertStringNotContainsString('agent', (string) $b->attr('data-confirm'), 'pas d\'agent : on ne promet pas de le prévenir');
        self::assertStringContainsString('DP Services sera prévenu', (string) $b->attr('data-confirm'));
    }
}
