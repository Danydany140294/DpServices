<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

final class CleanerMissionAccessTest extends AppWebTestCase
{
    public function testCleanerCannotCompleteAnotherCleanersMission(): void
    {
        $agentA = $this->createUser('ROLE_CLEANER');
        $agentB = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agentB);

        $this->login($agentA);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId())]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testCompleteRequiresCsrfToken(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent);

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete');

        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testCancelledMissionCannotBeCompleted(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_CANCELLED);

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId())]);

        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->reload($mission)->getStatus());
    }

    public function testCleanerCanCompleteOwnValidatedMission(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent);

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId())]);

        self::assertResponseRedirects('/cleaner');
        self::assertNotSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testMissionListContainsCsrfToken(): void
    {
        $agent = $this->createUser('ROLE_CLEANER', ['sector' => 'montpellier']);
        // Le bouton « Terminer » n'est affiché que pour les missions du jour.
        $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('form[action$="/complete"] input[name="_token"]')->count());
    }
}
