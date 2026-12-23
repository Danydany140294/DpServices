<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 27 : « Voir la fiche » sur la prochaine mission de l'agent. */
final class AgentMissionSheetTest extends AppWebTestCase
{
    public function testNextMissionLinksToReadOnlySheet(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Fiche']);
        $m = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        $link = $crawler->filter('.next-mission-card a:contains("Voir la fiche")');
        self::assertCount(1, $link);
        self::assertSame('/cleaner/mission/'.$m->getId(), $link->attr('href'));

        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.mission-sheet__title', 'Villa Fiche');
        self::assertStringContainsString('1 rue Fictive', $crawler->filter('body')->text());
        self::assertCount(0, $crawler->filter('.mission-sheet form'), 'fiche en lecture seule');
    }

    public function testOtherAgentAndOwnerOfAnotherPropertyAreRefused(): void
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertResponseStatusCodeSame(403);
    }
}
